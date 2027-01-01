<?php

namespace App\Console\Commands;

use App\Models\Sync\SyncRun;
use App\Services\Sync\Connectors\SourceConnector;
use App\Services\Sync\State\SyncStateRepository;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Near real-time polling worker for databases without CDC/binlog access.
 * Checks `SourceConnector::countDelta()` every `SYNC_POLL_INTERVAL_SECONDS`
 * seconds, skips if a run is already active, and queues a delta run only
 * when new records exist.
 *
 * Usage:
 *   php artisan sync:poll          # continuous polling loop
 *   php artisan sync:poll --once   # run a single check and exit (useful for cron/tests)
 */
#[Signature('sync:poll {--once : Perform a single polling cycle and exit}')]
#[Description('Near real-time delta polling worker that triggers a sync run when pending records are detected')]
class SyncPollRealtime extends Command
{
    public function handle(SourceConnector $source, SyncStateRepository $state): int
    {
        $interval = max(2, (int) config('sync.poll_interval_seconds', 10));
        $once = (bool) $this->option('once');

        $this->info('Starting SyncDeck near real-time poller (interval: '.$interval.'s)...');

        do {
            $activeExists = SyncRun::query()
                ->whereIn('status', ['queued', 'running'])
                ->exists();

            if ($activeExists) {
                $this->line('['.now()->toTimeString().'] Active sync run in progress; skipping poll cycle.');
            } else {
                $totalPending = 0;
                foreach (array_keys((array) config('sync.entities', [])) as $entity) {
                    $watermark = $state->getWatermark((string) $entity);
                    $totalPending += $source->countDelta((string) $entity, $watermark);
                }

                if ($totalPending > 0) {
                    $run = SyncRun::query()->create([
                        'entity' => (string) config('sync.default_entity', 'all'),
                        'status' => 'queued',
                        'force' => false,
                        'triggered_by' => 'realtime-poller',
                        'started_at' => now(),
                        'meta' => [
                            'source' => 'realtime-poller',
                            'detected_pending' => $totalPending,
                        ],
                    ]);

                    $this->info('['.now()->toTimeString().'] Detected '.$totalPending.' pending records. Queued run #'.$run->id.'.');
                    \App\Jobs\Sync\RunSyncJob::dispatch($run->id);
                } else {
                    $this->line('['.now()->toTimeString().'] No pending changes detected.');
                }
            }

            if ($once) {
                break;
            }

            sleep($interval);
        } while (true);

        return self::SUCCESS;
    }
}
