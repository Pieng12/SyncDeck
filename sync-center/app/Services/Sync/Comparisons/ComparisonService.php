<?php

namespace App\Services\Sync\Comparisons;

use App\Models\Sync\SyncRun;
use App\Services\Sync\Connectors\SourceConnector;
use App\Services\Sync\Mappers\ConfigRecordMapper;
use App\Services\Sync\Writers\TargetApiWriter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Compares Source DB external keys against Target Store external keys to detect:
 *   - `missing_in_target` : exists in Source but missing in Target (recreated on reconcile).
 *   - `missing_in_source` : exists in Target but deleted in Source (removed on reconcile).
 *
 * Runs incrementally via comparison watermarks and automatically triggers a
 * full scan with SHA-256 checksums every `SYNC_COMPARISON_FULL_SCAN_HOURS` hours.
 */
class ComparisonService
{
    public function __construct(
        private readonly SourceConnector $source,
        private readonly ConfigRecordMapper $mapper,
        private readonly TargetApiWriter $writer,
        private readonly ComparisonOffsetRepository $offsets,
        private readonly DeltaComparisonPlanner $planner,
    ) {
    }

    public function compare(string $entity, ?SyncRun $run = null, bool $forceFullScan = false): array
    {
        $offset = $this->offsets->get($entity);
        $fullScanDue = $this->isFullScanDue($offset->last_full_scan_at);
        $effectiveForce = $forceFullScan || $fullScanDue;

        [$sourceKeys, $sourceWatermark, $sourceTimestampColumn] = $this->getSourceExternalKeys($entity, $effectiveForce);
        [$targetKeys, $targetWatermark, $targetTimestampColumn] = $this->getTargetExternalKeys($entity, $effectiveForce);

        $updateChecksums = $effectiveForce;
        $sourceChecksum = $updateChecksums ? $this->buildChecksum($sourceKeys) : null;
        $targetChecksum = $updateChecksums ? $this->buildChecksum($targetKeys) : null;

        if ($sourceWatermark || $targetWatermark || $updateChecksums) {
            $this->offsets->updateWatermarks(
                $entity,
                $sourceWatermark,
                $targetWatermark,
                $run?->id,
                $sourceChecksum,
                $targetChecksum,
                $updateChecksums,
            );
        }

        if ($effectiveForce || $sourceTimestampColumn === null || $targetTimestampColumn === null) {
            $this->offsets->markFullScan($entity, $run?->id);
        }

        $discrepancies = [
            'missing_in_target' => [],
            'missing_in_source' => [],
            'timestamp_conflict' => [],
        ];

        $missingInTarget = array_diff($sourceKeys, $targetKeys);
        foreach ($missingInTarget as $externalKey) {
            $discrepancies['missing_in_target'][] = [
                'external_key' => $externalKey,
                'type' => 'missing_in_target',
                'action' => 'recreate',
            ];
        }

        $missingInSource = array_diff($targetKeys, $sourceKeys);
        foreach ($missingInSource as $externalKey) {
            $discrepancies['missing_in_source'][] = [
                'external_key' => $externalKey,
                'type' => 'missing_in_source',
                'action' => 'delete',
            ];
        }

        return $discrepancies;
    }

