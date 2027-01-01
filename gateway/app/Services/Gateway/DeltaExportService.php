<?php

namespace App\Services\Gateway;

use App\Models\GatewaySyncEvent;
use App\Models\GatewaySyncOffset;
use App\Models\GatewaySyncRun;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Exports incremental deltas from a read-only source database.
 *
 * Uses keyset pagination (`key > since_key`) combined with optional
 * timestamp change detection (`updated_at > since_ts`). All queries go
 * through Laravel's Query Builder so the service works identically on
 * PostgreSQL, MySQL/MariaDB, SQLite, and SQL Server.
 *
 * CUSTOMIZE: Add/remove tables in `config/gateway.php` rather than editing
 * this class. This service intentionally contains zero domain-specific logic.
 */
class DeltaExportService
{
    private const DEFAULT_TIMESTAMP_CANDIDATES = [
        'updated_at',
        'updated_on',
        'modified_at',
        'modified_on',
        'last_updated_at',
        'last_update',
        'created_at',
    ];

    public function isSupportedEntity(string $entity): bool
    {
        $entities = (array) config('gateway.entities', []);

        return array_key_exists($entity, $entities);
    }

    /**
     * Return total rows, pending rows past the last exported offset, and the
     * latest modification timestamp for a single entity.
     */
    public function state(string $entity): array
    {
        $cfg = $this->entityConfig($entity);
        $offset = GatewaySyncOffset::query()->where('entity', $entity)->first();

        $totalRows = 0;
        $pendingRows = 0;
        $latestAt = null;

        if ($cfg !== null) {
            $connection = (string) config('gateway.source_connection', 'source_readonly');
            $table = (string) ($cfg['table'] ?? '');
            $configuredKey = (string) ($cfg['key'] ?? 'id');
            $keyType = (string) ($cfg['key_type'] ?? 'int');
            $fields = array_values(array_unique(array_filter((array) ($cfg['fields'] ?? ['*']))));

            if ($table !== '' && Schema::connection($connection)->hasTable($table)) {
                $key = $this->resolveKeyColumn($connection, $table, $configuredKey, $fields);
                $baseQuery = DB::connection($connection)->table($table);
                $this->applyWhereFilters($baseQuery, (array) ($cfg['where'] ?? []));

                $totalRows = (int) (clone $baseQuery)->count();

                $lastKey = (string) ($offset?->last_key ?? '');
                if ($lastKey !== '') {
                    $pendingRows = (int) (clone $baseQuery)
                        ->where($key, '>', $this->castKeyValue($lastKey, $keyType))
                        ->count();
                } else {
                    $pendingRows = $totalRows;
                }

                $timestampColumn = $this->resolveTimestampColumn($connection, $table, $cfg['updated_at_column'] ?? null);
                if ($timestampColumn !== null) {
                    $latestAt = (clone $baseQuery)->max($timestampColumn);
                }
            }
        }

        return [
            'entity' => $entity,
            'last_key' => $offset?->last_key,
            'last_run_id' => $offset?->last_run_id,
            'last_exported_at' => $offset?->updated_at?->toIso8601String(),
            'total_rows' => $totalRows,
            'pending_rows' => $pendingRows,
            'latest_at' => $latestAt,
        ];
    }

    public function states(): array
    {
        $entities = (array) config('gateway.entities', []);
        $states = [];
        foreach (array_keys($entities) as $entity) {
            $states[$entity] = $this->state((string) $entity);
        }

        return $states;
    }

    public function summary(?string $entity, int $limit = 20): array
    {
        $safeLimit = min(max(1, $limit), 100);

        $runsQuery = GatewaySyncRun::query();
        $eventsQuery = GatewaySyncEvent::query();
        $offsetsQuery = GatewaySyncOffset::query();

        if ($entity !== null && $entity !== '') {
            $runsQuery->where('entity', $entity);
            $eventsQuery->where('entity', $entity);
            $offsetsQuery->where('entity', $entity);
        }

        $latestRuns = $runsQuery
            ->latest('id')
            ->limit($safeLimit)
            ->get([
                'id',
                'run_id',
                'entity',
                'request_ip',
                'last_key_before',
                'last_key_after',
                'record_count',
                'checksum',
                'status',
                'error_message',
                'created_at',
                'finished_at',
            ]);

        $statusBreakdown = (clone $runsQuery)
            ->select('status', DB::raw('count(*) as total'))
            ->groupBy('status')
            ->get()
            ->mapWithKeys(fn ($row) => [(string) $row->status => (int) $row->total])
            ->all();

        return [
            'entity_filter' => $entity,
            'status_breakdown' => $statusBreakdown,
            'totals' => [
                'runs' => (int) (clone $runsQuery)->count(),
                'events' => (int) (clone $eventsQuery)->count(),
                'offsets' => (int) (clone $offsetsQuery)->count(),
            ],
            'offsets' => $offsetsQuery
                ->orderBy('entity')
                ->get(['entity', 'last_key', 'last_run_id', 'updated_at']),
            'latest_runs' => $latestRuns,
        ];
    }

