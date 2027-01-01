<?php

namespace App\Jobs;

use App\Models\Sync\SyncRun;
use App\Services\Sync\Orchestrators\SyncOrchestrator;
use App\Services\Sync\SyncEventLogger;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RunComparisonJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public readonly int $runId)
    {
    }

    public function handle(SyncOrchestrator $orchestrator, SyncEventLogger $logger): void
    {
        $run = SyncRun::query()->find($this->runId);
        if (!$run) {
            return;
        }
        $logger->logMessage($run, 'info', 'Queued comparison job started.');
        $orchestrator->runComparisonAndResolve($run);
        $logger->logMessage($run, 'info', 'Queued comparison job finished.');
    }
}
