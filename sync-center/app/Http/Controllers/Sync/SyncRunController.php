<?php

namespace App\Http\Controllers\Sync;

use App\Http\Controllers\Controller;
use App\Http\Requests\Sync\StartSyncRequest;
use App\Jobs\Sync\RunSyncJob;
use App\Models\Sync\SyncManualDeletion;
use App\Models\Sync\SyncRun;
use App\Services\Sync\Writers\TargetApiWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Manages the lifecycle of sync runs: start, pause, resume, restart,
 * inspect per-record logs, run-level rollback (reverse DAG order), and
 * single-record removal from Target (queued for restore on next sync).
 */
class SyncRunController extends Controller
{
    private const BLOCKING_RUN_TTL_MINUTES = 60;
    private const ROLLBACK_BATCH_SIZE = 1000;

    private array $runColumns = [
        'id',
        'status',
        'entity',
        'force',
        'triggered_by',
        'started_at',
        'finished_at',
        'source_count',
        'upserted_count',
        'failed_count',
        'error_summary',
        'meta',
    ];

    public function __construct(
        private readonly TargetApiWriter $writer,
    ) {
    }

    public function store(StartSyncRequest $request): JsonResponse
    {
        if (!$this->runsTableAvailable()) {
            return $this->syncStorageUnavailable();
        }

        $this->expireStaleRuns();

        $data = $request->validated();
        $triggerMode = (string) config('sync.trigger_mode', 'queue');
        $blockingRun = $this->findBlockingRun();

        if ($blockingRun) {
            return response()->json([
                'message' => 'A sync run is already in progress. Please wait until it finishes.',
                'running_run_id' => $blockingRun->id,
            ], 409);
        }

        $run = SyncRun::query()->create([
            'entity' => $data['entity'] ?? 'all',
            'status' => 'queued',
            'force' => (bool) ($data['force'] ?? false),
            'triggered_by' => $data['triggered_by'] ?? 'operator',
            'started_at' => now(),
            'meta' => [
                'source' => 'manual',
                'ip' => $request->ip(),
                'trigger_mode' => $triggerMode,
            ],
        ]);

        $useLaravelQueue = filter_var(config('sync.use_laravel_queue', false), FILTER_VALIDATE_BOOL)
            && (string) config('queue.default') !== 'sync';

        if ($triggerMode === 'inline' || !$useLaravelQueue) {
            $this->dispatchBackgroundProcess($run->id);

            return response()->json([
                'message' => 'Sync run started in the background.',
                'run_id' => $run->id,
                'status' => 'queued',
            ]);
        }

        RunSyncJob::dispatch($run->id);

        return response()->json([
            'message' => 'Sync run queued.',
            'run_id' => $run->id,
        ], 202);
    }

    public function latest(): JsonResponse
    {
        if (!$this->runsTableAvailable()) {
            return response()->json(['data' => null]);
        }

        $this->expireStaleRuns();

        return response()->json([
            'data' => SyncRun::query()->latest('id')->first($this->runColumns),
        ]);
    }

    public function history(): JsonResponse
    {
        if (!$this->runsTableAvailable()) {
            return response()->json(['data' => []]);
        }

        $this->expireStaleRuns();

        return response()->json([
            'data' => SyncRun::query()->latest('id')->limit(10)->get($this->runColumns),
        ]);
    }

    public function failures(int $runId): JsonResponse
    {
        if (!$this->runsTableAvailable()) {
            return response()->json(['data' => []]);
        }

        $run = SyncRun::query()->findOrFail($runId);

        return response()->json([
            'data' => $run->failures()->latest('id')->get(),
        ]);
    }

    public function details(Request $request, int $runId): JsonResponse
    {
        if (!$this->runsTableAvailable()) {
            return response()->json([
                'data' => null,
                'failures' => [],
                'record_logs' => [],
                'record_log_counts' => [],
            ]);
        }

        $run = SyncRun::query()->findOrFail($runId);
        $entity = trim((string) $request->query('entity', ''));

        $failuresQuery = $run->failures()->latest('id');
        if ($entity !== '') {
            $failuresQuery->where('entity', $entity);
        }
        $failures = $failuresQuery->limit(500)->get();

        $recordLogs = collect();
        $recordLogCounts = [];
        $recordLogsTotal = 0;

        if (Schema::hasTable('sync_record_logs')) {
            $recordLogLimit = min(max((int) $request->query('limit', 5000), 1), 20000);
            $recordLogsQuery = $run->recordLogs();
            if ($entity !== '') {
                $recordLogsQuery->where('entity', $entity);
            }

            $recordLogCounts = (clone $recordLogsQuery)
                ->selectRaw('status, COUNT(*) as total')
                ->groupBy('status')
                ->pluck('total', 'status')
                ->map(fn ($value) => (int) $value)
                ->all();
            $recordLogsTotal = array_sum($recordLogCounts);
            $recordLogs = $recordLogsQuery
                ->latest('id')
                ->limit($recordLogLimit)
                ->get();
        }

        return response()->json([
            'data' => $run,
            'failures' => $failures,
            'record_logs' => $recordLogs,
            'record_log_counts' => $recordLogCounts,
            'record_logs_total' => $recordLogsTotal,
            'record_logs_limited' => $recordLogsTotal > $recordLogs->count(),
        ]);
    }

