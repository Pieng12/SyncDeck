<?php

namespace App\Services\Sync\Writers;

use App\Services\Sync\MockTargetService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Sends normalized sync payloads to either the built-in Mock Target store
 * (`TARGET_API_BASE_URL=mock`) or your own production REST API.
 *
 * [CUSTOMIZE HERE] When connecting a real production Target API, implement
 * these 5 Bearer-authenticated endpoints on your backend:
 *   - POST /api/sync/ingest/{entity}            Body: { records: [...] } or single envelope
 *                                               Resp: { processed_count, skipped_count, failed_count, results: [...] }
 *   - POST /api/sync/existing-keys/{entity}     Body: { keys: [...] } -> { existing_keys: [...] }
 *   - GET  /api/sync/remote-state               Resp: { state: { entity: count, ... } }
 *   - GET  /api/sync/export/external-keys/{entity}?since=...
 *                                               Resp: { external_keys: [...], watermark, timestamp_column }
 *   - POST /api/sync/rollback-run               Body: { synced_external_keys: { entity: [...] } }
 *                                               Resp: { deleted_by_entity, skipped_by_entity, errors_by_entity }
 */
class TargetApiWriter
{
    public function __construct(
        private readonly MockTargetService $mockTarget,
    ) {
    }

    public function usingMockTarget(): bool
    {
        $baseUrl = strtolower(trim((string) config('sync.target_api.base_url', 'mock')));
        $appUrl = strtolower(rtrim((string) config('app.url'), '/'));

        return in_array($baseUrl, ['', 'mock', 'local'], true)
            || ($appUrl !== '' && rtrim($baseUrl, '/') === $appUrl && app()->environment(['local', 'testing']));
    }

    public function existingExternalKeys(string $entity, array $keys): array
    {
        $keys = collect($keys)
            ->map(fn ($value) => trim((string) $value))
            ->filter(fn (string $value) => $value !== '')
            ->unique()
            ->values()
            ->all();

        if ($keys === []) {
            return [];
        }

        if ($this->usingMockTarget()) {
            return $this->mockTarget->existingKeys($entity, $keys);
        }

        $baseUrl = rtrim((string) config('sync.target_api.base_url'), '/');
        $token = (string) config('sync.target_api.token');

        $response = Http::withToken($token)
            ->retry(
                max(1, (int) config('sync.target_api.retry_attempts', 3)),
                max(0, (int) config('sync.target_api.retry_sleep_ms', 1500)),
            )
            ->connectTimeout((int) config('sync.target_api.connect_timeout_seconds', 30))
            ->timeout((int) config('sync.target_api.timeout_seconds', 120))
            ->post($baseUrl.'/api/sync/existing-keys/'.$entity, [
                'keys' => $keys,
            ]);

        if (!$response->successful()) {
            $reason = $response->json('message') ?? $response->body();
            throw new \RuntimeException('Failed to fetch existing keys for '.$entity.': '.$reason);
        }

        $existing = $response->json('existing_keys');
        if (!is_array($existing)) {
            return [];
        }

        return collect($existing)
            ->map(fn ($value) => trim((string) $value))
            ->filter(fn (string $value) => $value !== '')
            ->unique()
            ->values()
            ->all();
    }

    public function upsert(string $entity, array $payload): array
    {
        if ($this->usingMockTarget()) {
            $res = $this->mockTarget->ingest($entity, $payload);
            $status = (string) ($res['processed_status'] ?? 'processed');

            return [
                'ok' => (bool) ($res['ok'] ?? false),
                'external_key' => $payload['external_key'] ?? null,
                'processed_status' => $status,
                'skipped' => $status === 'skipped',
                'reason' => $res['processed_message'] ?? null,
            ];
        }

        $baseUrl = rtrim((string) config('sync.target_api.base_url'), '/');
        $token = (string) config('sync.target_api.token');

        $response = Http::withToken($token)
            ->retry(
                max(1, (int) config('sync.target_api.retry_attempts', 3)),
                max(0, (int) config('sync.target_api.retry_sleep_ms', 1500)),
            )
            ->connectTimeout((int) config('sync.target_api.connect_timeout_seconds', 30))
            ->timeout((int) config('sync.target_api.timeout_seconds', 120))
            ->post($baseUrl.'/api/sync/ingest/'.$entity, $payload);

        if ($response->successful()) {
            $processedStatus = (string) ($response->json('processed_status') ?? 'processed');

            return [
                'ok' => true,
                'external_key' => $payload['external_key'] ?? null,
                'processed_status' => $processedStatus,
                'skipped' => $processedStatus === 'skipped',
                'reason' => $response->json('processed_message') ?? null,
            ];
        }

        return [
            'ok' => false,
            'external_key' => $payload['external_key'] ?? null,
            'reason' => $response->json('message') ?? $response->body(),
        ];
    }

