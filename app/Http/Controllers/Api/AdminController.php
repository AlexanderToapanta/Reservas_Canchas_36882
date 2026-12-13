<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Court;
use App\Models\Venue;
use App\Services\AdminService;
use Illuminate\Http\Request;

class AdminController extends Controller
{
    public function __construct(private readonly AdminService $service) {}

    public function courts() { return response()->json(['data' => $this->service->courts()]); }

    public function storeCourt(Request $request)
    {
        $data = $request->validate(['venue_id' => ['required','integer','exists:venues,id'], 'name' => ['required','string','max:120'], 'sport' => ['required','string','max:40'], 'capacity' => ['required','integer','min:1','max:500'], 'is_active' => ['sometimes','boolean']]);
        return response()->json(['data' => $this->service->saveCourt($request->user(), $data)], 201);
    }

    public function updateCourt(Request $request, int $id)
    {
        $data = $request->validate(['venue_id' => ['sometimes','integer','exists:venues,id'], 'name' => ['sometimes','string','max:120'], 'sport' => ['sometimes','string','max:40'], 'capacity' => ['sometimes','integer','min:1','max:500'], 'is_active' => ['sometimes','boolean']]);
        return response()->json(['data' => $this->service->saveCourt($request->user(), $data, $id)]);
    }

    public function hours(Request $request, int $id)
    {
        $data = $request->validate(['hours' => ['required','array','min:1'], 'hours.*.weekday' => ['required','integer','between:1,7'], 'hours.*.opens_at' => ['required','date_format:H:i'], 'hours.*.closes_at' => ['required','date_format:H:i','after:hours.*.opens_at']]);
        $this->service->saveHours($request->user(), Court::findOrFail($id), $data['hours']);
        return response()->json(['message' => 'Horarios actualizados.']);
    }

    public function tariff(Request $request, int $id)
    {
        $data = $request->validate(['price_per_hour' => ['required','numeric','min:0','max:100000'], 'effective_from' => ['required','date','after_or_equal:today'], 'effective_until' => ['nullable','date','after_or_equal:effective_from']]);
        return response()->json(['data' => $this->service->saveTariff($request->user(), Court::findOrFail($id), $data)], 201);
    }

    public function block(Request $request, int $id)
    {
        $data = $request->validate(['starts_at' => ['required','date'], 'ends_at' => ['required','date','after:starts_at'], 'reason' => ['required','string','max:250']]);
        return response()->json(['data' => $this->service->createBlock($request->user(), Court::findOrFail($id), $data)], 201);
    }

    public function report(Request $request)
    {
        $filters = $request->validate(['court_id' => ['nullable','integer','exists:courts,id'], 'from' => ['nullable','date'], 'to' => ['nullable','date','after_or_equal:from'], 'status' => ['nullable','in:confirmed,cancelled']]);
        return response()->json(['data' => $this->service->report($filters)]);
    }

    public function reportCsv(Request $request)
    {
        $filters = $request->validate(['court_id' => ['nullable','integer','exists:courts,id'], 'from' => ['nullable','date'], 'to' => ['nullable','date','after_or_equal:from'], 'status' => ['nullable','in:confirmed,cancelled']]);
        return response()->streamDownload(function () use ($filters) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['Codigo','Cancha','Cliente','Inicio UTC','Fin UTC','Estado','Precio USD']);
            foreach ($this->service->report($filters) as $row) fputcsv($out, [$row->code,$row->court->name,$row->user->email,$row->starts_at->toIso8601String(),$row->ends_at->toIso8601String(),$row->status,$row->price_snapshot]);
            fclose($out);
        }, 'reservas.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function venues() { return response()->json(['data' => Venue::orderBy('name')->get()]); }
}
