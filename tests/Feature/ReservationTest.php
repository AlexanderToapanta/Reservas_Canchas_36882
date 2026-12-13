<?php

namespace Tests\Feature;

use App\Models\Court;
use App\Models\CourtBlock;
use App\Models\Reservation;
use App\Models\User;
use App\Services\ReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class ReservationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed();
    }

    private function loginAs(string $email, string $password = 'Demo36882!'): string
    {
        $response = $this->postJson('/api/login', [
            'email' => $email,
            'password' => $password,
        ])->assertOk();

        return $response->json('token') ?? $response->json('access_token');
    }

    private function nextAvailableSlot(): array
    {
        $court = Court::where('sport', 'futbol')->firstOrFail();
        $localDay = CarbonImmutable::now('America/Guayaquil')->addDays(3)->startOfDay();
        $startsLocal = $localDay->setTime(10, 0);
        $endsLocal = $localDay->setTime(11, 0);

        return [$court, $startsLocal, $endsLocal];
    }

    public function test_valid_reservation_returns_201_creates_notification_and_audit_and_removes_slot(): void
    {
        $token = $this->loginAs('cliente@demo.test');
        [$court, $startsLocal, $endsLocal] = $this->nextAvailableSlot();

        // Verificar que la franja aparece disponible antes de reservar
        $availBefore = $this->getJson("/api/courts/{$court->id}/availability?date={$startsLocal->toDateString()}")
            ->assertOk();
        $this->assertTrue(
            collect($availBefore->json('slots'))->contains('starts_at_utc', $startsLocal->utc()->toIso8601String())
        );

        // Crear reserva (intentando falsificar user_id en el payload para validar seguridad JWT)
        $otherUser = User::where('email', 'cliente2@demo.test')->firstOrFail();
        $clientUser = User::where('email', 'cliente@demo.test')->firstOrFail();

        $response = $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/reservations', [
                'court_id' => $court->id,
                'user_id' => $otherUser->id,
                'starts_at' => $startsLocal->utc()->toIso8601String(),
                'ends_at' => $endsLocal->utc()->toIso8601String(),
            ]);

        $response->assertCreated()
            ->assertJsonPath('data.user_id', $clientUser->id)
            ->assertJsonPath('data.status', 'confirmed')
            ->assertJsonPath('data.price_snapshot', '25.00');

        $reservationId = $response->json('data.id');
        $this->assertNotEmpty($response->json('data.code'));

        // Persistencia atómica de reserva + notificación + auditoría
        $this->assertDatabaseHas('reservations', ['id' => $reservationId, 'user_id' => $clientUser->id]);
        $this->assertDatabaseHas('notifications', ['reservation_id' => $reservationId, 'user_id' => $clientUser->id]);
        $this->assertDatabaseHas('audit_events', [
            'actor_id' => $clientUser->id,
            'action' => 'reservation.confirmed',
            'entity_id' => $reservationId,
            'result' => 'success',
        ]);

        // La franja ya no aparece disponible
        $availAfter = $this->getJson("/api/courts/{$court->id}/availability?date={$startsLocal->toDateString()}")
            ->assertOk();
        $this->assertFalse(
            collect($availAfter->json('slots'))->contains('starts_at_utc', $startsLocal->utc()->toIso8601String())
        );
    }

    public function test_client_can_make_only_two_reservations_per_court_per_local_day(): void
    {
        $token = $this->loginAs('cliente@demo.test');
        $client = User::where('email', 'cliente@demo.test')->firstOrFail();
        Reservation::where('user_id', $client->id)->delete();
        [$court, $startsLocal] = $this->nextAvailableSlot();
        foreach ([10, 11] as $hour) {
            $start = $startsLocal->setTime($hour, 0);
            $this->withToken($token)->postJson('/api/reservations', [
                'court_id' => $court->id, 'starts_at' => $start->utc()->toIso8601String(),
                'ends_at' => $start->addHour()->utc()->toIso8601String(),
            ])->assertCreated();
        }
        $third = $startsLocal->setTime(12, 0);
        $this->withToken($token)->postJson('/api/reservations', [
            'court_id' => $court->id, 'starts_at' => $third->utc()->toIso8601String(),
            'ends_at' => $third->addHour()->utc()->toIso8601String(),
        ])->assertStatus(409)->assertJsonPath('code', 'BOOKING_LIMIT');
    }

    public function test_client_can_reschedule_own_reservation(): void
    {
        $token = $this->loginAs('cliente@demo.test');
        [$court, $start, $end] = $this->nextAvailableSlot();
        $created = $this->withToken($token)->postJson('/api/reservations', [
            'court_id' => $court->id, 'starts_at' => $start->utc()->toIso8601String(),
            'ends_at' => $end->utc()->toIso8601String(),
        ])->assertCreated();

        $newStart = $start->addHours(2);
        $this->withToken($token)->putJson('/api/reservations/'.$created->json('data.id'), [
            'starts_at' => $newStart->utc()->toIso8601String(),
            'ends_at' => $newStart->addHour()->utc()->toIso8601String(),
        ])->assertOk()->assertJsonPath('data.starts_at', $newStart->utc()->format('Y-m-d\\TH:i:s.u\\Z'));

        $this->assertDatabaseHas('audit_events', ['action' => 'reservation.rescheduled', 'entity_id' => $created->json('data.id')]);
    }

    public function test_overlap_and_admin_block_return_409(): void
    {
        $token1 = $this->loginAs('cliente@demo.test');
        $token2 = $this->loginAs('cliente2@demo.test');
        $admin = User::where('role', 'admin')->firstOrFail();
        [$court, $startsLocal, $endsLocal] = $this->nextAvailableSlot();

        // Cliente 1 reserva 10:00 - 11:00
        $this->withHeader('Authorization', "Bearer {$token1}")
            ->postJson('/api/reservations', [
                'court_id' => $court->id,
                'starts_at' => $startsLocal->utc()->toIso8601String(),
                'ends_at' => $endsLocal->utc()->toIso8601String(),
            ])->assertCreated();

        // Cliente 2 intenta reservar la misma franja -> 409 SLOT_UNAVAILABLE
        $this->withHeader('Authorization', "Bearer {$token2}")
            ->postJson('/api/reservations', [
                'court_id' => $court->id,
                'starts_at' => $startsLocal->utc()->toIso8601String(),
                'ends_at' => $endsLocal->utc()->toIso8601String(),
            ])->assertStatus(409)
            ->assertJsonPath('code', 'SLOT_UNAVAILABLE');

        // Franja contigua [11:00, 12:00) sí debe permitirse (intervalo semiabierto)
        $this->withHeader('Authorization', "Bearer {$token2}")
            ->postJson('/api/reservations', [
                'court_id' => $court->id,
                'starts_at' => $endsLocal->utc()->toIso8601String(),
                'ends_at' => $endsLocal->addHour()->utc()->toIso8601String(),
            ])->assertCreated();

        // Bloqueo administrativo de 14:00 a 16:00 -> reserva debe dar 409
        $blockStart = $startsLocal->setTime(14, 0);
        $blockEnd = $startsLocal->setTime(16, 0);
        CourtBlock::create([
            'court_id' => $court->id,
            'created_by' => $admin->id,
            'starts_at' => $blockStart->utc(),
            'ends_at' => $blockEnd->utc(),
            'reason' => 'Mantenimiento de césped',
        ]);

        $this->withHeader('Authorization', "Bearer {$token2}")
            ->postJson('/api/reservations', [
                'court_id' => $court->id,
                'starts_at' => $blockStart->utc()->toIso8601String(),
                'ends_at' => $blockStart->addHour()->utc()->toIso8601String(),
            ])->assertStatus(409)
            ->assertJsonPath('code', 'SLOT_UNAVAILABLE');
    }

    public function test_future_booking_limit_and_cancellation_deadline_return_422(): void
    {
        // cliente@demo.test ya tiene 1 reserva futura creada por el seeder -> puede crear 2 más (total 3)
        $token = $this->loginAs('cliente@demo.test');
        [$court, $startsLocal] = $this->nextAvailableSlot();

        for ($i = 0; $i < 2; $i++) {
            $slotStart = $startsLocal->addHours($i);
            $this->withHeader('Authorization', "Bearer {$token}")
                ->postJson('/api/reservations', [
                    'court_id' => $court->id,
                    'starts_at' => $slotStart->utc()->toIso8601String(),
                    'ends_at' => $slotStart->addHour()->utc()->toIso8601String(),
                ])->assertCreated();
        }

        // La 4ta reserva futura debe ser rechazada con 422 BOOKING_LIMIT_EXCEEDED
        $fourthStart = $startsLocal->addHours(3);
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/reservations', [
                'court_id' => $court->id,
                'starts_at' => $fourthStart->utc()->toIso8601String(),
                'ends_at' => $fourthStart->addHour()->utc()->toIso8601String(),
            ])->assertStatus(422)
            ->assertJsonPath('code', 'BOOKING_LIMIT_EXCEEDED');

        // Cancelación tardía (reserva que inicia en 1 hora < 2 horas de límite) -> 422 CANCELLATION_DEADLINE_PASSED
        $client = User::where('email', 'cliente@demo.test')->firstOrFail();
        $soonReservation = Reservation::create([
            'code' => (string) \Illuminate\Support\Str::uuid(),
            'court_id' => $court->id,
            'user_id' => $client->id,
            'starts_at' => CarbonImmutable::now('UTC')->addHour(),
            'ends_at' => CarbonImmutable::now('UTC')->addHours(2),
            'status' => 'confirmed',
            'price_snapshot' => 25,
        ]);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->deleteJson("/api/reservations/{$soonReservation->id}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'CANCELLATION_DEADLINE_PASSED');
    }

    public function test_ownership_prevents_viewing_or_cancelling_another_users_reservation(): void
    {
        $tokenClient1 = $this->loginAs('cliente@demo.test');
        $tokenClient2 = $this->loginAs('cliente2@demo.test');
        $client1Reservation = Reservation::firstOrFail();

        // Cliente 2 lista sus reservas y no ve la de Cliente 1
        $this->withHeader('Authorization', "Bearer {$tokenClient2}")
            ->getJson('/api/reservations')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        // Cliente 2 intenta cancelar la reserva de Cliente 1 -> 403
        $this->withHeader('Authorization', "Bearer {$tokenClient2}")
            ->deleteJson("/api/reservations/{$client1Reservation->id}")
            ->assertStatus(403)
            ->assertJsonPath('code', 'RESERVATION_FORBIDDEN');

        // Cliente 1 sí puede cancelar su propia reserva y el registro conserva historial como 'cancelled'
        $this->withHeader('Authorization', "Bearer {$tokenClient1}")
            ->deleteJson("/api/reservations/{$client1Reservation->id}")
            ->assertOk()
            ->assertJsonPath('data.status', 'cancelled');

        $this->assertDatabaseHas('reservations', [
            'id' => $client1Reservation->id,
            'status' => 'cancelled',
        ]);
    }

    public function test_idempotency_key_returns_same_reservation_without_duplicating(): void
    {
        $token = $this->loginAs('cliente2@demo.test');
        [$court, $startsLocal, $endsLocal] = $this->nextAvailableSlot();

        $payload = [
            'court_id' => $court->id,
            'starts_at' => $startsLocal->utc()->toIso8601String(),
            'ends_at' => $endsLocal->utc()->toIso8601String(),
        ];

        $first = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Idempotency-Key' => 'req-unique-001',
        ])->postJson('/api/reservations', $payload)->assertCreated();

        $second = $this->withHeaders([
            'Authorization' => "Bearer {$token}",
            'Idempotency-Key' => 'req-unique-001',
        ])->postJson('/api/reservations', $payload)->assertOk();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
        $this->assertSame($first->json('data.code'), $second->json('data.code'));
        $this->assertSame(1, Reservation::where('idempotency_key', 'req-unique-001')->count());
    }

    public function test_concurrency_20_simultaneous_requests_confirm_only_one(): void
    {
        // Cerrar la transacción de RefreshDatabase para que los subprocesos vean los cambios reales en PostgreSQL
        $connection = DB::connection();
        while ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        // Asegurar esquema y seeders confirmados en la BD actual
        $this->artisan('migrate:fresh', ['--seed' => true]);

        $court = Court::where('sport', 'padel')->firstOrFail();
        $localDay = CarbonImmutable::now('America/Guayaquil')->addDays(4)->startOfDay();
        $startsUtc = $localDay->setTime(15, 0)->utc()->toIso8601String();
        $endsUtc = $localDay->setTime(16, 0)->utc()->toIso8601String();

        $userIds = [];
        for ($i = 1; $i <= 20; $i++) {
            $user = User::updateOrCreate(
                ['email' => "concurrente{$i}@demo.test"],
                [
                    'name' => "Concurrente {$i}",
                    'password' => 'Demo36882!',
                    'role' => 'client',
                    'is_active' => true,
                ]
            );
            $userIds[] = $user->id;
        }

        // Pasar las variables de entorno exactas de la conexión actual a los 20 procesos PHP
        $dbConfig = config('database.connections.' . config('database.default'));
        $childEnv = array_merge($_ENV, [
            'APP_ENV' => 'testing',
            'DB_CONNECTION' => config('database.default'),
            'DB_HOST' => (string) ($dbConfig['host'] ?? 'db'),
            'DB_PORT' => (string) ($dbConfig['port'] ?? '5432'),
            'DB_DATABASE' => (string) ($dbConfig['database'] ?? 'reservas_canchas'),
            'DB_USERNAME' => (string) ($dbConfig['username'] ?? 'reservas'),
            'DB_PASSWORD' => (string) ($dbConfig['password'] ?? 'reservas_local'),
        ]);

        $processes = [];
        foreach ($userIds as $idx => $userId) {
            $phpCode = sprintf(
                'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); ' .
                'try { ' .
                '  $user = App\Models\User::findOrFail(%d); ' .
                '  $res = app(App\Services\ReservationService::class)->createReservation($user, %d, %s, %s); ' .
                '  echo $res["created"] ? "201" : "200"; ' .
                '} catch (App\Exceptions\SlotUnavailableException $e) { ' .
                '  echo "409"; ' .
                '} catch (Throwable $e) { ' .
                '  echo "ERR:" . get_class($e) . " -> " . $e->getMessage(); ' .
                '}',
                $userId,
                $court->id,
                var_export($startsUtc, true),
                var_export($endsUtc, true)
            );

            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $proc = proc_open(['php', '-r', $phpCode], $descriptors, $pipes, base_path(), $childEnv);
            fclose($pipes[0]);
            $processes[$idx] = ['proc' => $proc, 'stdout' => $pipes[1], 'stderr' => $pipes[2]];
        }

        $createdCount = 0;
        $conflictCount = 0;
        $otherOutputs = [];

        foreach ($processes as $item) {
            $out = trim((string) stream_get_contents($item['stdout']));
            fclose($item['stdout']);
            fclose($item['stderr']);
            proc_close($item['proc']);

            if ($out === '201') {
                $createdCount++;
            } elseif ($out === '409') {
                $conflictCount++;
            } else {
                $otherOutputs[] = $out;
            }
        }

        $this->assertSame([], $otherOutputs, 'Respuestas inesperadas en concurrencia: ' . implode(' | ', $otherOutputs));
        $this->assertSame(1, $createdCount, 'Exactamente 1 de las 20 peticiones concurrentes debe confirmar.');
        $this->assertSame(19, $conflictCount, 'Las 19 peticiones restantes deben recibir conflicto 409.');
        $this->assertSame(
            1,
            Reservation::where('court_id', $court->id)
                ->where('starts_at', $startsUtc)
                ->where('status', 'confirmed')
                ->count()
        );
    }


    public function test_acid_rollback_on_notification_failure_persists_nothing(): void
    {
        $client = User::where('email', 'cliente2@demo.test')->firstOrFail();
        [$court, $startsLocal, $endsLocal] = $this->nextAvailableSlot();

        $reservationsBefore = Reservation::count();
        $notificationsBefore = DB::table('notifications')->count();
        $auditsBefore = DB::table('audit_events')->count();

        // Servicio derivado que simula un fallo intermedio al crear la notificación dentro de la transacción
        $failingService = new class extends ReservationService {
            protected function notifyAndAuditCreation(User $user, Reservation $reservation, Court $court): void
            {
                throw new RuntimeException('Fallo simulado en el subsistema de notificaciones');
            }
        };

        try {
            $failingService->createReservation(
                $client,
                $court->id,
                $startsLocal->utc()->toIso8601String(),
                $endsLocal->utc()->toIso8601String()
            );
            $this->fail('Se esperaba una RuntimeException por el fallo simulado.');
        } catch (RuntimeException $e) {
            $this->assertSame('Fallo simulado en el subsistema de notificaciones', $e->getMessage());
        }

        // Ninguna de las 3 escrituras (reserva, notificación, auditoría) debió persistir
        $this->assertSame($reservationsBefore, Reservation::count());
        $this->assertSame($notificationsBefore, DB::table('notifications')->count());
        $this->assertSame($auditsBefore, DB::table('audit_events')->count());
    }
}