    private function getSourceExternalKeys(string $entity, bool $forceFullScan = false): array
    {
        if ((string) config('sync.source_driver', 'gateway') === 'gateway') {
            return $this->getGatewayExternalKeys($entity);
        }

        $entityConfig = (array) data_get(config('sync.entities', []), $entity, []);
        $table = (string) ($entityConfig['source_table'] ?? '');
        $keyColumn = (string) ($entityConfig['source_key'] ?? 'id');

        if ($table === '' || $keyColumn === '') {
            return [[], null, null];
        }

        $connectionName = (string) config('sync.source_connection', 'source_readonly');
        $timestampColumn = $this->planner->resolveTimestampColumn($connectionName, $table);
        $offset = $this->offsets->get($entity);
        $watermark = $forceFullScan || $this->planner->shouldForceFullScan($timestampColumn)
            ? null
            : $offset->source_watermark;

        try {
            $query = DB::connection($connectionName)
                ->table($table)
                ->select([$keyColumn]);

            if ($timestampColumn && $watermark) {
                $query->where($timestampColumn, '>', $watermark);
            }

            $keys = $query->get()->map(function ($row) use ($entity, $keyColumn): string {
                $raw = (array) $row;
                $raw['_sync_key'] = (string) ($raw[$keyColumn] ?? '');
                $mapped = $this->mapper->map($entity, $raw);

                return (string) ($mapped['external_key'] ?? $raw['_sync_key']);
            })->filter(fn (string $v) => $v !== '')->values()->toArray();

            $latest = $timestampColumn
                ? DB::connection($connectionName)->table($table)->max($timestampColumn)
                : null;

            return [$keys, $latest ? Carbon::parse($latest) : null, $timestampColumn];
        } catch (\Throwable $e) {
            Log::error('Failed to fetch source external keys', [
                'entity' => $entity,
                'error' => $e->getMessage(),
            ]);

            return [[], null, null];
        }
    }

    private function getGatewayExternalKeys(string $entity): array
    {
        $entityConfig = (array) data_get(config('sync.entities', []), $entity, []);
        $configuredKey = (string) ($entityConfig['source_key'] ?? 'id');
        $limit = max(1, (int) config('sync.batch_size', 500));

        $keys = [];
        $sinceKey = null;

        while (true) {
            $records = $this->source->fetchGatewayExport($entity, $sinceKey, $limit);

            if ($records === null) {
                throw new \RuntimeException('Unable to fetch gateway export for '.$entity.'.');
            }

            if ($records === []) {
                break;
            }

            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }

                if (!isset($record['_sync_key']) && $configuredKey !== '' && array_key_exists($configuredKey, $record)) {
                    $record['_sync_key'] = (string) ($record[$configuredKey] ?? '');
                }

                $mapped = $this->mapper->map($entity, $record);
                $externalKey = trim((string) ($mapped['external_key'] ?? ''));
                if ($externalKey !== '') {
                    $keys[$externalKey] = true;
                }
            }

            $last = end($records);
            if (!is_array($last)) {
                break;
            }

            $lastKey = (string) ($last['_sync_key'] ?? ($configuredKey !== '' ? ($last[$configuredKey] ?? '') : ''));
            if ($lastKey === '' || count($records) < $limit) {
                break;
            }

            $sinceKey = $lastKey;
        }

        return [array_values(array_keys($keys)), null, null];
    }

    private function getTargetExternalKeys(string $entity, bool $forceFullScan = false): array
    {
        try {
            $offset = $this->offsets->get($entity);
            $since = $forceFullScan ? null : $offset->target_watermark?->toIso8601String();
            $response = $this->writer->getAllExternalKeys($entity, $since);

            if (!$response) {
                return [[], null, null];
            }

            $keys = (array) data_get($response, 'external_keys', []);
            $watermark = data_get($response, 'watermark');
            $timestampColumn = data_get($response, 'timestamp_column');

            return [$keys, $watermark ? Carbon::parse($watermark) : null, is_string($timestampColumn) ? $timestampColumn : null];
        } catch (\Throwable $e) {
            Log::error('Failed to fetch target external keys', [
                'entity' => $entity,
                'error' => $e->getMessage(),
            ]);

            return [[], null, null];
        }
    }

    private function isFullScanDue($lastFullScanAt): bool
    {
        $hours = (int) config('sync.comparison_full_scan_hours', 24);
        if ($hours <= 0 || !$lastFullScanAt) {
            return true;
        }

        return Carbon::parse($lastFullScanAt)->addHours($hours)->isPast();
    }

    private function buildChecksum(array $keys): ?string
    {
        if ($keys === []) {
            return null;
        }

        $normalized = array_values(array_unique(array_filter(
            array_map(fn ($value) => trim((string) $value), $keys),
            fn ($value) => $value !== '',
        )));
        sort($normalized);

        return hash('sha256', implode('|', $normalized));
    }
}
