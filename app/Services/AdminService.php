<?php

namespace App\Services;

use App\Exceptions\SlotUnavailableException;
use App\Models\AuditEvent;
use App\Models\Court;
use App\Models\CourtBlock;
use App\Models\OperatingHour;
use App\Models\Reservation;
use App\Models\Tariff;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AdminService
{
    public function courts()
    {
        return Court::with(['venue', 'tariffs' => fn ($q) => $q->orderByDesc('effective_from')])->orderBy('id')->get();
    }

    public function saveCourt(User $actor, array $data, ?int $id = null): Court
    {
        return DB::transaction(function () use ($actor, $data, $id) {
            $court = $id ? Court::findOrFail($id) : new Court();
            $court->fill($data);
            $court->save();
            $this->audit($actor, $id ? 'court.updated' : 'court.created', 'court', $court->id);
            Log::info('court.saved', ['actor_id' => $actor->id, 'court_id' => $court->id]);
            return $court->load('venue');
        });
    }

    public function saveHours(User $actor, Court $court, array $hours): void
    {
        DB::transaction(function () use ($actor, $court, $hours) {
            foreach ($hours as $hour) {
                OperatingHour::updateOrCreate(['court_id' => $court->id, 'weekday' => $hour['weekday']], [
                    'opens_at' => $hour['opens_at'], 'closes_at' => $hour['closes_at'],
                ]);
            }
            $this->audit($actor, 'court.hours.updated', 'court', $court->id);
        });
    }

    public function saveTariff(User $actor, Court $court, array $data): Tariff
    {
        return DB::transaction(function () use ($actor, $court, $data) {
            $tariff = $court->tariffs()->create($data + ['currency' => 'USD']);
            $this->audit($actor, 'court.tariff.created', 'tariff', $tariff->id);
            return $tariff;
        });
    }

    public function createBlock(User $actor, Court $court, array $data): CourtBlock
    {
        return DB::transaction(function () use ($actor, $court, $data) {
            Court::whereKey($court->id)->lockForUpdate()->firstOrFail();
            $start = CarbonImmutable::parse($data['starts_at'])->utc();
            $end = CarbonImmutable::parse($data['ends_at'])->utc();
            if ($end->lte($start)) {
                throw new SlotUnavailableException('La hora de fin debe ser posterior al inicio.');
            }
            $reserved = Reservation::where('court_id', $court->id)->where('status', Reservation::STATUS_CONFIRMED)
                ->where('starts_at', '<', $end)->where('ends_at', '>', $start)->exists();
            $blocked = CourtBlock::where('court_id', $court->id)->where('starts_at', '<', $end)->where('ends_at', '>', $start)->exists();
            if ($reserved || $blocked) {
                throw new SlotUnavailableException('El intervalo se cruza con una reserva o bloqueo existente.');
            }
            $block = CourtBlock::create(['court_id' => $court->id, 'created_by' => $actor->id, 'starts_at' => $start, 'ends_at' => $end, 'reason' => $data['reason']]);
            $this->audit($actor, 'court.block.created', 'court_block', $block->id);
            Log::notice('court.block.created', ['actor_id' => $actor->id, 'court_id' => $court->id, 'block_id' => $block->id]);
            return $block;
        });
    }

    public function report(array $filters)
    {
        return Reservation::with(['court.venue', 'user'])
            ->when($filters['court_id'] ?? null, fn ($q, $id) => $q->where('court_id', $id))
            ->when($filters['from'] ?? null, fn ($q, $date) => $q->whereDate('starts_at', '>=', $date))
            ->when($filters['to'] ?? null, fn ($q, $date) => $q->whereDate('starts_at', '<=', $date))
            ->when($filters['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->orderByDesc('starts_at')->get();
    }

    private function audit(User $actor, string $action, string $type, int $id): void
    {
        AuditEvent::create(['actor_id' => $actor->id, 'action' => $action, 'entity_type' => $type, 'entity_id' => $id, 'result' => 'success', 'context' => ['request_id' => request()->header('X-Request-Id') ?: (string) Str::uuid()]]);
    }
}
