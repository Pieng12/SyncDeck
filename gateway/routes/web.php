<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->json([
        'service' => 'syncdeck-gateway',
        'status' => 'ok',
        'endpoints' => [
            'health' => '/api/gateway/health',
            'states' => '/api/gateway/states',
            'state' => '/api/gateway/state/{entity}',
            'export' => '/api/gateway/export/{entity}',
            'summary' => '/api/gateway/summary',
            'run_events' => '/api/gateway/runs/{runId}/events',
        ],
    ]);
});