    public function overview(): JsonResponse
    {
        $entities = array_values(array_unique(array_merge(
            ['all'],
            array_keys((array) config('sync.entities', [])),
        )));

        if (!$this->runsTableAvailable()) {
            $latestByEntity = array_fill_keys($entities, null);

            return response()->json([
                'active_run' => null,
                'latest_runs' => $latestByEntity,
            ]);
        }

        $this->expireStaleRuns();

        $latestByEntity = [];
        foreach ($entities as $entity) {
            $latestByEntity[$entity] = SyncRun::query()
                ->where('entity', $entity)
                ->latest('id')
                ->first($this->runColumns);
        }

        return response()->json([
            'active_run' => $this->findBlockingRun(),
            'latest_runs' => $latestByEntity,
        ]);
    }

    public function pause(int $runId): JsonResponse
    {
        if (!$this->runsTableAvailable()) {
            return $this->syncStorageUnavailable();
        }

        $run = SyncRun::query()->findOrFail($runId);
        if (!in_array($run->status, ['queued', 'running'], true)) {
            return response()->json([
                'message' => "Cannot pause run with status '{$run->status}'.",
            ], 409);
        }

        $run->update(['status' => 'paused']);

        return response()->json([
            'message' => 'Sync run paused successfully.',
            'run_id' => $run->id,
            'status' => 'paused',
        ]);
    }

    public function resume(int $runId): JsonResponse
    {
        if (!$this->runsTableAvailable()) {
            return $this->syncStorageUnavailable();
        }

        $run = SyncRun::query()->findOrFail($runId);
        if ($run->status !== 'paused') {
            return response()->json([
                'message' => "Cannot resume run with status '{$run->status}'. Only paused runs can be resumed.",
            ], 409);
        }

        $run->update(['status' => 'queued']);
        $this->dispatchBackgroundProcess($run->id);

        return response()->json([
            'message' => 'Sync run resumed successfully.',
            'run_id' => $run->id,
            'status' => 'queued',
        ]);
    }

