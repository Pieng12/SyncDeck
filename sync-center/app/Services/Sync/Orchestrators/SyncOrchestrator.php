<?php

namespace App\Services\Sync\Orchestrators;

use App\Models\Sync\SyncComparisonLog;
use App\Models\Sync\SyncManualDeletion;
use App\Models\Sync\SyncRun;
use App\Services\Sync\Comparisons\ComparisonService;
use App\Services\Sync\Connectors\SourceConnector;
use App\Services\Sync\Mappers\ConfigRecordMapper;
use App\Services\Sync\State\SyncStateRepository;
use App\Services\Sync\SyncEventLogger;
use App\Services\Sync\Writers\TargetApiWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Core sync execution engine.
 *
 * Lifecycle for every run:
 *   1. Resolve entity execution order via DAG topological sort of `depends_on`.
 *   2. Restore records queued in `sync_manual_deletions` (from prior rollbacks
 *      or single-record removals) without requiring a full force resync.
 *   3. Read incremental batches past each entity's watermark in `sync_offsets`.
 *   4. Optionally skip already-existing keys (`skipped_existing`) when
 *      `SYNC_UPSERT_EXISTING_RECORDS=false` and the run is not forced.
 *   5. Batch-upsert to Target via `TargetApiWriter` and record per-row outcomes
 *      (`sent`, `skipped_target`, `failed`) into `sync_record_logs`.
 *   6. Advance watermarks after each flushed batch; check `shouldStopRun()`
 *      between batches so Pause/Rollback stops cleanly.
 *   7. Optionally run bidirectional reconciliation if `SYNC_BIDIRECTIONAL_ENABLED=true`.
 */
class SyncOrchestrator
{
    private array $gatewayRecordsCache = [];
    private const META_DELETED_TOTAL = 'deleted_total';
    private const META_DELETED_BY_ENTITY = 'deleted_by_entity';
    private const RECENT_PROGRESS_LIMIT = 20;

    public function __construct(
        private readonly SourceConnector $source,
        private readonly ConfigRecordMapper $mapper,
        private readonly TargetApiWriter $writer,
        private readonly SyncStateRepository $state,
        private readonly SyncEventLogger $logger,
        private readonly ComparisonService $comparison,
    ) {
    }

