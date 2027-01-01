<?php

namespace App\Http\Controllers\Sync;

use App\Http\Controllers\Controller;
use App\Services\Sync\Connectors\SourceConnector;
use App\Services\Sync\Mappers\ConfigRecordMapper;
use App\Services\Sync\MockTargetService;
use App\Services\Sync\RemoteStateChecker;
use App\Services\Sync\SourceStateChecker;
use App\Services\Sync\Writers\TargetApiWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Powers the read-only TablePlus/phpMyAdmin-style Database Browser (`/sync/database`).
 * Lets operators compare raw SQL rows from the Primary Source DB (with Synced/Pending
 * badges, status filter, search, and pagination) against flattened relational views
 * of records received by the Target Store.
 */
class SyncDatabaseBrowserController extends Controller
{
    public function __construct(
        private readonly SourceConnector $source,
        private readonly ConfigRecordMapper $mapper,
        private readonly SourceStateChecker $sourceState,
        private readonly RemoteStateChecker $remoteState,
        private readonly TargetApiWriter $writer,
        private readonly MockTargetService $mockTarget,
    ) {
    }

    public function page(): Response
    {
        return Inertia::render('DatabaseBrowser');
    }

    public function tables(): JsonResponse
    {
        $entitiesConfig = (array) config('sync.entities', []);
        $srcSnapshot = $this->sourceState->getOfflineState(fresh: true);
        $tgtSnapshot = $this->remoteState->getRemoteState(fresh: true);

        $tables = [];
        foreach ($entitiesConfig as $key => $cfg) {
            $entityKey = (string) $key;
            $srcCount = isset($srcSnapshot['entities'][$entityKey]['count']) && is_numeric($srcSnapshot['entities'][$entityKey]['count'])
                ? (int) $srcSnapshot['entities'][$entityKey]['count']
                : null;
            $tgtCount = isset($tgtSnapshot[$entityKey]) && is_numeric($tgtSnapshot[$entityKey])
                ? (int) $tgtSnapshot[$entityKey]
                : null;

            $tables[] = [
                'key' => $entityKey,
                'label' => (string) ($cfg['label'] ?? ucfirst(str_replace('_', ' ', $entityKey))),
                'source_table' => (string) ($cfg['source_table'] ?? $entityKey),
                'target_resource' => (string) ($cfg['target_resource'] ?? $entityKey),
                'source_count' => $srcCount,
                'target_count' => $tgtCount,
                'pending_count' => ($srcCount !== null && $tgtCount !== null) ? max(0, $srcCount - $tgtCount) : null,
                'depends_on' => array_values(array_filter((array) ($cfg['depends_on'] ?? []), 'is_string')),
                'order' => (int) ($cfg['order'] ?? 100),
            ];
        }

        usort($tables, fn (array $a, array $b): int => $a['order'] <=> $b['order']);

        return response()->json([
            'source_driver' => (string) config('sync.source_driver', 'gateway'),
            'target_mode' => $this->writer->usingMockTarget() ? 'mock' : 'remote',
            'tables' => $tables,
        ]);
    }

    public function rows(Request $request, string $entity): JsonResponse
    {
        $entities = (array) config('sync.entities', []);
        if (!isset($entities[$entity]) || !is_array($entities[$entity])) {
            return response()->json([
                'message' => "Entity '{$entity}' is not registered in config/sync.php.",
            ], 422);
        }

        $cfg = $entities[$entity];
        $db = strtolower((string) $request->query('db', 'source')) === 'target' ? 'target' : 'source';
        $statusFilter = strtolower((string) $request->query('status', 'all'));
        $search = trim(strtolower((string) $request->query('q', '')));
        $page = max(1, (int) $request->query('page', 1));
        $perPage = min(100, max(5, (int) $request->query('per_page', 25)));

        if ($db === 'target') {
            return $this->targetRowsResponse($entity, $cfg, $search, $page, $perPage);
        }

        return $this->sourceRowsResponse($entity, $cfg, $statusFilter, $search, $page, $perPage);
    }

