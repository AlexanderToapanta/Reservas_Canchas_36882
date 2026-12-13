<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\ReservationController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    DB::select('select 1');
    return response()->json(['status' => 'ok', 'database' => 'ok']);
});

Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

Route::get('/courts/{id}/availability', [ReservationController::class, 'availability']);
Route::get('/courts', fn () => response()->json(['data' => \App\Models\Court::with(['venue','tariffs' => fn ($q) => $q->orderByDesc('effective_from')])->where('is_active', true)->orderBy('name')->get()]));

Route::middleware('jwt')->group(function (): void {
    Route::get('/me', [AuthController::class, 'me']);
    Route::get('/admin/ping', fn () => response()->json(['status' => 'ok']))->middleware('role:admin');

    Route::get('/reservations', [ReservationController::class, 'index']);
    Route::post('/reservations', [ReservationController::class, 'store']);
    Route::delete('/reservations/{id}', [ReservationController::class, 'destroy']);
    Route::put('/reservations/{id}', [ReservationController::class, 'update']);
    Route::get('/notifications', fn (\Illuminate\Http\Request $request) => response()->json(['data' => \App\Models\Notification::where('user_id', $request->user()->id)->latest()->limit(30)->get()]));
    Route::middleware('role:admin')->prefix('admin')->group(function (): void {
        Route::get('/venues', [AdminController::class, 'venues']);
        Route::get('/courts', [AdminController::class, 'courts']);
        Route::post('/courts', [AdminController::class, 'storeCourt']);
        Route::put('/courts/{id}', [AdminController::class, 'updateCourt']);
        Route::put('/courts/{id}/hours', [AdminController::class, 'hours']);
        Route::post('/courts/{id}/tariffs', [AdminController::class, 'tariff']);
        Route::post('/courts/{id}/blocks', [AdminController::class, 'block']);
        Route::get('/reports', [AdminController::class, 'report']);
        Route::get('/reports.csv', [AdminController::class, 'reportCsv']);
    });
});