    public function run(SyncRun $run): void
    {
        $entity = $run->entity;
        $entities = $this->resolveEntitiesForRun($entity);
        $batchSize = (int) config('sync.batch_size', 200);
        $transferBatchSize = max(1, (int) config('sync.transfer_batch_size', 25));
        $persistEveryBatches = max(1, (int) config('sync.run_update_every_batches', 10));
        $sleepBetweenBatchesUs = max(0, (int) config('sync.sleep_between_batches_ms', 50)) * 1000;
        $gcEveryBatches = max(0, (int) config('sync.garbage_collect_every_batches', 50));
        $upsertExistingRecords = (bool) config('sync.upsert_existing_records', true);
        $flushedBatchCounter = 0;

        $existingMeta = (array) ($run->meta ?? []);
        $entityProgress = $this->prepareEntityProgress((array) ($existingMeta['entity_progress'] ?? []), $entities);

        $sourceCount = max(0, (int) ($run->source_count ?? 0));
        $upsertedCount = max(0, (int) ($run->upserted_count ?? 0));
        $failedCount = max(0, (int) ($run->failed_count ?? 0));
        $skippedExistingCount = max(0, (int) ($existingMeta['skipped_existing_count'] ?? 0));
        $skippedTargetCount = max(0, (int) ($existingMeta['skipped_target_count'] ?? 0));
        $processedEntities = array_values(array_unique(array_filter(
            (array) ($existingMeta['processed_entities'] ?? []),
            fn ($name) => is_string($name) && $name !== '',
        )));
        $syncedExternalKeys = $this->normalizeSyncedExternalKeys((array) ($existingMeta['synced_external_keys'] ?? []));

        $entityWatermarks = [];
        $remainingRecords = 0;
        $plannedRecordsByEntity = [];
        $pendingManualRestoresByEntity = [];

        $existingProcessedRecords = max(0, (int) ($existingMeta['processed_records'] ?? 0));
        $currentProcessedRecords = $upsertedCount + $failedCount + $skippedExistingCount + $skippedTargetCount;
        $hasExistingProgress = $sourceCount > 0
            || $upsertedCount > 0
            || $failedCount > 0
            || $skippedExistingCount > 0
            || $skippedTargetCount > 0
            || $existingProcessedRecords > 0
            || $processedEntities !== [];

        foreach ($entities as $name) {
            $entityWatermarks[$name] = $run->force && !$hasExistingProgress
                ? []
                : $this->state->getWatermark($name);

            $pendingManual = SyncManualDeletion::query()
                ->where('entity', $name)
                ->where('status', 'pending')
                ->count();

            $pendingManualRestoresByEntity[$name] = $pendingManual;

            $plannedRecords = $this->source->countDelta($name, $entityWatermarks[$name]) + $pendingManual;
            $plannedRecordsByEntity[$name] = max(0, (int) $plannedRecords);
            $remainingRecords += $plannedRecordsByEntity[$name];
        }

        $storedTotalRecords = max(0, (int) ($existingMeta['total_records'] ?? 0));
        $computedTotalRecords = $sourceCount + $remainingRecords;
        $totalRecords = max($storedTotalRecords, $computedTotalRecords);
        $processedRecords = max($existingProcessedRecords, $currentProcessedRecords);

        $initialMeta = $existingMeta;
        $initialMeta['total_records'] = $totalRecords;
        $initialMeta['total_records_by_entity'] = $plannedRecordsByEntity;
        $initialMeta['processed_records'] = $processedRecords;
        $initialMeta['processed_entities'] = $processedEntities;
        $initialMeta['synced_external_keys'] = $this->serializeSyncedExternalKeys($syncedExternalKeys);
        $initialMeta['synced_external_key_counts'] = $this->countTrackedSyncedExternalKeys($syncedExternalKeys);
        $initialMeta['synced_external_keys_limited'] = $this->hasLimitedSyncedExternalKeys($syncedExternalKeys);
        $initialMeta['pending_restore_by_entity'] = $pendingManualRestoresByEntity;
        $initialMeta['pending_restore_total'] = array_sum($pendingManualRestoresByEntity);
        $initialMeta['phase'] = 'transfer';
        $initialMeta['requested_entity'] = $entity;
        $initialMeta['effective_entities'] = $entities;
        $initialMeta['dependency_entities'] = $entity === 'all' ? [] : array_values(array_diff($entities, [$entity]));
        $initialMeta['entity_progress'] = $entityProgress;
        $initialMeta['sync_order_note'] = $entity === 'all'
            ? 'Global sync executes entities in DAG dependency order.'
            : 'Parent dependencies are automatically synchronized before the selected entity.';

        $run->update(['meta' => $initialMeta]);
        $this->logger->logRunStarted($run);

        foreach ($entities as $name) {
            if (in_array($name, $processedEntities, true)) {
                continue;
            }

            $watermark = $entityWatermarks[$name] ?? [];

            $this->logger->logEntityStarted($run, $name);
            $this->markEntityProgress($entityProgress, $name, 'running', 'Starting entity transfer.');
            $this->persistProgress(
                run: $run,
                name: $name,
                sourceCount: $sourceCount,
                upsertedCount: $upsertedCount,
                failedCount: $failedCount,
                skippedExistingCount: $skippedExistingCount,
                skippedTargetCount: $skippedTargetCount,
                processedEntities: $processedEntities,
                totalRecords: $totalRecords,
                syncedExternalKeys: $syncedExternalKeys,
                entityProgress: $entityProgress,
            );

            $this->restoreManualDeletions(
                run: $run,
                entity: $name,
                sourceCount: $sourceCount,
                upsertedCount: $upsertedCount,
                failedCount: $failedCount,
                skippedExistingCount: $skippedExistingCount,
                skippedTargetCount: $skippedTargetCount,
                processedEntities: $processedEntities,
                totalRecords: $totalRecords,
                syncedExternalKeys: $syncedExternalKeys,
                entityProgress: $entityProgress,
            );

            while (true) {
                if ($this->shouldStopRun($run)) {
                    $this->persistProgress(
                        run: $run,
                        name: $name,
                        sourceCount: $sourceCount,
                        upsertedCount: $upsertedCount,
                        failedCount: $failedCount,
                        skippedExistingCount: $skippedExistingCount,
                        skippedTargetCount: $skippedTargetCount,
                        processedEntities: $processedEntities,
                        totalRecords: $totalRecords,
                        syncedExternalKeys: $syncedExternalKeys,
                        entityProgress: $entityProgress,
                    );
                    $this->logger->logEntityFinished($run, $name, 'paused', 'Sync paused by operator.');

                    return;
                }

                $records = $this->source->fetchDelta($name, $watermark, $batchSize);
                if ($records === []) {
                    break;
                }

                $mappedRecords = array_map(fn (array $record) => $this->mapper->map($name, $record), $records);
                $externalKeys = array_values(array_unique(array_filter(
                    array_map(fn (array $mapped) => trim((string) ($mapped['external_key'] ?? '')), $mappedRecords),
                    fn (string $value) => $value !== '',
                )));

                $shouldSkipExisting = !$run->force && !$upsertExistingRecords;
                $existingKeys = $shouldSkipExisting
                    ? $this->writer->existingExternalKeys($name, $externalKeys)
                    : [];
                $existingLookup = array_fill_keys($existingKeys, true);
                $pendingBatch = [];
                $pendingWatermark = $watermark;
                $lastProcessedKey = $watermark['last_key'] ?? $watermark['last_id'] ?? null;

                foreach ($mappedRecords as $index => $mapped) {
                    if ($this->shouldStopRun($run)) {
                        $this->persistProgress(
                            run: $run,
                            name: $name,
                            sourceCount: $sourceCount,
                            upsertedCount: $upsertedCount,
                            failedCount: $failedCount,
                            skippedExistingCount: $skippedExistingCount,
                            skippedTargetCount: $skippedTargetCount,
                            processedEntities: $processedEntities,
                            totalRecords: $totalRecords,
                            syncedExternalKeys: $syncedExternalKeys,
                            entityProgress: $entityProgress,
                        );
                        $this->logger->logEntityFinished($run, $name, 'paused', 'Sync paused by operator.');

                        return;
                    }

                    $sourceCount++;
                    $this->incrementEntitySourceCount($entityProgress, $name);
                    $externalKey = trim((string) ($mapped['external_key'] ?? ''));
                    $lastProcessedKey = (string) ($records[$index]['_sync_key'] ?? $lastProcessedKey ?? '');

                    if ($shouldSkipExisting && $externalKey !== '' && isset($existingLookup[$externalKey])) {
                        $skippedExistingCount++;
                        $reason = 'Already exists in target and upsert mode is disabled.';
                        $this->recordProgressItem($entityProgress, $name, 'skipped_existing', $externalKey, $reason);
                        $this->appendRecordLog($run, $name, 'skipped_existing', $externalKey, $reason, $mapped);
                        $pendingWatermark = [
                            'last_key' => $lastProcessedKey,
                            'synced_at' => now()->toIso8601String(),
                        ];
                        continue;
                    }

                    $pendingBatch[] = $mapped;
                    $pendingWatermark = [
                        'last_key' => $lastProcessedKey,
                        'synced_at' => now()->toIso8601String(),
                    ];

                    if (count($pendingBatch) >= $transferBatchSize) {
                        [$upsertedCount, $skippedTargetCount, $failedCount] = $this->flushBatch(
                            run: $run,
                            entity: $name,
                            payloads: $pendingBatch,
                            upsertedCount: $upsertedCount,
                            skippedTargetCount: $skippedTargetCount,
                            failedCount: $failedCount,
                            syncedExternalKeys: $syncedExternalKeys,
                            entityProgress: $entityProgress,
                        );

                        $watermark = $pendingWatermark;
                        $this->state->updateWatermark($name, $watermark, $run->id);
                        $flushedBatchCounter++;

                        if ($flushedBatchCounter % $persistEveryBatches === 0) {
                            $this->persistProgress(
                                run: $run,
                                name: $name,
                                sourceCount: $sourceCount,
                                upsertedCount: $upsertedCount,
                                failedCount: $failedCount,
                                skippedExistingCount: $skippedExistingCount,
                                skippedTargetCount: $skippedTargetCount,
                                processedEntities: $processedEntities,
                                totalRecords: $totalRecords,
                                syncedExternalKeys: $syncedExternalKeys,
                                entityProgress: $entityProgress,
                            );
                        }

                        if ($gcEveryBatches > 0 && $flushedBatchCounter % $gcEveryBatches === 0) {
                            gc_collect_cycles();
                        }

                        if ($sleepBetweenBatchesUs > 0) {
                            usleep($sleepBetweenBatchesUs);
                        }

                        $pendingBatch = [];
                        if ($this->shouldStopRun($run)) {
                            $this->logger->logEntityFinished($run, $name, 'paused', 'Sync paused by operator.');

                            return;
                        }
                    }
                }

                if ($pendingBatch !== []) {
                    [$upsertedCount, $skippedTargetCount, $failedCount] = $this->flushBatch(
                        run: $run,
                        entity: $name,
                        payloads: $pendingBatch,
                        upsertedCount: $upsertedCount,
                        skippedTargetCount: $skippedTargetCount,
                        failedCount: $failedCount,
                        syncedExternalKeys: $syncedExternalKeys,
                        entityProgress: $entityProgress,
                    );

                    $watermark = $pendingWatermark;
                    $this->state->updateWatermark($name, $watermark, $run->id);
                    $flushedBatchCounter++;

                    $this->persistProgress(
                        run: $run,
                        name: $name,
                        sourceCount: $sourceCount,
                        upsertedCount: $upsertedCount,
                        failedCount: $failedCount,
                        skippedExistingCount: $skippedExistingCount,
                        skippedTargetCount: $skippedTargetCount,
                        processedEntities: $processedEntities,
                        totalRecords: $totalRecords,
                        syncedExternalKeys: $syncedExternalKeys,
                        entityProgress: $entityProgress,
                    );

                    if ($sleepBetweenBatchesUs > 0) {
                        usleep($sleepBetweenBatchesUs);
                    }

                    $pendingBatch = [];
                    if ($this->shouldStopRun($run)) {
                        $this->logger->logEntityFinished($run, $name, 'paused', 'Sync paused by operator.');

                        return;
                    }
                }

                $fetchedRecordCount = count($records);
                unset($records, $mappedRecords, $externalKeys, $existingKeys, $existingLookup);

                if ($fetchedRecordCount < $batchSize) {
                    break;
                }
            }

            $this->state->updateWatermark($name, $watermark, $run->id);

            $processedEntities[] = $name;
            $entityFailedCount = (int) ($entityProgress[$name]['failed_count'] ?? 0);
            $this->markEntityProgress(
                $entityProgress,
                $name,
                $entityFailedCount > 0 ? 'partial' : 'succeeded',
                $entityFailedCount > 0 ? 'Entity transfer finished with some failures.' : 'Entity transfer completed.',
            );

            $this->persistProgress(
                run: $run,
                name: $name,
                sourceCount: $sourceCount,
                upsertedCount: $upsertedCount,
                failedCount: $failedCount,
                skippedExistingCount: $skippedExistingCount,
                skippedTargetCount: $skippedTargetCount,
                processedEntities: $processedEntities,
                totalRecords: $totalRecords,
                syncedExternalKeys: $syncedExternalKeys,
                entityProgress: $entityProgress,
            );

            $this->logger->logEntityFinished($run, $name, 'processed');
        }

        $bidirectionalEnabled = (bool) config('sync.bidirectional_enabled', false);
        if ($bidirectionalEnabled) {
            $this->runBidirectionalSync($run, $entities);
        }

        $meta = (array) ($run->meta ?? []);
        $meta['skipped_existing_count'] = $skippedExistingCount;
        $meta['skipped_target_count'] = $skippedTargetCount;
        $meta['processed_entities'] = $processedEntities;
        $processedRecords = $upsertedCount + $failedCount + $skippedExistingCount + $skippedTargetCount;
        $effectiveTotalRecords = max(
            $totalRecords,
            $this->sumCountMap((array) ($meta['total_records_by_entity'] ?? [])),
            $sourceCount,
            $processedRecords,
        );
        $meta['total_records'] = $effectiveTotalRecords;
        $meta['processed_records'] = $processedRecords;
        $meta['synced_external_keys'] = $this->serializeSyncedExternalKeys($syncedExternalKeys);
        $meta['synced_external_key_counts'] = $this->countTrackedSyncedExternalKeys($syncedExternalKeys);
        $meta['synced_external_keys_limited'] = $this->hasLimitedSyncedExternalKeys($syncedExternalKeys);
        $meta['pending_restore_by_entity'] = $pendingManualRestoresByEntity;
        $meta['pending_restore_total'] = array_sum($pendingManualRestoresByEntity);
        $meta['total_records_by_entity'] = (array) ($meta['total_records_by_entity'] ?? $plannedRecordsByEntity);
        $meta['phase'] = $bidirectionalEnabled ? 'comparison' : 'transfer';
        $meta['entity_progress'] = $entityProgress;
        $meta['effective_entities'] = $entities;
        $meta['dependency_entities'] = $entity === 'all' ? [] : array_values(array_diff($entities, [$entity]));

        $finalStatus = $failedCount > 0 ? 'partial' : 'succeeded';

        $run->update([
            'source_count' => $sourceCount,
            'upserted_count' => $upsertedCount,
            'failed_count' => $failedCount,
            'meta' => $meta,
            'status' => $finalStatus,
            'finished_at' => now(),
        ]);

        $this->logger->logRunFinished($run->fresh(), $finalStatus);
    }

