<?php

namespace App\Services\Sync;

use Illuminate\Support\Facades\DB;

/**
 * Built-in Target API simulator backed by the `sync_mock_ingests` table.
 *
 * Lets SyncDeck run 1-click demos and integration tests with zero external
 * services while exercising true upsert semantics, parent referential checks
 * (`_parent_keys` -> `status: 'skipped'`), reconciliation, and rollbacks.
 *
 * Not used when `TARGET_API_BASE_URL` points to a real external REST API.
 */
class MockTargetService
{
    public function ingest(string $entity, array $body): array
    {
        if (isset($body['records']) && is_array($body['records'])) {
            return $this->ingestBatch($entity, $body['records']);
        }

        $result = $this->upsertSingle($entity, $body);

        return [
            'ok' => $result['status'] !== 'failed',
            'entity' => $entity,
            'external_key' => $result['external_key'],
            'processed_status' => $result['status'],
            'processed_message' => $result['message'],
            'processed_count' => $result['status'] === 'processed' ? 1 : 0,
            'skipped_count' => $result['status'] === 'skipped' ? 1 : 0,
            'failed_count' => $result['status'] === 'failed' ? 1 : 0,
            'results' => [$result],
        ];
    }

    public function ingestBatch(string $entity, array $records): array
    {
        $processed = 0;
        $skipped = 0;
        $failed = 0;
        $results = [];

        foreach ($records as $record) {
            if (!is_array($record)) {
                $failed++;
                $results[] = [
                    'status' => 'failed',
                    'external_key' => null,
                    'message' => 'Invalid record payload.',
                ];
                continue;
            }

            $result = $this->upsertSingle($entity, $record);
            $results[] = $result;

            if ($result['status'] === 'processed') {
                $processed++;
            } elseif ($result['status'] === 'skipped') {
                $skipped++;
            } else {
                $failed++;
            }
        }

        return [
            'ok' => true,
            'entity' => $entity,
            'processed_count' => $processed,
            'skipped_count' => $skipped,
            'failed_count' => $failed,
            'results' => $results,
        ];
    }

    public function existingKeys(string $entity, array $keys): array
    {
        $keys = array_values(array_unique(array_filter(
            array_map(fn ($value) => trim((string) $value), $keys),
            fn (string $value) => $value !== '',
        )));

        if ($keys === []) {
            return [];
        }

        return DB::table('sync_mock_ingests')
            ->where('entity', $entity)
            ->whereIn('external_key', $keys)
            ->pluck('external_key')
            ->filter(fn ($value) => is_string($value) && $value !== '')
            ->values()
            ->all();
    }

