<?php

namespace App\Jobs\Sync;

use App\Models\Sync\SyncRun;
use App\Services\Sync\Orchestrators\SyncOrchestrator;
use App\Services\Sync\SyncEventLogger;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class RunSyncJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;
    public int $backoff = 30;
    public int $timeout = 0;

    public function __construct(public readonly int $syncRunId)
    {
    }

    public function handle(): void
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

        $run = SyncRun::query()->find($this->syncRunId);
        if (!$run) {
            return;
        }

        try {
            $run = $run->fresh();
            $currentStatus = (string) ($run?->status ?? '');

            if ($currentStatus === 'queued') {
                $run->update([
                    'status' => 'running',
                    'started_at' => $run->started_at ?? now(),
                ]);
            } elseif ($currentStatus !== 'running') {
                return;
            }

            app(SyncEventLogger::class)->logRunStarted($run);
            app(SyncOrchestrator::class)->run($run);

            $run = $run->fresh();
            if (($run?->status ?? '') === 'running') {
                $run->update([
                    'status' => 'succeeded',
                    'finished_at' => now(),
                ]);
            }
        } catch (Throwable $exception) {
            app(SyncEventLogger::class)->logRunFinished($run, 'failed', $exception->getMessage());

            $run = $run->fresh() ?? $run;
            $meta = (array) ($run->meta ?? []);
            $currentEntity = (string) ($meta['current_entity'] ?? $run->entity ?? '');

            if ($currentEntity !== '') {
                $progress = (array) ($meta['entity_progress'] ?? []);
                $entityProgress = is_array($progress[$currentEntity] ?? null) ? $progress[$currentEntity] : [];
                $recentFailed = array_slice((array) ($entityProgress['recent_failed'] ?? []), -19);
                $recentFailed[] = [
                    'external_key' => '-',
                    'reason' => $exception->getMessage(),
                    'at' => now()->toIso8601String(),
                ];

                $progress[$currentEntity] = array_merge($entityProgress, [
                    'status' => 'failed',
                    'failed_count' => max(1, (int) ($entityProgress['failed_count'] ?? 0)),
                    'last_message' => $exception->getMessage(),
                    'finished_at' => now()->toIso8601String(),
                    'recent_failed' => $recentFailed,
                ]);

                $meta['entity_progress'] = $progress;

                try {
                    if (Schema::hasTable('sync_record_logs')) {
                        DB::table('sync_record_logs')->insert([
                            'sync_run_id' => $run->id,
                            'entity' => $currentEntity,
                            'external_key' => null,
                            'status' => 'failed',
                            'reason' => $exception->getMessage(),
                            'payload' => null,
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                    }
                } catch (Throwable) {
                    // Logging must never mask the primary sync failure.
                }
            }

            $run->update([
                'status' => 'failed',
                'finished_at' => now(),
                'error_summary' => $exception->getMessage(),
                'meta' => $meta,
            ]);

            throw $exception;
        }
    }
}