    public function runComparisonAndResolve(SyncRun $run): void
    {
        $entities = $this->resolveEntitiesForRun($run->entity);
        $this->runBidirectionalSync($run, $entities);

        $run = $run->fresh();
        if ($run->finished_at === null) {
            $run->update([
                'status' => 'succeeded',
                'finished_at' => now(),
            ]);
        }
    }

    public function resolveEntitiesForRun(string $requestedEntity): array
    {
        $configuredEntities = array_keys((array) config('sync.entities', []));

        if ($requestedEntity === 'all') {
            return $this->sortEntitiesWithDependencies($configuredEntities);
        }

        return $this->sortEntitiesWithDependencies([$requestedEntity]);
    }

    /**
     * Topological sort over `config('sync.entities.*.depends_on')` so parent
     * tables are always synchronized before any child tables that reference them.
     * Example: categories -> products, customers -> orders -> order_items.
     */
    private function sortEntitiesWithDependencies(array $entities): array
    {
        $registry = (array) config('sync.entities', []);

        $candidates = array_values(array_unique(array_filter(
            $entities,
            fn ($value) => is_string($value) && $value !== '' && isset($registry[$value]),
        )));

        usort($candidates, function (string $left, string $right) use ($registry): int {
            $leftOrder = (int) ($registry[$left]['order'] ?? 100);
            $rightOrder = (int) ($registry[$right]['order'] ?? 100);

            return $leftOrder <=> $rightOrder ?: $left <=> $right;
        });

        $resolved = [];
        $visiting = [];

        $visit = function (string $entity) use (&$visit, &$resolved, &$visiting, $registry): void {
            if (in_array($entity, $resolved, true) || isset($visiting[$entity])) {
                return;
            }

            $visiting[$entity] = true;
            foreach ((array) ($registry[$entity]['depends_on'] ?? []) as $dependency) {
                if (!is_string($dependency) || $dependency === '' || !isset($registry[$dependency])) {
                    continue;
                }

                $visit($dependency);
            }
            unset($visiting[$entity]);

            $resolved[] = $entity;
        };

        foreach ($candidates as $entity) {
            $visit($entity);
        }

        return array_values(array_unique($resolved));
    }