    public function rollback(int $runId): JsonResponse
    {
        if (!$this->runsTableAvailable()) {
            return $this->syncStorageUnavailable();
        }

        $run = SyncRun::query()->findOrFail($runId);
        if (!in_array($run->status, ['succeeded', 'partial', 'paused'], true)) {
            return response()->json([
                'message' => "Cannot rollback run with status '{$run->status}'. Only succeeded, partial, or paused runs can be rolled back.",
            ], 409);
        }

        $runMeta = (array) ($run->meta ?? []);
        [$syncedExternalKeys, $rollbackSource] = $this->resolveRollbackExternalKeys($run, $runMeta);
        $rollbackRequestedByEntity = $this->countKeysByEntity($syncedExternalKeys);
        $rollbackRequestedCount = array_sum($rollbackRequestedByEntity);

        if ($rollbackRequestedCount === 0) {
            return response()->json([
                'message' => 'No rollback keys are available for this run. No sent records were found in run logs.',
            ], 409);
        }

        $previousStatus = $run->status;
        $run->update(['status' => 'rolling_back']);

        $rollbackResult = $this->rollbackExternalKeysOnTarget($syncedExternalKeys);

        if (!$rollbackResult['attempted']) {
            $run->update(['status' => $previousStatus]);

            return response()->json([
                'message' => 'Rollback failed: no batches were dispatched to the target API.',
            ], 422);
        }

        $deletedCount = (int) $rollbackResult['deleted_count'];
        $errorsByEntity = (array) $rollbackResult['errors_by_entity'];
        $hasPartialErrors = !empty($errorsByEntity);
        $deletedByEntity = (array) $rollbackResult['deleted_by_entity'];
        $skippedByEntity = (array) $rollbackResult['skipped_by_entity'];

        $run->update([
            'status' => $hasPartialErrors ? 'rolled_back_partial' : 'rolled_back',
            'meta' => array_merge($runMeta, [
                'rolled_back_at' => now()->toIso8601String(),
                'rolled_back_records' => $deletedCount,
                'rolled_back_requested_records' => $rollbackRequestedCount,
                'rolled_back_requested_by_entity' => $rollbackRequestedByEntity,
                'rolled_back_key_source' => $rollbackSource,
                'rolled_back_by_entity' => $deletedByEntity,
                'rolled_back_skipped_by_entity' => $skippedByEntity,
                'rolled_back_errors_by_entity' => $errorsByEntity,
                'rollback_order' => $this->orderedRollbackEntities(array_keys($syncedExternalKeys)),
            ]),
        ]);

        // Enqueue rolled-back keys for automatic restore on the next sync run
        try {
            foreach ($syncedExternalKeys as $entity => $keys) {
                if (!is_array($keys) || $keys === []) {
                    continue;
                }

                if ((int) ($deletedByEntity[$entity] ?? 0) < 1) {
                    continue;
                }

                foreach (array_chunk($keys, 1000) as $keyChunk) {
                    $now = now();
                    $rows = [];

                    foreach ($keyChunk as $key) {
                        $externalKey = trim((string) $key);
                        if ($externalKey === '') {
                            continue;
                        }

                        $rows[] = [
                            'entity' => (string) $entity,
                            'external_key' => $externalKey,
                            'status' => 'pending',
                            'deleted_at' => $now,
                            'restored_at' => null,
                            'deleted_by' => 'rollback-run',
                            'sync_run_id' => $run->id,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }

                    if ($rows !== []) {
                        SyncManualDeletion::query()->upsert(
                            $rows,
                            ['entity', 'external_key'],
                            ['status', 'deleted_at', 'restored_at', 'deleted_by', 'sync_run_id', 'updated_at'],
                        );
                    }
                }
            }
        } catch (Throwable) {
            // Best-effort restore queueing; target rollback already succeeded.
        }

        return response()->json([
            'message' => $hasPartialErrors
                ? 'Rollback partially completed. Some entities could not be deleted.'
                : 'Sync run rolled back successfully.',
            'run_id' => $run->id,
            'records_deleted' => $deletedCount,
            'records_requested' => $rollbackRequestedCount,
            'deleted_by_entity' => $deletedByEntity,
            'skipped_by_entity' => $skippedByEntity,
            'errors_by_entity' => $errorsByEntity,
            'rollback_order' => $this->orderedRollbackEntities(array_keys($syncedExternalKeys)),
        ]);
    }

    public function rollbackRecord(Request $request): JsonResponse
    {
        $entity = trim((string) $request->input('entity', ''));
        $externalKey = trim((string) $request->input('external_key', ''));
        $syncRunId = $request->input('run_id');

        if ($entity === '' || $externalKey === '') {
            return response()->json(['message' => 'Both entity and external_key are required.'], 400);
        }

        $result = $this->writer->deleteByExternalKey($entity, $externalKey);

        if ($result['ok'] ?? false) {
            try {
                SyncManualDeletion::query()->updateOrCreate(
                    [
                        'entity' => $entity,
                        'external_key' => $externalKey,
                    ],
                    [
                        'status' => 'pending',
                        'deleted_at' => now(),
                        'restored_at' => null,
                        'deleted_by' => 'operator-ui',
                        'sync_run_id' => is_numeric($syncRunId) ? (int) $syncRunId : null,
                    ],
                );
            } catch (Throwable) {
                // Best-effort only.
            }

            try {
                if (is_numeric($syncRunId)) {
                    $run = SyncRun::query()->find((int) $syncRunId);
                    if ($run) {
                        $meta = (array) ($run->meta ?? []);
                        $meta['deleted_total'] = max(0, (int) ($meta['deleted_total'] ?? 0)) + 1;
                        $byEntity = (array) ($meta['deleted_by_entity'] ?? []);
                        $byEntity[$entity] = max(0, (int) ($byEntity[$entity] ?? 0)) + 1;
                        $meta['deleted_by_entity'] = $byEntity;
                        $run->update(['meta' => $meta]);

                        if (Schema::hasTable('sync_record_logs')) {
                            $now = now();
                            DB::table('sync_record_logs')->insert([
                                'sync_run_id' => $run->id,
                                'entity' => $entity,
                                'external_key' => $externalKey,
                                'status' => 'deleted',
                                'reason' => 'Manually deleted from target store. Source database remains untouched and this record is queued for restore on the next sync.',
                                'payload' => null,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ]);
                        }
                    }
                }
            } catch (Throwable) {
                // UX counter updates must not fail the delete response.
            }

            return response()->json(['message' => 'Record deleted from target store and queued for restore on next sync.']);
        }

        return response()->json(['message' => $result['reason'] ?? 'Failed to delete record from target store.'], 422);
    }

    public function restart(int $runId): JsonResponse
    {
        if (!$this->runsTableAvailable()) {
            return $this->syncStorageUnavailable();
        }

        $run = SyncRun::query()->findOrFail($runId);
        if (!in_array($run->status, ['failed', 'partial'], true)) {
            return response()->json([
                'message' => "Cannot restart run with status '{$run->status}'. Only failed or partial runs can be restarted.",
            ], 409);
        }

        $newRun = SyncRun::query()->create([
            'entity' => $run->entity,
            'status' => 'queued',
            'force' => true,
            'triggered_by' => 'operator-restart-run-'.$run->id,
            'started_at' => now(),
            'meta' => [
                'source' => 'restart',
                'restarted_from_run_id' => $run->id,
                'original_failure_reason' => $run->error_summary,
            ],
        ]);

        $this->dispatchBackgroundProcess($newRun->id);

        return response()->json([
            'message' => 'Sync run restarted successfully.',
            'new_run_id' => $newRun->id,
            'status' => 'queued',
        ]);
    }

    /**
     * Dynamically compute rollback deletion order as the reverse topological
     * sort of `depends_on` in config/sync.php (leaves deleted before parents).
     */
    public function orderedRollbackEntities(array $entities): array
    {
        $registry = (array) config('sync.entities', []);
        $ordered = [];
        $visiting = [];

        $visit = function (string $entity) use (&$visit, &$ordered, &$visiting, $registry): void {
            if (in_array($entity, $ordered, true) || isset($visiting[$entity])) {
                return;
            }

            $visiting[$entity] = true;
            foreach ((array) ($registry[$entity]['depends_on'] ?? []) as $parent) {
                if (is_string($parent) && $parent !== '' && isset($registry[$parent])) {
                    $visit($parent);
                }
            }
            unset($visiting[$entity]);

            $ordered[] = $entity;
        };

        $candidates = array_values(array_unique(array_filter(array_map('strval', $entities))));
        usort($candidates, fn (string $a, string $b): int => (int) ($registry[$a]['order'] ?? 100) <=> (int) ($registry[$b]['order'] ?? 100));

        foreach ($candidates as $entity) {
            $visit($entity);
        }

        // Reverse sync order so child entities are deleted before their parents
        $reversed = array_reverse($ordered);

        return array_values(array_intersect($reversed, $candidates));
    }

    private function resolveRollbackExternalKeys(SyncRun $run, array $runMeta): array
    {
        $keysByEntity = [];
        $source = 'meta';

        if (Schema::hasTable('sync_record_logs')) {
            DB::table('sync_record_logs')
                ->where('sync_run_id', $run->id)
                ->where('status', 'sent')
                ->whereNotNull('external_key')
                ->select(['id', 'entity', 'external_key'])
                ->orderBy('id')
                ->chunkById(5000, function ($rows) use (&$keysByEntity): void {
                    foreach ($rows as $row) {
                        $entity = trim((string) ($row->entity ?? ''));
                        $externalKey = trim((string) ($row->external_key ?? ''));
                        if ($entity !== '' && $externalKey !== '') {
                            $keysByEntity[$entity][$externalKey] = true;
                        }
                    }
                });

            if ($keysByEntity !== []) {
                $source = 'record_logs';
            }
        }

        foreach ((array) ($runMeta['synced_external_keys'] ?? []) as $entity => $keys) {
            if (!is_array($keys)) {
                continue;
            }

            $entityKey = trim((string) $entity);
            if ($entityKey === '') {
                continue;
            }

            foreach ($keys as $key) {
                $externalKey = trim((string) $key);
                if ($externalKey !== '') {
                    $keysByEntity[$entityKey][$externalKey] = true;
                }
            }
        }

        $resolved = [];
        foreach ($keysByEntity as $entity => $entityKeys) {
            $keys = array_keys((array) $entityKeys);
            if ($keys !== []) {
                $resolved[$entity] = $keys;
            }
        }

        return [$resolved, $source];
    }

    private function rollbackExternalKeysOnTarget(array $syncedExternalKeys): array
    {
        $result = [
            'attempted' => false,
            'deleted_count' => 0,
            'deleted_by_entity' => [],
            'skipped_by_entity' => [],
            'errors_by_entity' => [],
        ];

        foreach ($this->orderedRollbackEntities(array_keys($syncedExternalKeys)) as $entity) {
            $keys = array_values(array_filter(
                (array) ($syncedExternalKeys[$entity] ?? []),
                fn ($key) => trim((string) $key) !== '',
            ));

            if ($keys === []) {
                continue;
            }

            foreach (array_chunk($keys, self::ROLLBACK_BATCH_SIZE) as $chunkIndex => $keyChunk) {
                $result['attempted'] = true;

                try {
                    $response = $this->writer->rollbackKeys([$entity => array_values($keyChunk)]);

                    if (!($response['ok'] ?? false) && !empty($response['errors_by_entity'])) {
                        $this->mergeRollbackMessageMap($result['errors_by_entity'], (array) $response['errors_by_entity']);
                    }

                    $deletedByEntity = (array) ($response['deleted_by_entity'] ?? []);
                    $result['deleted_count'] += array_sum(array_map('intval', $deletedByEntity));
                    $this->mergeRollbackCountMap($result['deleted_by_entity'], $deletedByEntity);
                    $this->mergeRollbackMessageMap($result['skipped_by_entity'], (array) ($response['skipped_by_entity'] ?? []));
                } catch (Throwable $exception) {
                    $this->appendRollbackMessage(
                        $result['errors_by_entity'],
                        $entity,
                        'Batch '.($chunkIndex + 1).' failed: '.$exception->getMessage(),
                    );
                }
            }
        }

        return $result;
    }

    private function countKeysByEntity(array $keysByEntity): array
    {
        $counts = [];
        foreach ($keysByEntity as $entity => $keys) {
            $counts[$entity] = count((array) $keys);
        }

        return $counts;
    }

    private function mergeRollbackCountMap(array &$target, array $source): void
    {
        foreach ($source as $entity => $count) {
            $target[$entity] = (int) ($target[$entity] ?? 0) + (int) $count;
        }
    }

    private function mergeRollbackMessageMap(array &$target, array $source): void
    {
        foreach ($source as $entity => $message) {
            $this->appendRollbackMessage(
                $target,
                (string) $entity,
                is_scalar($message) ? (string) $message : (string) json_encode($message, JSON_UNESCAPED_UNICODE),
            );
        }
    }

    private function appendRollbackMessage(array &$target, string $entity, string $message): void
    {
        $message = trim($message);
        if ($message === '') {
            return;
        }

        if (!isset($target[$entity])) {
            $target[$entity] = $message;

            return;
        }

        $messages = is_array($target[$entity]) ? $target[$entity] : [$target[$entity]];
        $messages[] = $message;
        $target[$entity] = array_values(array_unique($messages));
    }

    private function findBlockingRun(): ?SyncRun
    {
        if (!$this->runsTableAvailable()) {
            return null;
        }

        $threshold = now()->subMinutes(self::BLOCKING_RUN_TTL_MINUTES);

        return SyncRun::query()
            ->whereIn('status', ['queued', 'running'])
            ->where('updated_at', '>=', $threshold)
            ->latest('id')
            ->first($this->runColumns);
    }

    private function expireStaleRuns(): void
    {
        if (!$this->runsTableAvailable()) {
            return;
        }

        $threshold = now()->subMinutes(self::BLOCKING_RUN_TTL_MINUTES);

        SyncRun::query()
            ->whereIn('status', ['queued', 'running'])
            ->where('updated_at', '<', $threshold)
            ->update([
                'status' => 'failed',
                'finished_at' => now(),
                'error_summary' => 'Run stopped sending heartbeats for more than '.self::BLOCKING_RUN_TTL_MINUTES.' minutes. Background worker may have exited.',
            ]);
    }

    private function runsTableAvailable(): bool
    {
        try {
            return Schema::hasTable((new SyncRun())->getTable());
        } catch (Throwable) {
            return false;
        }
    }

    private function syncStorageUnavailable(): JsonResponse
    {
        return response()->json([
            'message' => 'Sync storage is not initialized yet. Run database migrations first.',
        ], 503);
    }

    private function dispatchBackgroundProcess(int $runId): void
    {
        $phpBinary = PHP_BINARY;
        $artisan = base_path('artisan');
        $logFile = storage_path('logs/sync-run-'.$runId.'.log');

        if (DIRECTORY_SEPARATOR === '\\') {
            $command = sprintf(
                'start "" /B %s %s sync:run-single %d >> %s 2>&1',
                escapeshellarg($phpBinary),
                escapeshellarg($artisan),
                (int) $runId,
                escapeshellarg($logFile),
            );
            pclose(popen($command, 'r'));

            return;
        }

        $command = sprintf(
            '%s %s sync:run-single %d >> %s 2>&1 &',
            escapeshellcmd($phpBinary),
            escapeshellarg($artisan),
            (int) $runId,
            escapeshellarg($logFile),
        );

        exec($command);
    }
}
