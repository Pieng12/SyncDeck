<?php

namespace App\Services\Sync;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class SourceStateChecker
{
    protected string $connectionName;
    protected int $cacheTtlMinutes = 5;
    protected ?array $lastError = null;

    public function __construct()
    {
        $this->connectionName = (string) config('sync.source_connection', 'source_readonly');
    }

    public function getOfflineState(bool $fresh = false): ?array
    {
        $this->lastError = null;
        $driver = (string) config('sync.source_driver', 'gateway');
        $cacheKey = 'sync:source_state:'.md5($driver.':'.$this->connectionName);

        if (!$fresh && Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        $entities = (array) config('sync.entities', []);
        if ($entities === []) {
            $this->lastError = $this->buildError(
                code: 'missing_source_entities',
                title: 'Entity registry is empty',
                detail: 'config/sync.php does not define any entities yet.',
                suggestions: ['Add at least one entity definition in config/sync.php.'],
            );

            return null;
        }

        if ($driver === 'gateway') {
            return $this->getGatewayState($cacheKey, $entities);
        }

        try {
            $state = [];

            foreach ($entities as $entity => $config) {
                $table = (string) ($config['source_table'] ?? '');
                $keyColumn = (string) ($config['source_key'] ?? 'id');

                if ($table === '') {
                    continue;
                }

                if (!Schema::connection($this->connectionName)->hasTable($table)) {
                    $state[$entity] = [
                        'table' => $table,
                        'count' => null,
                        'latest_at' => null,
                        'note' => 'missing_table',
                    ];
                    continue;
                }

                $timestampColumn = $this->resolveTimestampColumn($table, $config['updated_at_column'] ?? null);
                $count = (int) DB::connection($this->connectionName)->table($table)->count($keyColumn ?: '*');
                $latestAt = $timestampColumn
                    ? DB::connection($this->connectionName)->table($table)->max($timestampColumn)
                    : null;

                $state[$entity] = [
                    'table' => $table,
                    'count' => $count,
                    'latest_at' => $latestAt,
                    'timestamp_column' => $timestampColumn,
                ];
            }

            $result = [
                'connection' => $this->connectionName,
                'generated_at' => now()->toIso8601String(),
                'entities' => $state,
            ];

            Cache::put($cacheKey, $result, now()->addMinutes($this->cacheTtlMinutes));

            return $result;
        } catch (Throwable $exception) {
            $this->lastError = $this->buildError(
                code: 'source_database_error',
                title: 'Failed to read source database',
                detail: $exception->getMessage(),
                suggestions: [
                    'Verify SOURCE_DB_DRIVER, SOURCE_DB_HOST, SOURCE_DB_DATABASE, and read-only credentials.',
                    'Ensure the source database is reachable from the SyncDeck Control Center.',
                    'Confirm source_table and source_key in config/sync.php match your schema.',
                ],
                context: ['connection' => $this->connectionName],
            );

            return null;
        }
    }

    private function resolveTimestampColumn(string $table, mixed $configuredColumn): ?string
    {
        $candidates = [
            'updated_at',
            'updated_on',
            'modified_at',
            'modified_on',
            'last_updated_at',
            'last_update',
            'created_at',
        ];

        if (is_string($configuredColumn) && trim($configuredColumn) !== '') {
            array_unshift($candidates, trim($configuredColumn));
        }

        foreach (array_unique($candidates) as $column) {
            if (Schema::connection($this->connectionName)->hasColumn($table, $column)) {
                return $column;
            }
        }

        return null;
    }

    private function getGatewayState(string $cacheKey, array $entities): ?array
    {
        $baseUrl = rtrim((string) config('sync.gateway.base_url'), '/');
        $token = (string) config('sync.gateway.token');

        if ($baseUrl === '' || $token === '') {
            $this->lastError = $this->buildError(
                code: 'missing_gateway_config',
                title: 'SyncDeck Gateway configuration is incomplete',
                detail: 'GATEWAY_BASE_URL or GATEWAY_TOKEN is empty.',
                suggestions: [
                    'Set GATEWAY_BASE_URL in sync-center/.env (e.g. http://127.0.0.1:8081).',
                    'Set GATEWAY_TOKEN to match the gateway service token.',
                ],
            );

            return null;
        }

        $url = $baseUrl.'/api/gateway/states';
        $timestamp = (string) now()->timestamp;
        $nonce = Str::uuid()->toString();
        $headers = [
            'X-Sync-Timestamp' => $timestamp,
            'X-Sync-Nonce' => $nonce,
        ];

        $signingKey = trim((string) config('sync.gateway.signing_key', ''));
        if ($signingKey !== '') {
            $headers['X-Sync-Signature'] = hash_hmac('sha256', $timestamp.'|'.$nonce, $signingKey);
        }

        try {
            $response = Http::timeout((int) config('sync.gateway.timeout_seconds', 30))
                ->acceptJson()
                ->withToken($token)
                ->withHeaders($headers)
                ->get($url);

            if ($response->successful()) {
                $data = (array) $response->json();
                $state = [];

                foreach ($entities as $entity => $config) {
                    $entityData = $data[$entity] ?? null;
                    if (is_array($entityData)) {
                        $state[$entity] = [
                            'table' => $config['source_table'] ?? '',
                            'count' => $entityData['total_rows'] ?? 0,
                            'pending_rows' => $entityData['pending_rows'] ?? 0,
                            'latest_at' => $entityData['latest_at'] ?? null,
                            'timestamp_column' => $config['updated_at_column'] ?? null,
                        ];
                    } else {
                        $state[$entity] = [
                            'table' => $config['source_table'] ?? '',
                            'count' => null,
                            'latest_at' => null,
                            'note' => 'missing_in_gateway',
                        ];
                    }
                }

                $result = [
                    'connection' => 'gateway',
                    'generated_at' => now()->toIso8601String(),
                    'entities' => $state,
                ];

                Cache::put($cacheKey, $result, now()->addMinutes($this->cacheTtlMinutes));

                return $result;
            }

            $this->lastError = $this->httpError(
                code: 'gateway_http_error',
                title: 'SyncDeck Gateway rejected the state request',
                url: $url,
                status: $response->status(),
                body: $response->body(),
            );
        } catch (Throwable $e) {
            $this->lastError = $this->buildError(
                code: 'gateway_connection_error',
                title: 'Unable to connect to SyncDeck Gateway',
                detail: $e->getMessage(),
                suggestions: [
                    'Verify GATEWAY_BASE_URL is correct and the gateway service is running.',
                    'Check firewall, VPN, or Docker network connectivity between services.',
                    'If IP allowlisting is enabled, add the sync-center IP to GATEWAY_ALLOWED_IPS.',
                ],
                context: ['url' => $url],
            );
            Log::warning('Failed to fetch state from gateway: '.$e->getMessage());
        }

        return null;
    }

    public function lastError(): ?array
    {
        return $this->lastError;
    }

    private function httpError(string $code, string $title, string $url, int $status, string $body): array
    {
        $suggestions = match ($status) {
            401 => ['Token mismatch or missing. Ensure GATEWAY_TOKEN matches on both services.'],
            403 => ['Request blocked by IP allowlist. Add this host IP to GATEWAY_ALLOWED_IPS.'],
            404 => ['Endpoint not found. Verify GATEWAY_BASE_URL and gateway routes: '.$url],
            429 => ['Rate limit exceeded. Wait a moment or increase GATEWAY_RATE_LIMIT_PER_MINUTE.'],
            500, 502, 503, 504 => ['Gateway returned a server error. Inspect gateway logs and source DB connection.'],
            default => ['Check HTTP status, base URL, token, IP allowlist, and gateway logs.'],
        };

        return $this->buildError($code, $title, 'HTTP '.$status.' while calling SyncDeck Gateway.', $suggestions, [
            'url' => $url,
            'http_status' => $status,
            'response' => Str::limit($body, 800),
        ]);
    }

    private function buildError(string $code, string $title, string $detail, array $suggestions = [], array $context = []): array
    {
        return [
            'code' => $code,
            'title' => $title,
            'detail' => $detail,
            'suggestions' => $suggestions,
            'context' => $context,
            'checked_at' => now()->toIso8601String(),
        ];
    }
}
