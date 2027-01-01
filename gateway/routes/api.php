<?php

use App\Http\Controllers\GatewaySyncController;
use Illuminate\Support\Facades\Route;

Route::prefix('gateway')->group(function (): void {
    Route::get('/health', [GatewaySyncController::class, 'health']);

    Route::middleware(['gateway.token', 'gateway.ip', 'gateway.replay', 'throttle:gateway-export'])->group(function (): void {
        Route::get('/summary', [GatewaySyncController::class, 'summary']);
        Route::get('/runs/{runId}/events', [GatewaySyncController::class, 'runEvents']);
        Route::get('/states', [GatewaySyncController::class, 'states']);
        Route::get('/state/{entity}', [GatewaySyncController::class, 'state']);
        Route::get('/export/{entity}', [GatewaySyncController::class, 'export']);
    });
});