    public function runEvents(string $runId, ?string $eventType = null, int $limit = 100): array
    {
        $safeLimit = min(max(1, $limit), 200);

        $run = GatewaySyncRun::query()
            ->where('run_id', $runId)
            ->latest('id')
            ->first([
                'id',
                'run_id',
                'entity',
                'request_ip',
                'last_key_before',
                'last_key_after',
                'record_count',
                'checksum',
                'status',
                'error_message',
                'created_at',
                'finished_at',
            ]);

        $eventsQuery = GatewaySyncEvent::query()
            ->where('run_id', $runId)
            ->latest('id');

        if ($eventType !== null && $eventType !== '') {
            $eventsQuery->where('event_type', $eventType);
        }

        return [
            'run_id' => $runId,
            'run' => $run,
            'event_type_filter' => $eventType,
            'total_events' => (int) (clone $eventsQuery)->count(),
            'events' => $eventsQuery
                ->limit($safeLimit)
                ->get([
                    'id',
                    'run_id',
                    'entity',
                    'event_type',
                    'payload',
                    'created_at',
                ]),
        ];
    }

    /**
     * Export a bounded batch of new or updated rows for an entity.
     *
     * WHY `$preview = true`: Data Explorer and Database Browser read rows
     * through this endpoint to show live source data without mutating
     * `gateway_sync_offsets` or polluting `gateway_sync_runs`.
     *
     * @param  string|null  $sinceKey  Last exported primary/watermark key.
     * @param  string|null  $sinceTs   ISO/SQL timestamp to also catch in-place updates.
     * @param  bool         $preview   Read-only preview mode (newest first, no offset update).
     */
    public function exportDelta(
        string $entity,
        ?string $sinceKey,
        int $limit,
        string $runId,
        ?string $requestIp = null,
        ?string $sinceTs = null,
        bool $preview = false,
    ): array {
        $cfg = $this->entityConfig($entity);
        if ($cfg === null) {
            return [
                'run_id' => $runId,
                'entity' => $entity,
                'records' => [],
                'record_count' => 0,
            ];
        }

        $maxLimit = max(1, (int) config('gateway.max_limit', 500));
        $safeLimit = min(max(1, $limit), $maxLimit);

        $connection = (string) config('gateway.source_connection', 'source_readonly');
        $table = (string) ($cfg['table'] ?? '');
        $configuredKey = (string) ($cfg['key'] ?? 'id');
        $keyType = (string) ($cfg['key_type'] ?? 'int');
        $fields = array_values(array_unique(array_filter((array) ($cfg['fields'] ?? ['*']))));

        $run = null;
        if (!$preview) {
            $run = GatewaySyncRun::query()->create([
                'run_id' => $runId,
                'entity' => $entity,
                'request_ip' => $requestIp,
                'last_key_before' => $sinceKey,
                'status' => 'started',
                'limit_count' => $safeLimit,
            ]);
        }

        try {
            if ($table === '' || !Schema::connection($connection)->hasTable($table)) {
                $run?->update([
                    'status' => 'failed',
                    'error_message' => 'Source table not found.',
                    'finished_at' => now(),
                ]);

                if (!$preview) {
                    $this->logEvent($runId, $entity, 'failed', ['table' => $table]);
                }

                return [
                    'run_id' => $runId,
                    'entity' => $entity,
                    'records' => [],
                    'record_count' => 0,
                    'error' => 'Source table not found.',
                ];
            }

            $key = $this->resolveKeyColumn($connection, $table, $configuredKey, $fields);
            $selectAll = $fields === [] || $fields === ['*'] || in_array('*', $fields, true);
            $selectColumns = $selectAll
                ? ['*']
                : $this->filterExistingColumns($connection, $table, array_merge([$key], $fields));

            if (!Schema::connection($connection)->hasColumn($table, $key)) {
                $key = $selectColumns[0] !== '*' ? $selectColumns[0] : 'id';
            }

            $query = DB::connection($connection)
                ->table($table)
                ->select($selectColumns)
                ->orderBy($key, $preview ? 'desc' : 'asc')
                ->limit($safeLimit);

            $this->applyWhereFilters($query, (array) ($cfg['where'] ?? []));

            if ($sinceKey !== null && $sinceKey !== '') {
                $typedSinceKey = $this->castKeyValue($sinceKey, $keyType);
                $updateCol = $this->resolveTimestampColumn($connection, $table, $cfg['updated_at_column'] ?? null);

                if ($updateCol !== null && $sinceTs !== null && $sinceTs !== '') {
                    $query->where(function (Builder $q) use ($key, $typedSinceKey, $updateCol, $sinceTs): void {
                        $q->where($key, '>', $typedSinceKey)
                            ->orWhere(function (Builder $q2) use ($updateCol, $sinceTs): void {
                                $q2->whereNotNull($updateCol)
                                    ->where($updateCol, '>', $sinceTs);
                            });
                    });
                } else {
                    $query->where($key, '>', $typedSinceKey);
                }
            }

            $rows = $query->get()->map(fn ($row) => (array) $row)->all();

            $records = array_map(function (array $row) use ($key, $table): array {
                $row['_sync_key'] = (string) ($row[$key] ?? '');
                $row['_sync_source_table'] = $table;
                $row['_sync_source_key'] = $key;

                return $row;
            }, $rows);

            $lastRow = Arr::last($records);
            $lastKeyAfter = (string) ($lastRow['_sync_key'] ?? $sinceKey ?? '');
            $checksum = hash('sha256', (string) json_encode($records, JSON_UNESCAPED_SLASHES));

            if (!$preview) {
                $run?->update([
                    'last_key_after' => $lastKeyAfter,
                    'record_count' => count($records),
                    'checksum' => $checksum,
                    'status' => 'succeeded',
                    'finished_at' => now(),
                ]);

                if (count($records) > 0) {
                    GatewaySyncOffset::query()->updateOrCreate(
                        ['entity' => $entity],
                        [
                            'last_key' => $lastKeyAfter,
                            'last_run_id' => $runId,
                        ],
                    );
                }

                $this->logEvent($runId, $entity, 'exported', [
                    'record_count' => count($records),
                    'last_key_after' => $lastKeyAfter,
                ]);
            }

            return [
                'run_id' => $runId,
                'entity' => $entity,
                'preview' => $preview,
                'last_key_before' => $sinceKey,
                'last_key_after' => $lastKeyAfter,
                'record_count' => count($records),
                'checksum' => $checksum,
                'generated_at' => now()->toIso8601String(),
                'synced_at' => now()->toIso8601String(),
                'records' => $records,
            ];
        } catch (Throwable $exception) {
            if (!$preview) {
                $run?->update([
                    'status' => 'failed',
                    'error_message' => $exception->getMessage(),
                    'finished_at' => now(),
                ]);

                $this->logEvent($runId, $entity, 'failed', [
                    'message' => $exception->getMessage(),
                ]);
            }

            throw $exception;
        }
    }

