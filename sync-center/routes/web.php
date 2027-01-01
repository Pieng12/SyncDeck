<?php

use App\Http\Controllers\Auth\SyncSessionController;
use App\Http\Controllers\Sync\SyncRunController;
use App\Http\Controllers\Sync\SyncMetaController;
use App\Http\Controllers\Sync\SyncExportExternalKeysController;
use App\Http\Controllers\Sync\SyncRemoteStateController;
use App\Http\Controllers\Api\SyncComparisonController;
use App\Http\Controllers\Sync\SyncOfflineStateController;
use App\Http\Controllers\Sync\SyncDataExplorerController;
use App\Http\Controllers\Sync\SyncDatabaseBrowserController;
use App\Http\Controllers\Sync\DemoSimulatorController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/signin', [SyncSessionController::class, 'create'])->name('sync.signin');
Route::post('/signin', [SyncSessionController::class, 'store'])->name('sync.signin.store');

Route::middleware('sync.auth')->group(function (): void {
    Route::get('/', function () {
        return redirect()->route('sync.dashboard');
    });

    Route::get('/sync', function () {
        return Inertia::render('SyncDashboard');
    })->name('sync.dashboard');

    Route::post('/signout', [SyncSessionController::class, 'destroy'])->name('sync.signout');

    Route::post('/sync/runs', [SyncRunController::class, 'store'])->name('sync.runs.store');
    Route::get('/sync/runs/latest', [SyncRunController::class, 'latest'])->name('sync.runs.latest');
    Route::get('/sync/runs/overview', [SyncRunController::class, 'overview'])->name('sync.runs.overview');
    Route::get('/sync/runs/history', [SyncRunController::class, 'history'])->name('sync.runs.history');
    Route::get('/sync/runs/{runId}/details', [SyncRunController::class, 'details'])->name('sync.runs.details');
    Route::get('/sync/runs/{runId}/failures', [SyncRunController::class, 'failures'])->name('sync.runs.failures');
    Route::post('/sync/runs/{runId}/pause', [SyncRunController::class, 'pause'])->name('sync.runs.pause');
    Route::post('/sync/runs/{runId}/resume', [SyncRunController::class, 'resume'])->name('sync.runs.resume');
    Route::post('/sync/runs/{runId}/rollback', [SyncRunController::class, 'rollback'])->name('sync.runs.rollback');
    Route::post('/sync/record/rollback', [SyncRunController::class, 'rollbackRecord'])->name('sync.runs.rollback_record');
    Route::post('/sync/runs/{runId}/restart', [SyncRunController::class, 'restart'])->name('sync.runs.restart');
    Route::get('/sync/meta-summary', [SyncMetaController::class, 'summary'])->name('sync.meta.summary');
    Route::get('/sync/remote-state', [SyncRemoteStateController::class, 'index'])->name('sync.remote.state');
    Route::get('/sync/offline-state', [SyncOfflineStateController::class, 'index'])->name('sync.offline.state');
    Route::get('/sync/explorer/{entity}', [SyncDataExplorerController::class, 'show'])->name('sync.explorer.show');
    Route::get('/sync/database', [SyncDatabaseBrowserController::class, 'page'])->name('sync.database');
    Route::get('/sync/database/tables', [SyncDatabaseBrowserController::class, 'tables'])->name('sync.database.tables');
    Route::get('/sync/database/rows/{entity}', [SyncDatabaseBrowserController::class, 'rows'])->name('sync.database.rows');
    Route::post('/sync/demo/simulate-order', [DemoSimulatorController::class, 'simulateOrder'])->name('sync.demo.simulate_order');
    Route::post('/sync/demo/reset-target', [DemoSimulatorController::class, 'resetTarget'])->name('sync.demo.reset_target');
    Route::get('/sync/export/external-keys/{entity}', [SyncExportExternalKeysController::class, 'index'])->name('sync.export.external_keys');

    // Comparison & bidirectional sync routes
    Route::get('/sync/runs/{run}/comparisons', [SyncComparisonController::class, 'showForRun'])->name('sync.comparisons.show_for_run');
    Route::get('/sync/comparisons/entity/{entity}', [SyncComparisonController::class, 'indexByEntity'])->name('sync.comparisons.by_entity');
    Route::get('/sync/comparisons/{entity}/{externalKey}', [SyncComparisonController::class, 'show'])->name('sync.comparisons.show');
});