    public function upsertBatch(string $entity, array $payloads): array
    {
        $payloads = collect($payloads)
            ->filter(fn ($payload) => is_array($payload))
            ->values()
            ->all();

        if ($payloads === []) {
            return [
                'ok' => true,
                'processed_count' => 0,
                'skipped_count' => 0,
                'failed_count' => 0,
                'results' => [],
            ];
        }

        $ingestBatchSize = max(1, (int) config('sync.target_api.ingest_batch_size', 50));
        $sleepBetweenChunksMs = max(0, (int) config('sync.target_api.sleep_between_chunks_ms', 50));

        if ($this->usingMockTarget()) {
            $processed = 0;
            $skipped = 0;
            $failed = 0;
            $results = [];

            foreach (array_chunk($payloads, $ingestBatchSize) as $chunk) {
                $res = $this->mockTarget->ingestBatch($entity, $chunk);
                $processed += (int) ($res['processed_count'] ?? 0);
                $skipped += (int) ($res['skipped_count'] ?? 0);
                $failed += (int) ($res['failed_count'] ?? 0);
                $results = array_merge($results, (array) ($res['results'] ?? []));
            }

            return [
                'ok' => true,
                'processed_count' => $processed,
                'skipped_count' => $skipped,
                'failed_count' => $failed,
                'results' => $results,
            ];
        }

        $baseUrl = rtrim((string) config('sync.target_api.base_url'), '/');
        $token = (string) config('sync.target_api.token');

        $processed = 0;
        $skipped = 0;
        $failed = 0;
        $results = [];

        foreach (array_chunk($payloads, $ingestBatchSize) as $chunkIndex => $chunk) {
            $response = Http::withToken($token)
                ->retry(
                    max(1, (int) config('sync.target_api.retry_attempts', 3)),
                    max(0, (int) config('sync.target_api.retry_sleep_ms', 1500)),
                )
                ->connectTimeout((int) config('sync.target_api.connect_timeout_seconds', 30))
                ->timeout((int) config('sync.target_api.timeout_seconds', 120))
                ->post($baseUrl.'/api/sync/ingest/'.$entity, [
                    'records' => $chunk,
                ]);

            if (!$response->successful()) {
                $reason = $response->json('message') ?? $response->body();
                Log::warning('TargetApiWriter upsertBatch failed', [
                    'entity' => $entity,
                    'chunk_index' => $chunkIndex,
                    'chunk_count' => count($chunk),
                    'total_requested' => count($payloads),
                    'status' => $response->status(),
                    'body' => $response->body(),
                ]);
                throw new \RuntimeException('Failed to batch upsert '.$entity.': '.$reason);
            }

            $processed += (int) ($response->json('processed_count') ?? 0);
            $skipped += (int) ($response->json('skipped_count') ?? 0);
            $failed += (int) ($response->json('failed_count') ?? 0);
            $results = array_merge($results, (array) ($response->json('results') ?? []));

            if ($sleepBetweenChunksMs > 0) {
                usleep($sleepBetweenChunksMs * 1000);
            }
        }

        return [
            'ok' => true,
            'processed_count' => $processed,
            'skipped_count' => $skipped,
            'failed_count' => $failed,
            'results' => $results,
        ];
    }