    private function entityConfig(string $entity): ?array
    {
        $entities = (array) config('gateway.entities', []);

        return isset($entities[$entity]) && is_array($entities[$entity]) ? $entities[$entity] : null;
    }

    /**
     * WHY: Query parameters arrive as strings. Comparing `integer > '9'` in
     * SQLite can sort lexicographically ('10' < '9'), and PostgreSQL rejects
     * mismatched types. Casting based on `key_type` keeps comparisons exact.
     */
    private function castKeyValue(mixed $value, string $keyType): int|string
    {
        if ($keyType === 'int' && is_numeric($value)) {
            return (int) $value;
        }

        return (string) $value;
    }

    /**
     * Apply optional declarative filters from `config/gateway.php`
     * (e.g. `[['is_active', '=', true]]` or `[['status', '!=', 'archived']]`).
     */
    private function applyWhereFilters(Builder $query, array $filters): void
    {
        foreach ($filters as $filter) {
            if (!is_array($filter) || count($filter) < 2) {
                continue;
            }

            $column = (string) $filter[0];
            if ($column === '') {
                continue;
            }

            if (count($filter) === 2) {
                $query->where($column, '=', $filter[1]);
                continue;
            }

            $query->where($column, (string) $filter[1], $filter[2]);
        }
    }

    private function filterExistingColumns(string $connection, string $table, array $columns): array
    {
        return array_values(array_filter(array_unique($columns), function (string $column) use ($connection, $table): bool {
            return Schema::connection($connection)->hasColumn($table, $column);
        }));
    }

    private function resolveKeyColumn(string $connection, string $table, string $configuredKey, array $fields): string
    {
        if ($configuredKey !== '' && Schema::connection($connection)->hasColumn($table, $configuredKey)) {
            return $configuredKey;
        }

        foreach ($fields as $candidate) {
            if ($candidate !== '' && $candidate !== '*' && Schema::connection($connection)->hasColumn($table, $candidate)) {
                return $candidate;
            }
        }

        return 'id';
    }

    private function resolveTimestampColumn(string $connection, string $table, mixed $configuredColumn): ?string
    {
        $candidates = self::DEFAULT_TIMESTAMP_CANDIDATES;
        if (is_string($configuredColumn) && trim($configuredColumn) !== '') {
            array_unshift($candidates, trim($configuredColumn));
        }

        foreach (array_unique($candidates) as $column) {
            if (Schema::connection($connection)->hasColumn($table, $column)) {
                return $column;
            }
        }

        return null;
    }

    private function logEvent(string $runId, string $entity, string $type, array $payload = []): void
    {
        GatewaySyncEvent::query()->create([
            'run_id' => $runId,
            'entity' => $entity,
            'event_type' => $type,
            'payload' => $payload,
        ]);
    }
}