    private function sourceRowsResponse(
        string $entity,
        array $cfg,
        string $statusFilter,
        string $search,
        int $page,
        int $perPage,
    ): JsonResponse {
        $sourceTable = (string) ($cfg['source_table'] ?? $entity);
        $sourceKey = (string) ($cfg['source_key'] ?? 'id');

        $rawRows = $this->fetchSourceRows($entity, $sourceTable, $sourceKey, 500);

        $targetLookup = [];
        $allTargetKeys = $this->writer->getAllExternalKeys($entity);
        foreach ((array) data_get($allTargetKeys, 'external_keys', []) as $extKey) {
            $clean = trim((string) $extKey);
            if ($clean !== '') {
                $targetLookup[$clean] = true;
            }
        }

        $processed = [];
        $syncedCount = 0;
        $pendingCount = 0;

        foreach ($rawRows as $rawRow) {
            $mapped = $this->mapper->map($entity, $rawRow);
            $extKey = trim((string) ($mapped['external_key'] ?? ''));
            $isSynced = $extKey !== '' && isset($targetLookup[$extKey]);

            if ($isSynced) {
                $syncedCount++;
            } else {
                $pendingCount++;
            }

            $clean = [];
            foreach ($rawRow as $col => $val) {
                if (is_string($col) && str_starts_with($col, '_sync_')) {
                    continue;
                }
                $clean[$col] = $val;
            }

            $clean['_sync_status'] = $isSynced ? 'synced' : 'pending';
            $clean['_expected_external_key'] = $extKey;
            $processed[] = $clean;
        }

        $columns = $processed !== []
            ? array_values(array_filter(array_keys($processed[0]), fn (string $c) => !str_starts_with($c, '_')))
            : array_keys((array) ($cfg['field_map'] ?? []));

        $filtered = array_values(array_filter($processed, function (array $row) use ($statusFilter, $search): bool {
            if ($statusFilter === 'synced' && ($row['_sync_status'] ?? '') !== 'synced') {
                return false;
            }
            if ($statusFilter === 'pending' && ($row['_sync_status'] ?? '') !== 'pending') {
                return false;
            }
            if ($search !== '') {
                foreach ($row as $val) {
                    if ($val !== null && str_contains(strtolower((string) (is_scalar($val) ? $val : json_encode($val))), $search)) {
                        return true;
                    }
                }

                return false;
            }

            return true;
        }));

        $total = count($filtered);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $lastPage);
        $sliced = array_slice($filtered, ($page - 1) * $perPage, $perPage);

        return response()->json([
            'db' => 'source',
            'entity' => $entity,
            'label' => (string) ($cfg['label'] ?? $entity),
            'table_name' => $sourceTable,
            'columns' => $columns,
            'rows' => $sliced,
            'counts' => [
                'total_all' => count($processed),
                'synced' => $syncedCount,
                'pending' => $pendingCount,
            ],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
            ],
        ]);
    }

    private function targetRowsResponse(
        string $entity,
        array $cfg,
        string $search,
        int $page,
        int $perPage,
    ): JsonResponse {
        $targetResource = (string) ($cfg['target_resource'] ?? $entity);
        $fieldMapKeys = array_keys((array) ($cfg['field_map'] ?? []));

        $rawRecords = [];
        if ($this->writer->usingMockTarget()) {
            $rawRecords = $this->mockTarget->listRecords($entity, 500);
        } else {
            $keysRes = $this->writer->getAllExternalKeys($entity);
            foreach ((array) data_get($keysRes, 'external_keys', []) as $key) {
                $rawRecords[] = [
                    'external_key' => (string) $key,
                    'payload' => null,
                    'received_at' => null,
                ];
            }
        }

        $flattened = [];
        $discoveredColumns = [];

        foreach ($rawRecords as $record) {
            $envelope = is_array($record['payload'] ?? null) ? $record['payload'] : [];
            $inner = is_array($envelope['payload'] ?? null) ? $envelope['payload'] : $envelope;

            $row = [
                'external_key' => (string) ($record['external_key'] ?? ''),
            ];

            foreach ($inner as $col => $val) {
                if (!is_string($col) || $col === '_parent_keys') {
                    continue;
                }
                $row[$col] = is_array($val) ? json_encode($val) : $val;
                $discoveredColumns[$col] = true;
            }

            $row['received_at'] = $record['received_at'] ?? null;
            $row['_raw_envelope'] = $envelope !== [] ? $envelope : $record;
            $flattened[] = $row;
        }

        $columns = ['external_key'];
        foreach ($fieldMapKeys as $col) {
            if (!in_array($col, $columns, true)) {
                $columns[] = $col;
            }
        }
        foreach (array_keys($discoveredColumns) as $col) {
            if (!in_array($col, $columns, true)) {
                $columns[] = $col;
            }
        }
        $columns[] = 'received_at';

        $filtered = array_values(array_filter($flattened, function (array $row) use ($search): bool {
            if ($search === '') {
                return true;
            }
            foreach ($row as $col => $val) {
                if (is_string($col) && str_starts_with($col, '_')) {
                    continue;
                }
                if ($val !== null && str_contains(strtolower((string) (is_scalar($val) ? $val : json_encode($val))), $search)) {
                    return true;
                }
            }

            return false;
        }));

        $total = count($filtered);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page = min($page, $lastPage);
        $sliced = array_slice($filtered, ($page - 1) * $perPage, $perPage);

        return response()->json([
            'db' => 'target',
            'entity' => $entity,
            'label' => (string) ($cfg['label'] ?? $entity),
            'table_name' => $targetResource,
            'columns' => $columns,
            'rows' => $sliced,
            'counts' => [
                'total_all' => count($flattened),
            ],
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
            ],
        ]);
    }

    private function fetchSourceRows(string $entity, string $table, string $keyColumn, int $limit): array
    {
        if ((string) config('sync.source_driver', 'gateway') === 'gateway') {
            $rows = $this->source->fetchGatewayExport($entity, null, $limit, preview: true);

            return is_array($rows) ? array_values($rows) : [];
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
}
