<?php

use App\Http\Controllers\Api\SyncComparisonController;
use App\Http\Controllers\MockTarget\MockTargetApiController;
use App\Http\Controllers\Sync\SyncMetaController;
use App\Http\Controllers\Sync\SyncOfflineStateController;
use App\Http\Controllers\Sync\SyncDataExplorerController;
use App\Http\Controllers\Sync\SyncDatabaseBrowserController;
use App\Http\Controllers\Sync\DemoSimulatorController;
use App\Http\Controllers\Sync\SyncRemoteStateController;
use App\Http\Controllers\Sync\SyncRunController;
use Illuminate\Support\Facades\Route;

Route::post('/sync/runs', [SyncRunController::class, 'store'])->name('api.sync.runs.store');
Route::get('/sync/runs/latest', [SyncRunController::class, 'latest'])->name('api.sync.runs.latest');
Route::get('/sync/runs/overview', [SyncRunController::class, 'overview'])->name('api.sync.runs.overview');
Route::get('/sync/runs/history', [SyncRunController::class, 'history'])->name('api.sync.runs.history');
Route::get('/sync/runs/{runId}/details', [SyncRunController::class, 'details'])->name('api.sync.runs.details');
Route::get('/sync/meta-summary', [SyncMetaController::class, 'summary'])->name('api.sync.meta.summary');
Route::get('/sync/remote-state', [SyncRemoteStateController::class, 'index'])->name('api.sync.remote.state');
Route::get('/sync/offline-state', [SyncOfflineStateController::class, 'index'])->name('api.sync.offline.state');
Route::get('/sync/explorer/{entity}', [SyncDataExplorerController::class, 'show'])->name('api.sync.explorer.show');
Route::get('/sync/database/tables', [SyncDatabaseBrowserController::class, 'tables'])->name('api.sync.database.tables');
Route::get('/sync/database/rows/{entity}', [SyncDatabaseBrowserController::class, 'rows'])->name('api.sync.database.rows');
Route::post('/sync/demo/simulate-order', [DemoSimulatorController::class, 'simulateOrder'])->name('api.sync.demo.simulate_order');
Route::post('/sync/demo/reset-target', [DemoSimulatorController::class, 'resetTarget'])->name('api.sync.demo.reset_target');

Route::post('/sync/runs/{runId}/pause', [SyncRunController::class, 'pause'])->name('api.sync.runs.pause');
Route::post('/sync/runs/{runId}/resume', [SyncRunController::class, 'resume'])->name('api.sync.runs.resume');
Route::post('/sync/runs/{runId}/rollback', [SyncRunController::class, 'rollback'])->name('api.sync.runs.rollback');
Route::post('/sync/runs/{runId}/restart', [SyncRunController::class, 'restart'])->name('api.sync.runs.restart');

// Comparison & bidirectional sync routes
Route::get('/sync/runs/{run}/comparisons', [SyncComparisonController::class, 'showForRun'])->name('api.sync.comparisons.show_for_run');
Route::get('/sync/comparisons/entity/{entity}', [SyncComparisonController::class, 'indexByEntity'])->name('api.sync.comparisons.by_entity');
Route::get('/sync/comparisons/{entity}/{externalKey}', [SyncComparisonController::class, 'show'])->name('api.sync.comparisons.show');

// Built-in Mock Target API (for standalone demos and integration testing)
Route::prefix('mock-target')->group(function (): void {
    Route::post('/ingest/{entity}', [MockTargetApiController::class, 'ingest']);
    Route::post('/existing-keys/{entity}', [MockTargetApiController::class, 'existingKeys']);
    Route::get('/remote-state', [MockTargetApiController::class, 'remoteState']);
    Route::get('/meta-summary', [MockTargetApiController::class, 'metaSummary']);
    Route::get('/export/external-keys/{entity}', [MockTargetApiController::class, 'exportExternalKeys']);
    Route::get('/export/record/{entity}/{externalKey}', [MockTargetApiController::class, 'exportRecord']);
    Route::post('/rollback-run', [MockTargetApiController::class, 'rollbackRun']);
});