    private function prepareEntityProgress(array $existingProgress, array $entities): array
    {
        $progress = [];

        foreach ($entities as $index => $entity) {
            $current = is_array($existingProgress[$entity] ?? null) ? $existingProgress[$entity] : [];
            $progress[$entity] = array_merge([
                'order' => $index + 1,
                'status' => $current['status'] ?? 'queued',
                'source_count' => (int) ($current['source_count'] ?? 0),
                'sent_count' => (int) ($current['sent_count'] ?? 0),
                'skipped_existing_count' => (int) ($current['skipped_existing_count'] ?? 0),
                'skipped_target_count' => (int) ($current['skipped_target_count'] ?? 0),
                'failed_count' => (int) ($current['failed_count'] ?? 0),
                'processed_count' => (int) ($current['processed_count'] ?? 0),
                'started_at' => $current['started_at'] ?? null,
                'finished_at' => $current['finished_at'] ?? null,
                'last_message' => $current['last_message'] ?? 'Waiting in queue.',
                'last_external_key' => $current['last_external_key'] ?? null,
                'recent_sent' => array_slice((array) ($current['recent_sent'] ?? []), -self::RECENT_PROGRESS_LIMIT),
                'recent_skipped' => array_slice((array) ($current['recent_skipped'] ?? []), -self::RECENT_PROGRESS_LIMIT),
                'recent_failed' => array_slice((array) ($current['recent_failed'] ?? []), -self::RECENT_PROGRESS_LIMIT),
            ], $current);

            $progress[$entity]['order'] = $index + 1;
            $progress[$entity]['recent_sent'] = array_slice((array) ($progress[$entity]['recent_sent'] ?? []), -self::RECENT_PROGRESS_LIMIT);
            $progress[$entity]['recent_skipped'] = array_slice((array) ($progress[$entity]['recent_skipped'] ?? []), -self::RECENT_PROGRESS_LIMIT);
            $progress[$entity]['recent_failed'] = array_slice((array) ($progress[$entity]['recent_failed'] ?? []), -self::RECENT_PROGRESS_LIMIT);
        }

        return $progress;
    }

    private function markEntityProgress(array &$progress, string $entity, string $status, string $message): void
    {
        $this->ensureEntityProgress($progress, $entity);
        $progress[$entity]['status'] = $status;
        $progress[$entity]['last_message'] = $message;

        if ($status === 'running' && empty($progress[$entity]['started_at'])) {
            $progress[$entity]['started_at'] = now()->toIso8601String();
        }

        if (in_array($status, ['succeeded', 'failed', 'partial', 'paused'], true)) {
            $progress[$entity]['finished_at'] = now()->toIso8601String();
        }
    }

    private function incrementEntitySourceCount(array &$progress, string $entity, int $amount = 1): void
    {
        $this->ensureEntityProgress($progress, $entity);
        $progress[$entity]['source_count'] = max(0, (int) ($progress[$entity]['source_count'] ?? 0)) + max(0, $amount);
    }

    private function recordProgressItem(array &$progress, string $entity, string $type, ?string $externalKey, string $reason): void
    {
        $this->ensureEntityProgress($progress, $entity);

        $externalKey = trim((string) $externalKey);
        $item = [
            'external_key' => $externalKey !== '' ? $externalKey : '-',
            'reason' => $reason !== '' ? $reason : 'No additional details returned.',
            'at' => now()->toIso8601String(),
        ];

        if ($type === 'sent') {
            $progress[$entity]['sent_count'] = ((int) ($progress[$entity]['sent_count'] ?? 0)) + 1;
            $progress[$entity]['recent_sent'][] = $item;
            $progress[$entity]['recent_sent'] = array_slice($progress[$entity]['recent_sent'], -self::RECENT_PROGRESS_LIMIT);
        } elseif ($type === 'failed') {
            $progress[$entity]['failed_count'] = ((int) ($progress[$entity]['failed_count'] ?? 0)) + 1;
            $progress[$entity]['recent_failed'][] = $item;
            $progress[$entity]['recent_failed'] = array_slice($progress[$entity]['recent_failed'], -self::RECENT_PROGRESS_LIMIT);
        } elseif ($type === 'skipped_existing') {
            $progress[$entity]['skipped_existing_count'] = ((int) ($progress[$entity]['skipped_existing_count'] ?? 0)) + 1;
            $progress[$entity]['recent_skipped'][] = array_merge($item, ['source' => 'existing_target']);
            $progress[$entity]['recent_skipped'] = array_slice($progress[$entity]['recent_skipped'], -self::RECENT_PROGRESS_LIMIT);
        } elseif ($type === 'skipped_target') {
            $progress[$entity]['skipped_target_count'] = ((int) ($progress[$entity]['skipped_target_count'] ?? 0)) + 1;
            $progress[$entity]['recent_skipped'][] = array_merge($item, ['source' => 'target_api']);
            $progress[$entity]['recent_skipped'] = array_slice($progress[$entity]['recent_skipped'], -self::RECENT_PROGRESS_LIMIT);
        }

        $progress[$entity]['processed_count'] = ((int) ($progress[$entity]['processed_count'] ?? 0)) + 1;
        $progress[$entity]['last_external_key'] = $item['external_key'];
        $progress[$entity]['last_message'] = $item['reason'];
    }

    private function ensureEntityProgress(array &$progress, string $entity): void
    {
        if (isset($progress[$entity]) && is_array($progress[$entity])) {
            return;
        }

        $progress[$entity] = [
            'order' => count($progress) + 1,
            'status' => 'queued',
            'source_count' => 0,
            'sent_count' => 0,
            'skipped_existing_count' => 0,
            'skipped_target_count' => 0,
            'failed_count' => 0,
            'processed_count' => 0,
            'started_at' => null,
            'finished_at' => null,
            'last_message' => 'Waiting in queue.',
            'last_external_key' => null,
            'recent_sent' => [],
            'recent_skipped' => [],
            'recent_failed' => [],
        ];
    }

    private function runBidirectionalSync(SyncRun $run, array $entities): void
    {
        $this->logger->logMessage($run, 'info', 'Starting bidirectional reconciliation phase...');
        $comparisonFailures = [];

        foreach ($entities as $entity) {
            if ($this->shouldStopRun($run)) {
                return;
            }

            try {
                $this->logger->logMessage($run, 'info', "Comparing records for entity: {$entity}");
                $discrepancies = $this->comparison->compare($entity, $run, $run->force);

                $missingTarget = $discrepancies['missing_in_target'] ?? [];
                $missingSource = $discrepancies['missing_in_source'] ?? [];
                $totalDiscrepancies = count($missingTarget) + count($missingSource);

                $meta = (array) ($run->meta ?? []);
                $meta['phase'] = 'comparison';
                $meta['comparison_total_records'] = $totalDiscrepancies;
                $meta['comparison_processed_records'] = 0;
                $meta['current_entity'] = $entity;
                $run->update(['meta' => $meta]);

                if ($missingTarget !== []) {
                    $this->handleMissingInTarget($run, $entity, $missingTarget);
                }

                if ($missingSource !== []) {
                    $this->handleMissingInSource($run, $entity, $missingSource);
                }

                $this->logger->logMessage($run, 'info', "Comparison complete for entity: {$entity}");
            } catch (\Throwable $e) {
                $comparisonFailures[] = ['entity' => $entity, 'error' => $e->getMessage()];
                $this->logger->logMessage($run, 'error', "Bidirectional sync error for {$entity}: {$e->getMessage()}");
            }
        }

        if ($comparisonFailures !== []) {
            $firstFailure = $comparisonFailures[0];
            $run->update([
                'status' => 'partial',
                'error_summary' => 'Bidirectional sync failed for '.$firstFailure['entity'].': '.$firstFailure['error'],
                'finished_at' => now(),
            ]);
        }

        $this->logger->logMessage($run, 'info', 'Bidirectional reconciliation phase completed.');
    }

