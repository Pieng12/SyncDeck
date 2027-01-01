<?php

namespace App\Services\Sync\Connectors;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Unified read-only source connector supporting two drivers via `SYNC_SOURCE_DRIVER`:
 *   - 'gateway': fetches deltas over HTTP from SyncDeck Gateway (`/api/gateway/*`)
 *     with Bearer token and optional HMAC-SHA256 replay-protection headers.
 *   - 'db':      queries the read-only `source_readonly` Laravel DB connection
 *     directly (supports PostgreSQL, MySQL/MariaDB, SQLite, SQL Server).
 *
 * CUSTOMIZE: Table names, primary keys, and key types are read from
 * `config/sync.php` (`entities.*`). Do not hardcode tables in this class.
 */
class SourceConnector
{
    /**
     * Count how many source rows are newer than the given watermark.
     * Used for planned-record totals and near real-time polling (`sync:poll`).
     */
    public function countDelta(string $entity, array $watermark): int
    {
        if ($this->usingGatewaySource()) {
            return $this->countDeltaFromGateway($entity);
        }

        $entityConfig = $this->entityConfig($entity);
        if ($entityConfig === null) {
            return 0;
        }

        $table = (string) ($entityConfig['source_table'] ?? '');
        $keyColumn = (string) ($entityConfig['source_key'] ?? 'id');
        $keyType = (string) ($entityConfig['key_type'] ?? 'int');

        if ($table === '' || $keyColumn === '') {
            return 0;
        }

        $connectionName = (string) config('sync.source_connection', 'source_readonly');

        if (!Schema::connection($connectionName)->hasTable($table)) {
            return 0;
        }

        if (!Schema::connection($connectionName)->hasColumn($table, $keyColumn)) {
            return 0;
        }

        $lastKey = $watermark['last_key'] ?? $watermark['last_id'] ?? null;
        $query = DB::connection($connectionName)->table($table);

        if ($lastKey !== null && $lastKey !== '') {
            $query->where($keyColumn, '>', $this->castKeyValue($lastKey, $keyType));
        }

        return (int) $query->count();
    }

    /**
     * Fetch the next ordered batch of rows after `$watermark['last_key']`
     * (and updated rows when running in gateway mode with `synced_at`).
     */
    public function fetchDelta(string $entity, array $watermark, int $limit): array
    {
        if ($this->usingGatewaySource()) {
            return $this->fetchDeltaFromGateway($entity, $watermark, $limit);
        }

        $entityConfig = $this->entityConfig($entity);
        if ($entityConfig === null) {
            return [];
        }

        $table = (string) ($entityConfig['source_table'] ?? '');
        $keyColumn = (string) ($entityConfig['source_key'] ?? 'id');
        $keyType = (string) ($entityConfig['key_type'] ?? 'int');

        if ($table === '' || $keyColumn === '') {
            return [];
        }

        $connectionName = (string) config('sync.source_connection', 'source_readonly');

        if (!Schema::connection($connectionName)->hasTable($table)) {
            return [];
        }

        if (!Schema::connection($connectionName)->hasColumn($table, $keyColumn)) {
            return [];
        }

        $lastKey = $watermark['last_key'] ?? $watermark['last_id'] ?? null;

        $query = DB::connection($connectionName)
            ->table($table)
            ->orderBy($keyColumn)
            ->limit($limit);

        if ($lastKey !== null && $lastKey !== '') {
            $query->where($keyColumn, '>', $this->castKeyValue($lastKey, $keyType));
        }

        return $query->get()->map(function ($row) use ($table, $keyColumn): array {
            $record = (array) $row;
            $record['_sync_key'] = (string) ($record[$keyColumn] ?? '');
            $record['_sync_source_table'] = $table;
            $record['_sync_source_key'] = $keyColumn;

            return $record;
        })->all();
    }

    public function nextWatermark(array $records, array $current): array
    {
        if ($records === []) {
            return $current;
        }

        $last = Arr::last($records);
        $lastKey = (string) ($last['_sync_key'] ?? $last['id'] ?? $current['last_key'] ?? '');

        return [
            'last_key' => $lastKey,
            'synced_at' => now()->toIso8601String(),
        ];
    }

    public function fetchGatewayExport(string $entity, ?string $sinceKey, int $limit, bool $preview = false): ?array
    {
        $baseUrl = rtrim((string) config('sync.gateway.base_url'), '/');
        $token = (string) config('sync.gateway.token');

        if ($baseUrl === '' || $token === '') {
            return [];
        }

        $query = ['limit' => $limit];
        if ($sinceKey !== null && $sinceKey !== '') {
            $query['since_key'] = $sinceKey;
        }
        if ($preview) {
            $query['preview'] = 1;
        }

        $url = $baseUrl.'/api/gateway/export/'.$entity;
        $response = $this->gatewayRequest($url, $query);

        if ($response === null || !$response->successful()) {
            $this->logGatewayFailure('fetch-export', $entity, $response, [
                'url' => $url,
                'query' => $query,
            ]);

            return null;
        }

        $records = data_get($response->json(), 'records', []);

        return is_array($records) ? $records : [];
    }

