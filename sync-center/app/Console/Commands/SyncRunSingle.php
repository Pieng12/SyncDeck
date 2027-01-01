<?php

namespace App\Console\Commands;

use App\Models\Sync\SyncRun;
use App\Services\Sync\Orchestrators\SyncOrchestrator;
use App\Services\Sync\SyncEventLogger;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Executes a single SyncRun in the foreground. Invoked automatically by
 * `SyncRunController` when running without a dedicated Laravel queue worker
 * (`SYNC_USE_LARAVEL_QUEUE=false`).
 *
 * Usage:
 *   php artisan sync:run-single {runId}
 */
#[Signature('sync:run-single {runId : Sync run ID to process}')]
#[Description('Process a single sync run in foreground (used by background launcher)')]
class SyncRunSingle extends Command
{
    public function handle(): int
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        DB::connection()->disableQueryLog();
        try {
            DB::connection((string) config('sync.source_connection', 'source_readonly'))->disableQueryLog();
        } catch (Throwable) {
            // Source connection may not be used in gateway mode.
        }

        $runId = (int) $this->argument('runId');
        $run = SyncRun::query()->find($runId);

        if (!$run) {
            $this->error('Sync run not found: '.$runId);

            return self::FAILURE;
        }

        try {
            $run = $run->fresh();
            $currentStatus = (string) ($run?->status ?? '');

            if ($currentStatus === 'queued') {
                $run->update([
                    'status' => 'running',
                    'started_at' => $run->started_at ?? now(),
                    'error_summary' => null,
                ]);
            } elseif ($currentStatus !== 'running') {
                $this->info('Sync run skipped because status is '.$currentStatus.'. ID: '.$runId);

                return self::SUCCESS;
            }

            app(SyncEventLogger::class)->logRunStarted($run);
            app(SyncOrchestrator::class)->run($run);

            $run = $run->fresh();
            if (($run?->status ?? 'running') === 'running') {
                $run->update([
                    'status' => 'succeeded',
                    'finished_at' => now(),
                ]);
            }

            $this->info('Sync run completed. ID: '.$run->id);

            return self::SUCCESS;
        } catch (Throwable $exception) {
            app(SyncEventLogger::class)->logRunFinished($run, 'failed', $exception->getMessage());

            $run->update([
                'status' => 'failed',
                'finished_at' => now(),
                'error_summary' => $exception->getMessage(),
            ]);

            $this->error('Sync run failed: '.$exception->getMessage());

            return self::FAILURE;
        }
    }
}