    private function incrementBidirectionalProgress(SyncRun $run): void
    {
        $meta = (array) ($run->meta ?? []);
        $meta['comparison_processed_records'] = ((int) ($meta['comparison_processed_records'] ?? 0)) + 1;
        $run->update(['meta' => $meta]);
    }

    private function handleMissingInTarget(SyncRun $run, string $entity, array $missingRecords): void
    {
        $batchSize = max(1, (int) config('sync.transfer_batch_size', 25));

        foreach (array_chunk($missingRecords, $batchSize) as $batch) {
            foreach ($batch as $record) {
                if ($this->shouldStopRun($run)) {
                    return;
                }

                $externalKey = (string) ($record['external_key'] ?? '');
                if ($externalKey === '') {
                    continue;
                }

                try {
                    $sourceRecord = $this->getSourceRecordByExternalKey($entity, $externalKey);
                    if (!$sourceRecord) {
                        SyncComparisonLog::create([
                            'sync_run_id' => $run->id,
                            'entity' => $entity,
                            'discrepancy_type' => 'missing_in_target',
                            'external_key' => $externalKey,
                            'status' => 'ignored',
                            'resolution' => ['reason' => 'Source record not found'],
                        ]);
                        continue;
                    }

                    $mappedRecord = $this->mapper->map($entity, $sourceRecord);
                    $result = $this->writer->upsert($entity, $mappedRecord);

                    if ($result['ok'] ?? false) {
                        try {
                            $run->increment('upserted_count');
                        } catch (\Throwable) {
                        }
                        SyncComparisonLog::create([
                            'sync_run_id' => $run->id,
                            'entity' => $entity,
                            'discrepancy_type' => 'missing_in_target',
                            'external_key' => $externalKey,
                            'status' => 'resolved',
                            'resolution' => ['action' => 'recreated'],
                        ]);
                    } else {
                        try {
                            $run->increment('failed_count');
                        } catch (\Throwable) {
                        }
                        SyncComparisonLog::create([
                            'sync_run_id' => $run->id,
                            'entity' => $entity,
                            'discrepancy_type' => 'missing_in_target',
                            'external_key' => $externalKey,
                            'status' => 'detected',
                            'resolution' => ['reason' => $result['reason'] ?? 'Unknown error'],
                        ]);
                    }
                } catch (\Throwable $e) {
                    SyncComparisonLog::create([
                        'sync_run_id' => $run->id,
                        'entity' => $entity,
                        'discrepancy_type' => 'missing_in_target',
                        'external_key' => $externalKey,
                        'status' => 'detected',
                        'resolution' => ['reason' => $e->getMessage()],
                    ]);
                }

                $this->incrementBidirectionalProgress($run);
            }
        }
    }

    private function handleMissingInSource(SyncRun $run, string $entity, array $missingRecords): void
    {
        $batchSize = max(1, (int) config('sync.transfer_batch_size', 25));

        foreach (array_chunk($missingRecords, $batchSize) as $batch) {
            foreach ($batch as $record) {
                if ($this->shouldStopRun($run)) {
                    return;
                }

                $externalKey = (string) ($record['external_key'] ?? '');
                if ($externalKey === '') {
                    continue;
                }

                try {
                    $result = $this->writer->deleteByExternalKey($entity, $externalKey);

                    if ($result['ok'] ?? false) {
                        $this->incrementDeletedMeta($run, $entity, 1);
                        SyncComparisonLog::create([
                            'sync_run_id' => $run->id,
                            'entity' => $entity,
                            'discrepancy_type' => 'missing_in_source',
                            'external_key' => $externalKey,
                            'status' => 'resolved',
                            'resolution' => ['action' => 'deleted'],
                        ]);
                    } else {
                        SyncComparisonLog::create([
                            'sync_run_id' => $run->id,
                            'entity' => $entity,
                            'discrepancy_type' => 'missing_in_source',
                            'external_key' => $externalKey,
                            'status' => 'detected',
                            'resolution' => ['reason' => $result['reason'] ?? 'Unknown error'],
                        ]);
                    }
                } catch (\Throwable $e) {
                    SyncComparisonLog::create([
                        'sync_run_id' => $run->id,
                        'entity' => $entity,
                        'discrepancy_type' => 'missing_in_source',
                        'external_key' => $externalKey,
                        'status' => 'detected',
                        'resolution' => ['reason' => $e->getMessage()],
                    ]);
                }

                $this->incrementBidirectionalProgress($run);
            }
        }
    }

    private function getSourceRecordByExternalKey(string $entity, string $externalKey): ?array
    {
        $entityConfig = (array) data_get(config('sync.entities', []), $entity, []);
        if ($entityConfig === []) {
            return null;
        }

        if ((string) config('sync.source_driver', 'gateway') === 'gateway') {
            if (!isset($this->gatewayRecordsCache[$entity])) {
                $this->gatewayRecordsCache[$entity] = [];
                $configuredKey = (string) ($entityConfig['source_key'] ?? 'id');
                $limit = max(1, (int) config('sync.batch_size', 500));
                $sinceKey = null;
                $pages = 0;

                while ($pages < 5000) {
                    $pages++;
                    $records = $this->source->fetchGatewayExport($entity, $sinceKey, $limit);
                    if ($records === null) {
                        throw new \RuntimeException('Unable to fetch gateway export for '.$entity.' while resolving '.$externalKey.'.');
                    }

                    if ($records === []) {
                        break;
                    }

                    foreach ($records as $record) {
                        if (!is_array($record)) {
                            continue;
                        }

                        if (!isset($record['_sync_key']) && array_key_exists($configuredKey, $record)) {
                            $record['_sync_key'] = (string) ($record[$configuredKey] ?? '');
                        }

                        $mapped = $this->mapper->map($entity, $record);
                        $recordExternalKey = trim((string) ($mapped['external_key'] ?? ''));
                        if ($recordExternalKey !== '') {
                            $this->gatewayRecordsCache[$entity][$recordExternalKey] = $record;
                        }
                    }

                    $last = end($records);
                    if (!is_array($last)) {
                        break;
                    }

                    $lastKey = trim((string) ($last['_sync_key'] ?? ($last[$configuredKey] ?? '')));
                    if ($lastKey === '' || $lastKey === $sinceKey || count($records) < $limit) {
                        break;
                    }

                    $sinceKey = $lastKey;
                }
            }

            return $this->gatewayRecordsCache[$entity][$externalKey] ?? null;
        }

        $table = (string) ($entityConfig['source_table'] ?? '');
        $keyColumn = (string) ($entityConfig['source_key'] ?? 'id');
        $keyType = (string) ($entityConfig['key_type'] ?? 'int');

        if ($table === '' || $keyColumn === '') {
            return null;
        }

        $connectionName = (string) config('sync.source_connection', 'source_readonly');
        $rawKey = $this->mapper->stripKeyPrefix($entity, $externalKey);
        $typedKey = $this->source->castKeyValue($rawKey, $keyType);

        try {
            $row = DB::connection($connectionName)
                ->table($table)
                ->where($keyColumn, $typedKey)
                ->first();

            if (!$row) {
                return null;
            }

            $record = (array) $row;
            $record['_sync_key'] = (string) $rawKey;
            $record['_sync_source_table'] = $table;
            $record['_sync_source_key'] = $keyColumn;

            return $record;
        } catch (\Throwable) {
            return null;
        }
    }

