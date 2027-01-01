<?php

namespace App\Http\Controllers\Sync;

use App\Http\Controllers\Controller;
use App\Services\Sync\Connectors\SourceConnector;
use App\Services\Sync\Mappers\ConfigRecordMapper;
use App\Services\Sync\MockTargetService;
use App\Services\Sync\Writers\TargetApiWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SyncDataExplorerController extends Controller
{
    public function __construct(
        private readonly SourceConnector $source,
        private readonly ConfigRecordMapper $mapper,
        private readonly TargetApiWriter $writer,
        private readonly MockTargetService $mockTarget,
    ) {
    }

    public function show(Request $request, string $entity): JsonResponse
    {
        $entities = (array) config('sync.entities', []);
        if (!isset($entities[$entity]) || !is_array($entities[$entity])) {
            return response()->json([
                'message' => "Entity '{$entity}' is not registered in config/sync.php.",
            ], 422);
        }

        $cfg = $entities[$entity];
        $limit = min(max((int) $request->query('limit', 25), 1), 100);
        $sourceTable = (string) ($cfg['source_table'] ?? $entity);
        $sourceKey = (string) ($cfg['source_key'] ?? 'id');

        $rawSourceRows = $this->fetchSourceSample($entity, $sourceTable, $sourceKey, $limit);
        $targetRows = $this->fetchTargetSample($entity, $limit);

        $targetLookup = [];
        foreach ($targetRows as $targetRow) {
            $extKey = trim((string) ($targetRow['external_key'] ?? ''));
            if ($extKey !== '') {
                $targetLookup[$extKey] = true;
            }
        }

        // Also check full target key list for accurate Synced/Pending badges
        $allTargetKeys = $this->writer->getAllExternalKeys($entity);
        foreach ((array) data_get($allTargetKeys, 'external_keys', []) as $extKey) {
            $clean = trim((string) $extKey);
            if ($clean !== '') {
                $targetLookup[$clean] = true;
            }
        }

        $sourceRows = [];
        $sourceLookup = [];
        $syncedInSample = 0;
        $pendingInSample = 0;

        foreach ($rawSourceRows as $row) {
            $mapped = $this->mapper->map($entity, $row);
            $extKey = trim((string) ($mapped['external_key'] ?? ''));
            $isSynced = $extKey !== '' && isset($targetLookup[$extKey]);

            if ($extKey !== '') {
                $sourceLookup[$extKey] = true;
            }

            if ($isSynced) {
                $syncedInSample++;
            } else {
                $pendingInSample++;
            }

            $cleanRaw = array_filter(
                $row,
                fn ($key) => is_string($key) && !str_starts_with($key, '_sync_'),
                ARRAY_FILTER_USE_KEY,
            );

            $sourceRows[] = [
                'primary_key' => $row[$sourceKey] ?? ($row['_sync_key'] ?? null),
                'expected_external_key' => $extKey,
                'sync_status' => $isSynced ? 'synced' : 'pending',
                'raw' => $cleanRaw,
            ];
        }

        $annotatedTargetRows = array_map(function (array $row) use ($sourceLookup): array {
            $extKey = trim((string) ($row['external_key'] ?? ''));
            $row['in_source_sample'] = $extKey !== '' && isset($sourceLookup[$extKey]);

            return $row;
        }, $targetRows);

        return response()->json([
            'entity' => $entity,
            'label' => (string) ($cfg['label'] ?? ucfirst(str_replace('_', ' ', $entity))),
            'source_table' => $sourceTable,
            'source_key' => $sourceKey,
            'target_resource' => (string) ($cfg['target_resource'] ?? $entity),
            'depends_on' => array_values(array_filter((array) ($cfg['depends_on'] ?? []), 'is_string')),
            'summary' => [
                'source_shown' => count($sourceRows),
                'target_shown' => count($annotatedTargetRows),
                'synced_in_sample' => $syncedInSample,
                'pending_in_sample' => $pendingInSample,
            ],
            'source_rows' => $sourceRows,
            'target_rows' => $annotatedTargetRows,
        ]);
    }

    private function fetchSourceSample(string $entity, string $table, string $keyColumn, int $limit): array
    {
        if ((string) config('sync.source_driver', 'gateway') === 'gateway') {
            $rows = $this->source->fetchGatewayExport($entity, null, $limit, preview: true);
            if (!is_array($rows)) {
                return [];
            }

            return array_values($rows);
        }

        $connectionName = (string) config('sync.source_connection', 'source_readonly');
        if (!Schema::connection($connectionName)->hasTable($table)) {
            return [];
        }

        return DB::connection($connectionName)
            ->table($table)
            ->orderByDesc($keyColumn)
            ->limit($limit)
            ->get()
            ->map(function ($row) use ($table, $keyColumn): array {
                $arr = (array) $row;
                $arr['_sync_key'] = (string) ($arr[$keyColumn] ?? '');
                $arr['_sync_source_table'] = $table;
                $arr['_sync_source_key'] = $keyColumn;

                return $arr;
            })
            ->all();
    }

    private function fetchTargetSample(string $entity, int $limit): array
    {
        if ($this->writer->usingMockTarget()) {
            return $this->mockTarget->listRecords($entity, $limit);
        }

        $keysResponse = $this->writer->getAllExternalKeys($entity);
        $keys = array_slice((array) data_get($keysResponse, 'external_keys', []), -$limit);

        $rows = [];
        foreach (array_reverse($keys) as $key) {
            $rows[] = [
                'external_key' => (string) $key,
                'payload' => null,
                'received_at' => null,
                'updated_at' => null,
            ];
        }

        return $rows;
    }
}