    public function getAllExternalKeys(string $entity, ?string $since = null): ?array
    {
        if ($this->usingMockTarget()) {
            return $this->mockTarget->exportExternalKeys($entity, $since);
        }

        $baseUrl = rtrim((string) config('sync.target_api.base_url'), '/');
        $token = (string) config('sync.target_api.token');

        try {
            $response = Http::withToken($token)
                ->retry(
                    max(1, (int) config('sync.target_api.retry_attempts', 3)),
                    max(0, (int) config('sync.target_api.retry_sleep_ms', 1500)),
                )
                ->connectTimeout((int) config('sync.target_api.connect_timeout_seconds', 30))
                ->timeout((int) config('sync.target_api.timeout_seconds', 120))
                ->get($baseUrl.'/api/sync/export/external-keys/'.$entity, array_filter([
                    'since' => $since,
                ], fn ($value) => $value !== null && $value !== ''));

            if (!$response->successful()) {
                return null;
            }

            return $response->json();
        } catch (\Throwable) {
            return null;
        }
    }

    public function getRecordByExternalKey(string $entity, string $externalKey): ?array
    {
        if ($this->usingMockTarget()) {
            return $this->mockTarget->exportRecord($entity, $externalKey);
        }

        $baseUrl = rtrim((string) config('sync.target_api.base_url'), '/');
        $token = (string) config('sync.target_api.token');

        try {
            $response = Http::withToken($token)
                ->timeout((int) config('sync.target_api.timeout_seconds', 30))
                ->get($baseUrl.'/api/sync/export/record/'.$entity.'/'.$externalKey);

            if (!$response->successful()) {
                return null;
            }

            return $response->json();
        } catch (\Throwable) {
            return null;
        }
    }

    public function rollbackKeys(array $syncedExternalKeys): array
    {
        if ($this->usingMockTarget()) {
            return $this->mockTarget->rollbackRun($syncedExternalKeys);
        }

        $baseUrl = rtrim((string) config('sync.target_api.base_url'), '/');
        $token = (string) config('sync.target_api.token');

        $response = Http::withToken($token)
            ->retry(3, 1000)
            ->connectTimeout(60)
            ->timeout(120)
            ->post($baseUrl.'/api/sync/rollback-run', [
                'synced_external_keys' => $syncedExternalKeys,
            ]);

        if ($response->successful() || $response->status() === 207) {
            return [
                'ok' => true,
                'deleted_by_entity' => (array) ($response->json('deleted_by_entity') ?? []),
                'skipped_by_entity' => (array) ($response->json('skipped_by_entity') ?? []),
                'errors_by_entity' => (array) ($response->json('errors_by_entity') ?? []),
            ];
        }

        return [
            'ok' => false,
            'deleted_by_entity' => [],
            'skipped_by_entity' => [],
            'errors_by_entity' => ['_request' => $response->json('message') ?? $response->body()],
        ];
    }

    public function deleteByExternalKey(string $entity, string $externalKey): array
    {
        if ($this->usingMockTarget()) {
            $res = $this->mockTarget->rollbackRun([$entity => [$externalKey]]);
            $deleted = (int) ($res['deleted_by_entity'][$entity] ?? 0);

            if ($deleted < 1) {
                return [
                    'ok' => false,
                    'external_key' => $externalKey,
                    'reason' => 'Record not found in target store.',
                ];
            }

            return ['ok' => true, 'external_key' => $externalKey];
        }

        try {
            $res = $this->rollbackKeys([$entity => [$externalKey]]);
            $deletedByEntity = (array) ($res['deleted_by_entity'] ?? []);
            $skippedByEntity = (array) ($res['skipped_by_entity'] ?? []);
            $errorsByEntity = (array) ($res['errors_by_entity'] ?? []);

            if (isset($errorsByEntity[$entity])) {
                return [
                    'ok' => false,
                    'external_key' => $externalKey,
                    'reason' => is_string($errorsByEntity[$entity]) ? $errorsByEntity[$entity] : 'Rollback error on target API.',
                ];
            }

            if (isset($skippedByEntity[$entity])) {
                return [
                    'ok' => false,
                    'external_key' => $externalKey,
                    'reason' => 'Target API skipped deletion.',
                ];
            }

            if ((int) ($deletedByEntity[$entity] ?? 0) < 1) {
                return [
                    'ok' => false,
                    'external_key' => $externalKey,
                    'reason' => 'Record not found or could not be deleted on target.',
                ];
            }

            return ['ok' => true, 'external_key' => $externalKey];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'external_key' => $externalKey,
                'reason' => $e->getMessage(),
            ];
        }
    }
}