    private function getSourceRecordsByExternalKeys(string $entity, array $externalKeys): array
    {
        $externalKeys = array_values(array_unique(array_filter(
            array_map(fn ($key) => trim((string) $key), $externalKeys),
            fn (string $key) => $key !== '',
        )));

        if ($externalKeys === []) {
            return [];
        }

        if ((string) config('sync.source_driver', 'gateway') === 'gateway') {
            $records = [];
            foreach ($externalKeys as $externalKey) {
                $record = $this->getSourceRecordByExternalKey($entity, $externalKey);
                if ($record !== null) {
                    $records[$externalKey] = $record;
                }
            }

            return $records;
        }

        $entityConfig = (array) data_get(config('sync.entities', []), $entity, []);
        $table = (string) ($entityConfig['source_table'] ?? '');
        $keyColumn = (string) ($entityConfig['source_key'] ?? 'id');
        $keyType = (string) ($entityConfig['key_type'] ?? 'int');
        $connectionName = (string) config('sync.source_connection', 'source_readonly');

        if ($table === '' || $keyColumn === '' || !Schema::connection($connectionName)->hasTable($table)) {
            return [];
        }

        $rawToExternal = [];
        foreach ($externalKeys as $externalKey) {
            $raw = $this->mapper->stripKeyPrefix($entity, $externalKey);
            $rawToExternal[(string) $raw] = $externalKey;
        }

        $records = [];
        $typedRawKeys = array_map(fn (string $raw) => $this->source->castKeyValue($raw, $keyType), array_keys($rawToExternal));

        foreach (array_chunk($typedRawKeys, 1000) as $keyChunk) {
            try {
                DB::connection($connectionName)
                    ->table($table)
                    ->whereIn($keyColumn, $keyChunk)
                    ->orderBy($keyColumn)
                    ->get()
                    ->each(function ($row) use (&$records, $rawToExternal, $table, $keyColumn): void {
                        $record = (array) $row;
                        $rawKey = trim((string) ($record[$keyColumn] ?? ''));
                        $externalKey = $rawToExternal[$rawKey] ?? null;
                        if ($externalKey === null) {
                            return;
                        }

                        $record['_sync_key'] = $rawKey;
                        $record['_sync_source_table'] = $table;
                        $record['_sync_source_key'] = $keyColumn;
                        $records[$externalKey] = $record;
                    });
            } catch (\Throwable) {
                foreach ($keyChunk as $rawKey) {
                    $externalKey = $rawToExternal[(string) $rawKey] ?? (string) $rawKey;
                    $record = $this->getSourceRecordByExternalKey($entity, $externalKey);
                    if ($record !== null) {
                        $records[$externalKey] = $record;
                    }
                }
            }
        }

        return $records;
    }

    /**
     * Cooperative cancellation check polled from DB between batches so an
     * operator clicking Pause or Rollback halts execution safely after the
     * current batch without corrupting watermarks.
     */
    private function shouldStopRun(SyncRun $run): bool
    {
        $status = SyncRun::query()->whereKey($run->id)->value('status');

        return in_array($status, ['paused', 'rolling_back', 'rolled_back', 'rolled_back_partial', 'cancelled'], true);
    }

    /**
     * Send one mapped batch to TargetApiWriter and classify each outcome:
     *   - `sent`           : accepted & stored/updated by Target (tracked for rollback).
     *   - `skipped_target` : rejected softly by Target (e.g. missing parent FK).
     *   - `failed`         : hard error returned by Target (logged to `sync_failures`).
     */
    private function flushBatch(
        SyncRun $run,
        string $entity,
        array $payloads,
        int $upsertedCount,
        int $skippedTargetCount,
        int $failedCount,
        array &$syncedExternalKeys,
        array &$entityProgress,
    ): array {
        $result = $this->writer->upsertBatch($entity, $payloads);
        $results = (array) ($result['results'] ?? []);

        if ($results === [] && (int) ($result['processed_count'] ?? 0) > 0) {
            $results = array_map(
                fn (array $payload) => [
                    'status' => 'processed',
                    'external_key' => $payload['external_key'] ?? null,
                    'message' => 'Successfully synced to target.',
                ],
                $payloads,
            );
        }

        $upsertedCount += (int) ($result['processed_count'] ?? 0);
        $skippedTargetCount += (int) ($result['skipped_count'] ?? 0);
        $failedCount += (int) ($result['failed_count'] ?? 0);
        $recordLogs = [];

        foreach ($results as $index => $batchResult) {
            $status = (string) ($batchResult['status'] ?? 'processed');
            $externalKey = trim((string) ($payloads[$index]['external_key'] ?? ($batchResult['external_key'] ?? '')));

            if ($status === 'failed') {
                $reason = (string) ($batchResult['message'] ?? 'Target API rejected record.');
                $run->failures()->create([
                    'entity' => $entity,
                    'external_key' => $externalKey !== '' ? $externalKey : null,
                    'reason' => $reason,
                    'payload' => $payloads[$index] ?? [],
                ]);
                $this->recordProgressItem($entityProgress, $entity, 'failed', $externalKey, $reason);
                $recordLogs[] = $this->makeRecordLogRow($run, $entity, 'failed', $externalKey, $reason, $payloads[$index] ?? []);
                continue;
            }

            if ($status === 'skipped') {
                $reason = (string) ($batchResult['message'] ?? 'Target API skipped this record.');
                $this->recordProgressItem($entityProgress, $entity, 'skipped_target', $externalKey, $reason);
                $recordLogs[] = $this->makeRecordLogRow($run, $entity, 'skipped_target', $externalKey, $reason, $payloads[$index] ?? []);
                continue;
            }

            $reason = (string) ($batchResult['message'] ?? 'Successfully synced to target.');
            $this->recordProgressItem($entityProgress, $entity, 'sent', $externalKey, $reason);
            $recordLogs[] = $this->makeRecordLogRow($run, $entity, 'sent', $externalKey, $reason, $payloads[$index] ?? []);

            if ($externalKey !== '') {
                $this->trackSyncedExternalKey($syncedExternalKeys, $entity, $externalKey);
            }
        }

        $this->insertRecordLogs($recordLogs);

        return [$upsertedCount, $skippedTargetCount, $failedCount];
    }

