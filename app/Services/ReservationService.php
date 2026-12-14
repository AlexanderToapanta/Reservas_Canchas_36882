<?php

namespace App\Services;

use App\Exceptions\BookingLimitException;
use App\Exceptions\CancellationDeadlineException;
use App\Exceptions\InvalidReservationRuleException;
use App\Exceptions\ReservationOwnershipException;
use App\Exceptions\SlotUnavailableException;
use App\Models\AuditEvent;
use App\Models\Court;
use App\Models\CourtBlock;
use App\Models\Notification;
use App\Models\Reservation;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ReservationService
{
    /**
     * Consulta disponibilidad de una cancha para una fecha dada (YYYY-MM-DD)
     * respetando intervalos semiabiertos [inicio, fin).
     */
    public function getAvailability(int $courtId, string $date): array
    {
        $court = Court::with('venue')->findOrFail($courtId);

        if (! $court->is_active) {
            throw new InvalidReservationRuleException('La cancha seleccionada no está activa.');
        }

        $timezone = $court->venue->timezone ?? 'America/Guayaquil';
        $localDate = CarbonImmutable::parse($date, $timezone)->startOfDay();
        $weekday = $localDate->isoWeekday(); // 1 = lunes .. 7 = domingo

        $operatingHour = $court->operatingHours()
            ->where('weekday', $weekday)
            ->first();

        if (! $operatingHour) {
            return [
                'court_id' => $court->id,
                'date' => $localDate->toDateString(),
                'timezone' => $timezone,
                'slots' => [],
            ];
        }

        $slotMinutes = (int) config('reservations.slot_minutes', 60);
        $dayStartLocal = CarbonImmutable::parse($localDate->toDateString() . ' ' . $operatingHour->opens_at, $timezone);
        $dayEndLocal = CarbonImmutable::parse($localDate->toDateString() . ' ' . $operatingHour->closes_at, $timezone);

        $dayStartUtc = $dayStartLocal->utc();
        $dayEndUtc = $dayEndLocal->utc();

        $reservations = Reservation::where('court_id', $court->id)
            ->where('status', Reservation::STATUS_CONFIRMED)
            ->where('starts_at', '<', $dayEndUtc)
            ->where('ends_at', '>', $dayStartUtc)
            ->get(['starts_at', 'ends_at']);

        $blocks = CourtBlock::where('court_id', $court->id)
            ->where('starts_at', '<', $dayEndUtc)
            ->where('ends_at', '>', $dayStartUtc)
            ->get(['starts_at', 'ends_at']);

        $tariff = $this->resolveTariff($court, $localDate->toDateString());
        $pricePerHour = $tariff ? (float) $tariff->price_per_hour : 0.0;

        $slots = [];
        $cursor = $dayStartLocal;

        while ($cursor->addMinutes($slotMinutes)->lte($dayEndLocal)) {
            $slotStartLocal = $cursor;
            $slotEndLocal = $cursor->addMinutes($slotMinutes);
            $slotStartUtc = $slotStartLocal->utc();
            $slotEndUtc = $slotEndLocal->utc();

            $hasReservationOverlap = $reservations->contains(
                fn ($r) => $r->starts_at->lt($slotEndUtc) && $r->ends_at->gt($slotStartUtc)
            );

            $hasBlockOverlap = $blocks->contains(
                fn ($b) => $b->starts_at->lt($slotEndUtc) && $b->ends_at->gt($slotStartUtc)
            );

            $isPast = $slotStartUtc->lte(CarbonImmutable::now('UTC'));

            if (! $hasReservationOverlap && ! $hasBlockOverlap && ! $isPast) {
                $slots[] = [
                    'starts_at_utc' => $slotStartUtc->toIso8601String(),
                    'ends_at_utc' => $slotEndUtc->toIso8601String(),
                    'starts_at_local' => $slotStartLocal->toIso8601String(),
                    'ends_at_local' => $slotEndLocal->toIso8601String(),
                    'price' => $pricePerHour,
                    'currency' => $tariff->currency ?? 'USD',
                ];
            }

            $cursor = $slotEndLocal;
        }

        return [
            'court_id' => $court->id,
            'court_name' => $court->name,
            'date' => $localDate->toDateString(),
            'timezone' => $timezone,
            'slots' => $slots,
        ];
    }

    /**
     * Lista únicamente las reservas del usuario autenticado.
     */
    public function listUserReservations(User $user): Collection
    {
        return Reservation::with('court.venue')
            ->where('user_id', $user->id)
            ->orderByDesc('starts_at')
            ->get();
    }

    /**
     * Crea una reserva de forma idempotente, concurrente y bajo transacción ACID.
     */
    public function createReservation(
        User $user,
        int $courtId,
        string $startsAtInput,
        string $endsAtInput,
        ?string $idempotencyKey = null
    ): array {
        // 1. Idempotencia previa: si el cliente ya creó esta reserva con la misma clave, devolverla
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $existing = Reservation::where('user_id', $user->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existing) {
                return ['reservation' => $existing, 'created' => false];
            }
        }

        $startsAtUtc = CarbonImmutable::parse($startsAtInput)->utc();
        $endsAtUtc = CarbonImmutable::parse($endsAtInput)->utc();
        $nowUtc = CarbonImmutable::now('UTC');

        $this->validateTimeWindowRules($startsAtUtc, $endsAtUtc, $nowUtc);

        try {
            $result = DB::transaction(function () use ($user, $courtId, $startsAtUtc, $endsAtUtc, $nowUtc, $idempotencyKey) {
                // Re-verificar idempotencia dentro de la transacción por race conditions del mismo usuario
                if ($idempotencyKey !== null && $idempotencyKey !== '') {
                    $existing = Reservation::where('user_id', $user->id)
                        ->where('idempotency_key', $idempotencyKey)
                        ->first();

                    if ($existing) {
                        return ['reservation' => $existing, 'created' => false];
                    }
                }

                // Bloqueo pesimista sobre la cancha para serializar solicitudes concurrentes
                $court = Court::with('venue')->where('id', $courtId)->lockForUpdate()->firstOrFail();

                if (! $court->is_active) {
                    throw new InvalidReservationRuleException('La cancha seleccionada no está disponible para reservas.');
                }

                $timezone = $court->venue->timezone ?? 'America/Guayaquil';
                $startsAtLocal = $startsAtUtc->setTimezone($timezone);
                $endsAtLocal = $endsAtUtc->setTimezone($timezone);

                $this->validateOperatingHours($court, $startsAtLocal, $endsAtLocal);

                // Validar límite máximo de reservas futuras activas del usuario
                $maxFuture = (int) config('reservations.max_future_reservations', 3);
                $activeFutureCount = Reservation::where('user_id', $user->id)
                    ->where('status', Reservation::STATUS_CONFIRMED)
                    ->where('ends_at', '>', $nowUtc)
                    ->count();

                if ($activeFutureCount >= $maxFuture) {
                    throw new BookingLimitException("No puedes tener más de {$maxFuture} reservas futuras activas.");
                }

                $dayStartUtc = $startsAtLocal->startOfDay()->utc();
                $dayEndUtc = $startsAtLocal->endOfDay()->utc();
                $sameDayCount = Reservation::where('user_id', $user->id)
                    ->where('court_id', $court->id)
                    ->where('status', Reservation::STATUS_CONFIRMED)
                    ->where('starts_at', '>=', $dayStartUtc)
                    ->where('starts_at', '<=', $dayEndUtc)
                    ->count();
                if ($sameDayCount >= 2) {
                    throw new BookingLimitException(
                        'Solo puedes tener 2 reservas por día en la misma cancha.',
                        'BOOKING_LIMIT',
                         409
                    );
                }

                // Re-comprobar solapes con otras reservas confirmadas dentro de la transacción
                $hasReservationOverlap = Reservation::where('court_id', $court->id)
                    ->where('status', Reservation::STATUS_CONFIRMED)
                    ->where('starts_at', '<', $endsAtUtc)
                    ->where('ends_at', '>', $startsAtUtc)
                    ->exists();

                if ($hasReservationOverlap) {
                    throw new SlotUnavailableException('La franja horaria ya fue reservada.');
                }

                // Re-comprobar solapes con bloqueos administrativos
                $hasBlockOverlap = CourtBlock::where('court_id', $court->id)
                    ->where('starts_at', '<', $endsAtUtc)
                    ->where('ends_at', '>', $startsAtUtc)
                    ->exists();

                if ($hasBlockOverlap) {
                    throw new SlotUnavailableException('La franja horaria está bloqueada por administración.');
                }

                // Calcular precio instantáneo según tarifa vigente
                $tariff = $this->resolveTariff($court, $startsAtLocal->toDateString());
                if (! $tariff) {
                    throw new InvalidReservationRuleException('La cancha no tiene una tarifa vigente para esa fecha.');
                }

                $hours = $startsAtUtc->diffInMinutes($endsAtUtc) / 60;
                $totalPrice = round((float) $tariff->price_per_hour * $hours, 2);

                // Persistencia atómica: Reserva + Notificación + Auditoría
                $reservation = Reservation::create([
                    'code' => (string) Str::uuid(),
                    'court_id' => $court->id,
                    'user_id' => $user->id,
                    'starts_at' => $startsAtUtc,
                    'ends_at' => $endsAtUtc,
                    'status' => Reservation::STATUS_CONFIRMED,
                    'price_snapshot' => $totalPrice,
                    'idempotency_key' => $idempotencyKey ?: null,
                ]);

                $this->notifyAndAuditCreation($user, $reservation, $court);

                return ['reservation' => $reservation, 'created' => true];
            });
        } catch (QueryException $e) {
            // SQLSTATE 23P01 = exclusion_violation en PostgreSQL (respaldo ante concurrencia)
            if ($e->getCode() === '23P01') {
                throw new SlotUnavailableException('La franja horaria ya fue reservada.');
            }
            // SQLSTATE 23505 = unique_violation (idempotency_key duplicado en paralelo)
            if ($e->getCode() === '23505' && $idempotencyKey) {
                $existing = Reservation::where('user_id', $user->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existing) {
                    return ['reservation' => $existing, 'created' => false];
                }
            }
            throw $e;
        }

        // Registrar log técnico únicamente después del commit exitoso
        if ($result['created']) {
            Log::info('reservation.confirmed', [
                'reservation_id' => $result['reservation']->id,
                'code' => $result['reservation']->code,
                'user_id' => $user->id,
                'court_id' => $courtId,
            ]);
        }

        return $result;
    }

    /**
     * Cancela una reserva propia antes del plazo límite, conservando historial.
     */
    public function cancelReservation(User $user, int $reservationId): Reservation
    {
        $reservation = DB::transaction(function () use ($user, $reservationId) {
            $reservation = Reservation::with('court')
                ->where('id', $reservationId)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $reservation->user_id !== (int) $user->id) {
                throw new ReservationOwnershipException();
            }

            if ($reservation->status === Reservation::STATUS_CANCELLED) {
                throw new InvalidReservationRuleException('La reserva ya se encuentra cancelada.');
            }

            $deadlineHours = (int) config('reservations.cancellation_deadline_hours', 2);
            $nowUtc = CarbonImmutable::now('UTC');

            if ($nowUtc->gt($reservation->starts_at->subHours($deadlineHours))) {
                throw new CancellationDeadlineException(
                    "Solo puedes cancelar hasta {$deadlineHours} horas antes del inicio de la reserva."
                );
            }

            $reservation->update([
                'status' => Reservation::STATUS_CANCELLED,
            ]);

            Notification::create([
                'user_id' => $user->id,
                'reservation_id' => $reservation->id,
                'message' => "Tu reserva {$reservation->code} en {$reservation->court->name} ha sido cancelada.",
            ]);

            AuditEvent::create([
                'actor_id' => $user->id,
                'action' => 'reservation.cancelled',
                'entity_type' => 'reservation',
                'entity_id' => $reservation->id,
                'result' => 'success',
                'context' => [
                    'code' => $reservation->code,
                    'court_id' => $reservation->court_id,
                ],
            ]);

            return $reservation;
        });

        Log::info('reservation.cancelled', [
            'reservation_id' => $reservation->id,
            'code' => $reservation->code,
            'user_id' => $user->id,
        ]);

        return $reservation;
    }

    /** Reprograma una reserva propia manteniendo validaciones, transacción y auditoría. */
    public function rescheduleReservation(User $user, int $reservationId, string $startsAtInput, string $endsAtInput): Reservation
    {
        $startsAtUtc = CarbonImmutable::parse($startsAtInput)->utc();
        $endsAtUtc = CarbonImmutable::parse($endsAtInput)->utc();
        $nowUtc = CarbonImmutable::now('UTC');
        $this->validateTimeWindowRules($startsAtUtc, $endsAtUtc, $nowUtc);

        $reservation = DB::transaction(function () use ($user, $reservationId, $startsAtUtc, $endsAtUtc, $nowUtc) {
            $reservation = Reservation::with(['court.venue'])->whereKey($reservationId)->lockForUpdate()->firstOrFail();
            if ((int) $reservation->user_id !== (int) $user->id) {
                throw new ReservationOwnershipException();
            }
            if ($reservation->status !== Reservation::STATUS_CONFIRMED) {
                throw new InvalidReservationRuleException('Solo puedes editar una reserva confirmada.');
            }
            $deadlineHours = (int) config('reservations.cancellation_deadline_hours', 2);
            if ($nowUtc->gt($reservation->starts_at->subHours($deadlineHours))) {
                throw new CancellationDeadlineException("Solo puedes editar hasta {$deadlineHours} horas antes del inicio.");
            }

            $court = Court::with('venue')->whereKey($reservation->court_id)->lockForUpdate()->firstOrFail();
            $timezone = $court->venue->timezone ?? 'America/Guayaquil';
            $startLocal = $startsAtUtc->setTimezone($timezone);
            $endLocal = $endsAtUtc->setTimezone($timezone);
            $this->validateOperatingHours($court, $startLocal, $endLocal);

            $sameDayStart = $startLocal->startOfDay()->utc();
            $sameDayEnd = $startLocal->endOfDay()->utc();
            $sameDayCount = Reservation::where('user_id', $user->id)->where('court_id', $court->id)
                ->where('status', Reservation::STATUS_CONFIRMED)->where('id', '!=', $reservation->id)
                ->where('starts_at', '>=', $sameDayStart)->where('starts_at', '<=', $sameDayEnd)->count();
            if ($sameDayCount >= 2) {
                throw new BookingLimitException(
                    'Solo puedes tener 2 reservas por día en la misma cancha.',
                    'BOOKING_LIMIT',
                    409
                );
            }


            $overlap = Reservation::where('court_id', $court->id)->where('status', Reservation::STATUS_CONFIRMED)
                ->where('id', '!=', $reservation->id)->where('starts_at', '<', $endsAtUtc)->where('ends_at', '>', $startsAtUtc)->exists();
            $blocked = CourtBlock::where('court_id', $court->id)->where('starts_at', '<', $endsAtUtc)->where('ends_at', '>', $startsAtUtc)->exists();
            if ($overlap || $blocked) {
                throw new SlotUnavailableException('El nuevo horario no está disponible.');
            }

            $tariff = $this->resolveTariff($court, $startLocal->toDateString());
            if (!$tariff) {
                throw new InvalidReservationRuleException('La cancha no tiene una tarifa vigente para esa fecha.');
            }
            $price = round((float) $tariff->price_per_hour * ($startsAtUtc->diffInMinutes($endsAtUtc) / 60), 2);
            $oldStart = $reservation->starts_at->toIso8601String();
            $reservation->update(['starts_at' => $startsAtUtc, 'ends_at' => $endsAtUtc, 'price_snapshot' => $price]);
            Notification::create(['user_id' => $user->id, 'reservation_id' => $reservation->id, 'message' => "El horario de tu reserva {$reservation->code} fue actualizado."]);
            AuditEvent::create(['actor_id' => $user->id, 'action' => 'reservation.rescheduled', 'entity_type' => 'reservation', 'entity_id' => $reservation->id, 'result' => 'success', 'context' => ['previous_starts_at' => $oldStart, 'starts_at' => $startsAtUtc->toIso8601String(), 'ends_at' => $endsAtUtc->toIso8601String()]]);
            return $reservation->fresh(['court.venue']);
        });

        Log::info('reservation.rescheduled', ['reservation_id' => $reservation->id, 'user_id' => $user->id]);
        return $reservation;
    }

    /**
     * Hook protegido para facilitar pruebas de rollback ACID ante fallos intermedios.
     */
    protected function notifyAndAuditCreation(User $user, Reservation $reservation, Court $court): void
    {
        Notification::create([
            'user_id' => $user->id,
            'reservation_id' => $reservation->id,
            'message' => "Reserva {$reservation->code} confirmada en {$court->name}.",
        ]);

        AuditEvent::create([
            'actor_id' => $user->id,
            'action' => 'reservation.confirmed',
            'entity_type' => 'reservation',
            'entity_id' => $reservation->id,
            'result' => 'success',
            'context' => [
                'code' => $reservation->code,
                'court_id' => $court->id,
                'starts_at' => $reservation->starts_at->toIso8601String(),
                'ends_at' => $reservation->ends_at->toIso8601String(),
                'price_snapshot' => $reservation->price_snapshot,
            ],
        ]);
    }

    private function validateTimeWindowRules(CarbonImmutable $startsAt, CarbonImmutable $endsAt, CarbonImmutable $now): void
    {
        if ($endsAt->lte($startsAt)) {
            throw new InvalidReservationRuleException('La hora de fin debe ser posterior a la hora de inicio.');
        }

        if ($startsAt->lte($now)) {
            throw new InvalidReservationRuleException('No se pueden realizar reservas en fechas u horas pasadas.');
        }

        $slotMinutes = (int) config('reservations.slot_minutes', 60);
        $minBlocks = (int) config('reservations.min_blocks', 1);
        $maxBlocks = (int) config('reservations.max_blocks', 3);
        $maxDaysAhead = (int) config('reservations.max_days_ahead', 30);

        if ($startsAt->second !== 0 || ($startsAt->minute % $slotMinutes) !== 0) {
            throw new InvalidReservationRuleException("Las reservas deben iniciar en bloques exactos de {$slotMinutes} minutos.");
        }

        $durationMinutes = $startsAt->diffInMinutes($endsAt);
        if (($durationMinutes % $slotMinutes) !== 0) {
            throw new InvalidReservationRuleException("La duración debe ser múltiplo de {$slotMinutes} minutos.");
        }

        $blocks = intdiv($durationMinutes, $slotMinutes);
        if ($blocks < $minBlocks || $blocks > $maxBlocks) {
            throw new InvalidReservationRuleException("La duración debe ser de {$minBlocks} a {$maxBlocks} bloques.");
        }

        if ($startsAt->gt($now->addDays($maxDaysAhead))) {
            throw new InvalidReservationRuleException("Solo se permite reservar hasta con {$maxDaysAhead} días de anticipación.");
        }
    }

    private function validateOperatingHours(Court $court, CarbonImmutable $startsAtLocal, CarbonImmutable $endsAtLocal): void
    {
        if (! $startsAtLocal->isSameDay($endsAtLocal) && ! ($endsAtLocal->hour === 0 && $endsAtLocal->minute === 0 && $startsAtLocal->addDay()->isSameDay($endsAtLocal))) {
            throw new InvalidReservationRuleException('La reserva no puede cruzar múltiples días.');
        }

        $operatingHour = $court->operatingHours()
            ->where('weekday', $startsAtLocal->isoWeekday())
            ->first();

        if (! $operatingHour) {
            throw new InvalidReservationRuleException('La cancha no opera el día seleccionado.');
        }

        $opensLocal = CarbonImmutable::parse($startsAtLocal->toDateString() . ' ' . $operatingHour->opens_at, $startsAtLocal->timezone);
        $closesLocal = CarbonImmutable::parse($startsAtLocal->toDateString() . ' ' . $operatingHour->closes_at, $startsAtLocal->timezone);

        if ($startsAtLocal->lt($opensLocal) || $endsAtLocal->gt($closesLocal)) {
            throw new InvalidReservationRuleException('El horario solicitado está fuera del horario operativo de la cancha.');
        }
    }

    private function resolveTariff(Court $court, string $localDateString)
    {
        return $court->tariffs()
            ->where('effective_from', '<=', $localDateString)
            ->where(function ($query) use ($localDateString) {
                $query->whereNull('effective_until')
                    ->orWhere('effective_until', '>=', $localDateString);
            })
            ->orderByDesc('effective_from')
            ->first();
    }
}