    public function remoteState(): array
    {
        $counts = DB::table('sync_mock_ingests')
            ->select('entity', DB::raw('COUNT(*) as total'))
            ->groupBy('entity')
            ->get()
            ->mapWithKeys(fn ($row) => [(string) $row->entity => (int) $row->total])
            ->all();

        $state = [];
        foreach (array_keys((array) config('sync.entities', [])) as $entity) {
            $state[$entity] = (int) ($counts[$entity] ?? 0);
        }

        return [
            'state' => $state,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    public function exportExternalKeys(string $entity, ?string $since = null): array
    {
        $query = DB::table('sync_mock_ingests')
            ->where('entity', $entity);

        if ($since !== null && trim($since) !== '') {
            $query->where('updated_at', '>', $since);
        }

        $keys = $query
            ->pluck('external_key')
            ->filter(fn ($value) => is_string($value) && $value !== '')
            ->unique()
            ->values()
            ->all();

        $watermark = DB::table('sync_mock_ingests')
            ->where('entity', $entity)
            ->max('updated_at');

        return [
            'entity' => $entity,
            'external_keys' => $keys,
            'watermark' => $watermark,
            'timestamp_column' => 'updated_at',
        ];
    }

    public function exportRecord(string $entity, string $externalKey): ?array
    {
        $record = DB::table('sync_mock_ingests')
            ->where('entity', $entity)
            ->where('external_key', $externalKey)
            ->first();

        if (!$record) {
            return null;
        }

        return [
            'entity' => $record->entity,
            'external_key' => $record->external_key,
            'payload' => json_decode((string) $record->payload, true),
            'received_at' => $record->received_at,
            'updated_at' => $record->updated_at,
        ];
    }

    public function rollbackRun(array $syncedExternalKeys): array
    {
        $deletedByEntity = [];
        $skippedByEntity = [];
        $errorsByEntity = [];

        foreach ($syncedExternalKeys as $entity => $keys) {
            $entityName = (string) $entity;
            $cleanKeys = array_values(array_unique(array_filter(
                array_map(fn ($value) => trim((string) $value), (array) $keys),
                fn (string $value) => $value !== '',
            )));

            if ($cleanKeys === []) {
                $deletedByEntity[$entityName] = 0;
                continue;
            }

            try {
                $deleted = DB::table('sync_mock_ingests')
                    ->where('entity', $entityName)
                    ->whereIn('external_key', $cleanKeys)
                    ->delete();

                $deletedByEntity[$entityName] = (int) $deleted;
            } catch (\Throwable $exception) {
                $errorsByEntity[$entityName] = $exception->getMessage();
            }
        }

        return [
            'ok' => $errorsByEntity === [],
            'deleted_by_entity' => $deletedByEntity,
            'skipped_by_entity' => $skippedByEntity,
            'errors_by_entity' => $errorsByEntity,
        ];
    }

    public function listRecords(string $entity, int $limit = 50): array
    {
        $safeLimit = min(max(1, $limit), 100);

        return DB::table('sync_mock_ingests')
            ->where('entity', $entity)
            ->orderByDesc('id')
            ->limit($safeLimit)
            ->get()
            ->map(fn ($row): array => [
                'external_key' => (string) $row->external_key,
                'payload' => json_decode((string) $row->payload, true),
                'received_at' => $row->received_at,
                'updated_at' => $row->updated_at,
            ])
            ->all();
    }

    public function metaSummary(): array
    {
        $remote = $this->remoteState();

        return [
            'mode' => 'mock_target',
            'entities' => $remote['state'],
            'generated_at' => $remote['generated_at'],
        ];
    }

    private function upsertSingle(string $entity, array $envelope): array
    {
        $externalKey = trim((string) ($envelope['external_key'] ?? ''));
        if ($externalKey === '') {
            return [
                'status' => 'failed',
                'external_key' => null,
                'message' => 'Missing external_key in payload.',
            ];
        }

        // Validate parent references exist in mock target store when configured
        $parentKeys = (array) data_get($envelope, 'payload._parent_keys', []);
        foreach ($parentKeys as $parentEntity => $parentExternalKey) {
            $parentExternalKey = trim((string) $parentExternalKey);
            if ($parentExternalKey === '') {
                continue;
            }

            $exists = DB::table('sync_mock_ingests')
                ->where('entity', (string) $parentEntity)
                ->where('external_key', $parentExternalKey)
                ->exists();

            if (!$exists) {
                return [
                    'status' => 'skipped',
                    'external_key' => $externalKey,
                    'message' => "Skipped: parent '{$parentEntity}' ({$parentExternalKey}) does not exist in target yet.",
                ];
            }
        }

        $now = now();
        $existing = DB::table('sync_mock_ingests')
            ->where('entity', $entity)
            ->where('external_key', $externalKey)
            ->exists();

        if ($existing) {
            DB::table('sync_mock_ingests')
                ->where('entity', $entity)
                ->where('external_key', $externalKey)
                ->update([
                    'payload' => json_encode($envelope, JSON_UNESCAPED_UNICODE),
                    'received_at' => $now,
                    'updated_at' => $now,
                ]);
        } else {
            DB::table('sync_mock_ingests')->insert([
                'entity' => $entity,
                'external_key' => $externalKey,
                'payload' => json_encode($envelope, JSON_UNESCAPED_UNICODE),
                'received_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return [
            'status' => 'processed',
            'external_key' => $externalKey,
            'message' => $existing ? 'Updated existing record in Mock Target.' : 'Inserted record into Mock Target.',
        ];
    }
}