    private function persistProgress(
        SyncRun $run,
        string $name,
        int $sourceCount,
        int $upsertedCount,
        int $failedCount,
        int $skippedExistingCount,
        int $skippedTargetCount,
        array $processedEntities,
        int $totalRecords,
        array $syncedExternalKeys,
        ?array $entityProgress = null,
    ): void {
        $progressMeta = (array) ($run->meta ?? []);
        $progressMeta['skipped_existing_count'] = $skippedExistingCount;
        $progressMeta['skipped_target_count'] = $skippedTargetCount;
        $progressMeta['processed_entities'] = $processedEntities;
        $progressMeta['current_entity'] = $name;
        $processedRecords = $upsertedCount + $failedCount + $skippedExistingCount + $skippedTargetCount;
        $effectiveTotalRecords = max(
            $totalRecords,
            $this->sumCountMap((array) ($progressMeta['total_records_by_entity'] ?? [])),
            $sourceCount,
            $processedRecords,
        );
        $progressMeta['total_records'] = $effectiveTotalRecords;
        $progressMeta['processed_records'] = $processedRecords;
        $progressMeta['synced_external_keys'] = $this->serializeSyncedExternalKeys($syncedExternalKeys);
        $progressMeta['synced_external_key_counts'] = $this->countTrackedSyncedExternalKeys($syncedExternalKeys);
        $progressMeta['synced_external_keys_limited'] = $this->hasLimitedSyncedExternalKeys($syncedExternalKeys);
        $progressMeta['pending_restore_by_entity'] = (array) ($progressMeta['pending_restore_by_entity'] ?? []);
        $progressMeta['pending_restore_total'] = (int) ($progressMeta['pending_restore_total'] ?? 0);
        $progressMeta['phase'] = 'transfer';
        if ($entityProgress !== null) {
            $progressMeta['entity_progress'] = $entityProgress;
        }

        $run->update([
            'source_count' => $sourceCount,
            'upserted_count' => $upsertedCount,
            'failed_count' => $failedCount,
            'meta' => $progressMeta,
        ]);
    }

    private function sumCountMap(array $counts): int
    {
        return array_sum(array_map(static fn ($value) => max(0, (int) $value), $counts));
    }

    private function appendRecordLog(
        SyncRun $run,
        string $entity,
        string $status,
        ?string $externalKey,
        ?string $reason,
        array $payload = [],
    ): void {
        $this->insertRecordLogs([
            $this->makeRecordLogRow($run, $entity, $status, $externalKey, $reason, $payload),
        ]);
    }

