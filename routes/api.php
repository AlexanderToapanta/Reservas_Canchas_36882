<?php

use App\Http\Controllers\Api\AuthController;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/health', function () {
    DB::select('select 1');
    return response()->json(['status' => 'ok', 'database' => 'ok']);
});

Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');

Route::middleware('jwt')->group(function (): void {
    Route::get('/me', [AuthController::class, 'me']);
    Route::get('/admin/ping', fn () => response()->json(['status' => 'ok']))->middleware('role:admin');
});
