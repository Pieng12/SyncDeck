<?php

namespace App\Console\Commands;

use App\Jobs\Sync\RunSyncJob;
use App\Models\Sync\SyncRun;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Scheduled entry point triggered by Laravel Scheduler (`routes/console.php`).
 * Runs when `SYNC_SCHEDULE_MODE=scheduled` using `SYNC_SCHEDULE_CRON`.
 *
 * Usage:
 *   php artisan sync:run-schedule
 *   php artisan schedule:work      # runs the cron scheduler continuously
 */
#[Signature('sync:run-schedule')]
#[Description('Queue scheduled sync run based on sync configuration')]
class SyncRunSchedule extends Command
{
    /**
     * Execute the console command.
     */
    public function handle()
    {
        $run = SyncRun::query()->create([
            'entity' => config('sync.default_entity', 'all'),
            'status' => 'queued',
            'force' => false,
            'triggered_by' => 'scheduler',
            'started_at' => now(),
            'meta' => [
                'source' => 'scheduler',
            ],
        ]);

        RunSyncJob::dispatch($run->id);

        $this->info('Scheduled sync run queued. Run ID: '.$run->id);

        return self::SUCCESS;
    }
}