    private function makeRecordLogRow(
        SyncRun $run,
        string $entity,
        string $status,
        ?string $externalKey,
        ?string $reason,
        array $payload = [],
    ): array {
        $now = now();
        $payloadStatuses = (array) config('sync.record_log_payload_statuses', ['failed']);
        $shouldStorePayload = in_array($status, $payloadStatuses, true);

        return [
            'sync_run_id' => $run->id,
            'entity' => $entity,
            'external_key' => $externalKey !== null && trim((string) $externalKey) !== '' ? trim((string) $externalKey) : null,
            'status' => $status,
            'reason' => $reason,
            'payload' => $shouldStorePayload && $payload !== [] ? json_encode($payload, JSON_UNESCAPED_UNICODE) : null,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    private function insertRecordLogs(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        try {
            if (!filter_var(config('sync.record_log_enabled', true), FILTER_VALIDATE_BOOL)) {
                return;
            }

            if (!Schema::hasTable('sync_record_logs')) {
                return;
            }

            DB::table('sync_record_logs')->insert($rows);
        } catch (\Throwable) {
            // Detailed logs must never fail the primary sync run.
        }
    }

    private function incrementDeletedMeta(SyncRun $run, string $entity, int $incrementBy): void
    {
        $meta = (array) ($run->meta ?? []);
        $total = max(0, (int) ($meta[self::META_DELETED_TOTAL] ?? 0));
        $byEntity = (array) ($meta[self::META_DELETED_BY_ENTITY] ?? []);
        $entityKey = trim((string) $entity) !== '' ? trim((string) $entity) : 'unknown';

        $byEntity[$entityKey] = max(0, (int) ($byEntity[$entityKey] ?? 0)) + max(0, $incrementBy);
        $meta[self::META_DELETED_TOTAL] = $total + max(0, $incrementBy);
        $meta[self::META_DELETED_BY_ENTITY] = $byEntity;

        $run->update(['meta' => $meta]);
    }

    /**
     * Re-send records that were previously deleted from Target (via run rollback
     * or single-record Remove) so operators don't need to Force-resync the entire
     * table just to bring back a few deleted rows.
     */
    private function restoreManualDeletions(
        SyncRun $run,
        string $entity,
        int &$sourceCount,
        int &$upsertedCount,
        int &$failedCount,
        int $skippedExistingCount,
        int &$skippedTargetCount,
        array $processedEntities,
        int $totalRecords,
        array &$syncedExternalKeys,
        array &$entityProgress,
    ): void {
        $restoreBatchSize = max(1, (int) config('sync.manual_restore_batch_size', 500));

        while (true) {
            if ($this->shouldStopRun($run)) {
                return;
            }

            $pending = SyncManualDeletion::query()
                ->where('entity', $entity)
                ->where('status', 'pending')
                ->orderBy('id')
                ->limit($restoreBatchSize)
                ->get();

            if ($pending->isEmpty()) {
                break;
            }

            $deletionsByKey = [];
            $externalKeys = [];

            foreach ($pending as $deletion) {
                $key = trim((string) $deletion->external_key);
                if ($key === '') {
                    $deletion->update(['status' => 'restored', 'restored_at' => now(), 'sync_run_id' => $run->id]);
                    continue;
                }
                $deletionsByKey[$key] = $deletion;
                $externalKeys[] = $key;
            }

            $sourceRecordsByKey = $this->getSourceRecordsByExternalKeys($entity, $externalKeys);
            $payloads = [];
            $payloadDeletionIds = [];
            $missingSourceIds = [];
            $recordLogs = [];

            foreach ($externalKeys as $externalKey) {
                $deletion = $deletionsByKey[$externalKey] ?? null;
                if (!$deletion) {
                    continue;
                }

                $sourceRecord = $sourceRecordsByKey[$externalKey] ?? null;
                $sourceCount++;
                $this->incrementEntitySourceCount($entityProgress, $entity);

                if (!$sourceRecord) {
                    $reason = 'Skipped restore: record no longer exists in source database.';
                    $this->recordProgressItem($entityProgress, $entity, 'skipped_target', $externalKey, $reason);
                    $recordLogs[] = $this->makeRecordLogRow($run, $entity, 'skipped_target', $externalKey, $reason);
                    $skippedTargetCount++;
                    $missingSourceIds[] = $deletion->id;
                    continue;
                }

                $payloads[] = $this->mapper->map($entity, $sourceRecord);
                $payloadDeletionIds[] = $deletion->id;
            }

            if ($missingSourceIds !== []) {
                SyncManualDeletion::query()->whereIn('id', $missingSourceIds)->update([
                    'status' => 'restored',
                    'restored_at' => now(),
                    'sync_run_id' => $run->id,
                    'updated_at' => now(),
                ]);
            }

            if ($payloads !== []) {
                $result = $this->writer->upsertBatch($entity, $payloads);
                $results = (array) ($result['results'] ?? []);

                foreach ($payloads as $index => $payload) {
                    $batchResult = (array) ($results[$index] ?? ['status' => 'processed']);
                    $status = (string) ($batchResult['status'] ?? 'processed');
                    $externalKey = trim((string) ($payload['external_key'] ?? ''));
                    $deletionId = $payloadDeletionIds[$index] ?? null;

                    if ($status === 'failed') {
                        $reason = (string) ($batchResult['message'] ?? 'Failed to restore record to target.');
                        $this->recordProgressItem($entityProgress, $entity, 'failed', $externalKey, $reason);
                        $recordLogs[] = $this->makeRecordLogRow($run, $entity, 'failed', $externalKey, $reason, $payload);
                        $failedCount++;
                        continue;
                    }

                    if ($status === 'skipped') {
                        $reason = (string) ($batchResult['message'] ?? 'Target skipped record restore.');
                        $this->recordProgressItem($entityProgress, $entity, 'skipped_target', $externalKey, $reason);
                        $recordLogs[] = $this->makeRecordLogRow($run, $entity, 'skipped_target', $externalKey, $reason, $payload);
                        $skippedTargetCount++;
                    } else {
                        $reason = (string) ($batchResult['message'] ?? 'Restored deleted record back to target.');
                        $this->recordProgressItem($entityProgress, $entity, 'sent', $externalKey, $reason);
                        $recordLogs[] = $this->makeRecordLogRow($run, $entity, 'sent', $externalKey, $reason, $payload);
                        $upsertedCount++;
                        if ($externalKey !== '') {
                            $this->trackSyncedExternalKey($syncedExternalKeys, $entity, $externalKey);
                        }
                    }

                    if ($deletionId !== null) {
                        SyncManualDeletion::query()->whereKey($deletionId)->update([
                            'status' => 'restored',
                            'restored_at' => now(),
                            'sync_run_id' => $run->id,
                            'updated_at' => now(),
                        ]);
                    }
                }
            }

            $this->insertRecordLogs($recordLogs);
            $this->refreshPendingRestoreCounters($run, $entity);
            $this->persistProgress(
                run: $run,
                name: $entity,
                sourceCount: $sourceCount,
                upsertedCount: $upsertedCount,
                failedCount: $failedCount,
                skippedExistingCount: $skippedExistingCount,
                skippedTargetCount: $skippedTargetCount,
                processedEntities: $processedEntities,
                totalRecords: $totalRecords,
                syncedExternalKeys: $syncedExternalKeys,
                entityProgress: $entityProgress,
            );
        }

        $this->refreshPendingRestoreCounters($run, $entity);
    }

    private function refreshPendingRestoreCounters(SyncRun $run, string $entity): void
    {
        try {
            $remainingPending = (int) SyncManualDeletion::query()
                ->where('entity', $entity)
                ->where('status', 'pending')
                ->count();

            $meta = (array) ($run->meta ?? []);
            $byEntity = (array) ($meta['pending_restore_by_entity'] ?? []);
            $byEntity[$entity] = $remainingPending;
            $meta['pending_restore_by_entity'] = $byEntity;
            $meta['pending_restore_total'] = array_sum(array_map('intval', $byEntity));
            $run->update(['meta' => $meta]);
        } catch (\Throwable) {
            // Best-effort only.
        }
    }

    private function normalizeSyncedExternalKeys(array $raw): array
    {
        $normalized = [];
        foreach ($raw as $entity => $keys) {
            if (!is_array($keys)) {
                continue;
            }
            foreach ($keys as $index => $value) {
                $externalKey = is_int($index) ? trim((string) $value) : ($value ? trim((string) $index) : '');
                if ($externalKey === '') {
                    continue;
                }
                $normalized[$entity][$externalKey] = true;
                $normalized[$entity]['__tracked_count__'] = ((int) ($normalized[$entity]['__tracked_count__'] ?? 0)) + 1;
            }
        }

        return $normalized;
    }

    private function trackSyncedExternalKey(array &$syncedExternalKeys, string $entity, string $externalKey): void
    {
        $externalKey = trim($externalKey);
        if ($externalKey === '') {
            return;
        }

        $limit = max(0, (int) config('sync.track_synced_keys_limit', 5000));
        if ($limit === 0) {
            $syncedExternalKeys[$entity]['__limited__'] = true;

            return;
        }

        if (!isset($syncedExternalKeys[$entity]) || !is_array($syncedExternalKeys[$entity])) {
            $syncedExternalKeys[$entity] = ['__tracked_count__' => 0];
        }

        $trackedCount = (int) ($syncedExternalKeys[$entity]['__tracked_count__'] ?? 0);
        if ($trackedCount >= $limit && !isset($syncedExternalKeys[$entity][$externalKey])) {
            $syncedExternalKeys[$entity]['__limited__'] = true;

            return;
        }

        if (!isset($syncedExternalKeys[$entity][$externalKey])) {
            $syncedExternalKeys[$entity]['__tracked_count__'] = $trackedCount + 1;
        }

        $syncedExternalKeys[$entity][$externalKey] = true;
    }

    private function countTrackedSyncedExternalKeys(array $syncedExternalKeys): array
    {
        $counts = [];
        foreach ($syncedExternalKeys as $entity => $keys) {
            $counts[$entity] = (int) ($keys['__tracked_count__'] ?? count(array_filter(
                array_keys((array) $keys),
                fn ($key) => is_string($key) && !str_starts_with($key, '__'),
            )));
        }

        return $counts;
    }

    private function hasLimitedSyncedExternalKeys(array $syncedExternalKeys): array
    {
        $limited = [];
        foreach ($syncedExternalKeys as $entity => $keys) {
            if (isset($keys['__limited__'])) {
                $limited[$entity] = true;
            }
        }

        return $limited;
    }

    private function serializeSyncedExternalKeys(array $syncedExternalKeys): array
    {
        return collect($syncedExternalKeys)
            ->map(fn ($keys) => array_values(array_filter(
                array_keys((array) $keys),
                fn ($key) => is_string($key) && !str_starts_with($key, '__'),
            )))
            ->all();
    }
}
