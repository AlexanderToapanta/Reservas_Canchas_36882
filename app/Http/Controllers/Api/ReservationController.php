<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ReservationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReservationController extends Controller
{
    public function __construct(private readonly ReservationService $reservationService)
    {
    }

    /**
     * GET /api/courts/{id}/availability?date=YYYY-MM-DD
     */
    public function availability(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['required', 'date_format:Y-m-d'],
        ]);

        $availability = $this->reservationService->getAvailability($id, $validated['date']);

        return response()->json($availability);
    }

    /**
     * GET /api/reservations
     */
    public function index(Request $request): JsonResponse
    {
        $reservations = $this->reservationService->listUserReservations($request->user());

        return response()->json([
            'data' => $reservations,
        ]);
    }

    /**
     * POST /api/reservations
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'court_id' => ['required', 'integer', 'exists:courts,id'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date'],
        ]);

        $idempotencyKey = $request->header('Idempotency-Key')
            ?? $request->input('idempotency_key');

        $result = $this->reservationService->createReservation(
            $request->user(),
            (int) $validated['court_id'],
            $validated['starts_at'],
            $validated['ends_at'],
            is_string($idempotencyKey) ? trim($idempotencyKey) : null
        );

        return response()->json([
            'data' => $result['reservation'],
        ], $result['created'] ? 201 : 200);
    }

    /**
     * DELETE /api/reservations/{id}
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $reservation = $this->reservationService->cancelReservation($request->user(), $id);

        return response()->json([
            'data' => $reservation,
        ]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
        ]);
        $reservation = $this->reservationService->rescheduleReservation(
            $request->user(), $id, $validated['starts_at'], $validated['ends_at']
        );
        return response()->json(['data' => $reservation]);
    }
}