    public function fetchGatewayRecordByExternalKey(string $entity, string $externalKey, int $limit = 500): ?array
    {
        $externalKey = trim($externalKey);
        if ($externalKey === '') {
            return null;
        }

        $entityConfig = $this->entityConfig($entity);
        $prefix = (string) data_get($entityConfig, 'external_key.prefix', '');
        $rawNeedle = ($prefix !== '' && str_starts_with($externalKey, $prefix.':'))
            ? substr($externalKey, strlen($prefix) + 1)
            : $externalKey;

        $sinceKey = null;
        $safeLimit = max(1, $limit);
        $attempts = 0;

        while ($attempts < 1000) {
            $attempts++;

            $records = $this->fetchGatewayExport($entity, $sinceKey, $safeLimit);
            if ($records === null || $records === []) {
                return null;
            }

            foreach ($records as $record) {
                if (!is_array($record)) {
                    continue;
                }

                $recordKey = trim((string) ($record['_sync_key'] ?? ($record['id'] ?? '')));
                if ($recordKey === $rawNeedle || $recordKey === $externalKey) {
                    $record['_sync_key'] = $recordKey;

                    return $record;
                }
            }

            $last = end($records);
            if (!is_array($last)) {
                return null;
            }

            $lastKey = trim((string) ($last['_sync_key'] ?? ($last['id'] ?? '')));
            if ($lastKey === '' || $lastKey === $sinceKey || count($records) < $safeLimit) {
                return null;
            }

            $sinceKey = $lastKey;
        }

        return null;
    }

    /**
     * WHY: Watermarks are stored as strings in `sync_offsets`. Casting numeric
     * keys to `int` prevents SQLite lexicographical bugs ('10' < '9') and
     * PostgreSQL strict-type comparison errors.
     */
    public function castKeyValue(mixed $value, string $keyType): int|string
    {
        if ($keyType === 'int' && is_numeric($value)) {
            return (int) $value;
        }

        return (string) $value;
    }

    private function entityConfig(string $entity): ?array
    {
        $entities = (array) config('sync.entities', []);

        return isset($entities[$entity]) && is_array($entities[$entity]) ? $entities[$entity] : null;
    }

    private function usingGatewaySource(): bool
    {
        return (string) config('sync.source_driver', 'gateway') === 'gateway';
    }

    private function countDeltaFromGateway(string $entity): int
    {
        $baseUrl = rtrim((string) config('sync.gateway.base_url'), '/');
        $token = (string) config('sync.gateway.token');

        if ($baseUrl === '' || $token === '') {
            return 0;
        }

        $url = $baseUrl.'/api/gateway/state/'.$entity;
        $response = $this->gatewayRequest($url);

        if ($response === null || !$response->successful()) {
            $this->logGatewayFailure('count', $entity, $response, ['url' => $url]);

            return 0;
        }

        return (int) data_get($response->json(), 'pending_rows', 0);
    }

    private function fetchDeltaFromGateway(string $entity, array $watermark, int $limit): array
    {
        $baseUrl = rtrim((string) config('sync.gateway.base_url'), '/');
        $token = (string) config('sync.gateway.token');

        if ($baseUrl === '' || $token === '') {
            return [];
        }

        $query = ['limit' => $limit];

        $lastKey = (string) ($watermark['last_key'] ?? $watermark['last_id'] ?? '');
        if ($lastKey !== '') {
            $query['since_key'] = $lastKey;
        }

        $lastSyncedAt = (string) ($watermark['synced_at'] ?? '');
        if ($lastSyncedAt !== '') {
            $query['since_ts'] = $lastSyncedAt;
        }

        $url = $baseUrl.'/api/gateway/export/'.$entity;
        $response = $this->gatewayRequest($url, $query);

        if ($response === null || !$response->successful()) {
            $this->logGatewayFailure('fetch', $entity, $response, [
                'url' => $url,
                'query' => $query,
            ]);

            return [];
        }

        $records = data_get($response->json(), 'records', []);

        return is_array($records) ? $records : [];
    }

    private function gatewaySecurityHeaders(): array
    {
        $timestamp = (string) now()->timestamp;
        $nonce = Str::uuid()->toString();

        $headers = [
            'X-Sync-Timestamp' => $timestamp,
            'X-Sync-Nonce' => $nonce,
        ];

        $signingKey = trim((string) config('sync.gateway.signing_key', ''));
        if ($signingKey !== '') {
            $payload = $timestamp.'|'.$nonce;
            $headers['X-Sync-Signature'] = hash_hmac('sha256', $payload, $signingKey);
        }

        return $headers;
    }

    private function gatewayRequest(string $url, array $query = []): ?Response
    {
        $token = (string) config('sync.gateway.token');
        $attempts = max(1, (int) config('sync.gateway.retry_attempts', 3));
        $sleepMs = max(50, (int) config('sync.gateway.retry_sleep_ms', 300));

        try {
            return Http::retry($attempts, $sleepMs, throw: false)
                ->timeout((int) config('sync.gateway.timeout_seconds', 30))
                ->acceptJson()
                ->withToken($token)
                ->withHeaders($this->gatewaySecurityHeaders())
                ->get($url, $query);
        } catch (\Throwable $exception) {
            Log::warning('Gateway request exception', [
                'url' => $url,
                'attempts' => $attempts,
                'error' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    private function logGatewayFailure(string $operation, string $entity, ?Response $response, array $context = []): void
    {
        Log::warning('SyncDeck Gateway request failed', array_merge($context, [
            'operation' => $operation,
            'entity' => $entity,
            'status' => $response?->status(),
            'body' => $response?->body(),
        ]));
    }
}
