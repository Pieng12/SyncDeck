<?php

namespace App\Services\Sync;

use App\Models\Sync\SyncRun;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class SyncEventLogger
{
    public function logRunStarted(SyncRun $run): void
    {
        $this->send('sync_run', (string) $run->id, 'Sync started', [
            'run_id' => $run->id,
            'entity' => $run->entity,
            'triggered_by' => $run->triggered_by,
            'status' => $run->status,
        ]);
    }

    public function logEntityStarted(SyncRun $run, string $entity): void
    {
        $this->send($entity, (string) $run->id.':'.$entity, 'Sync '.$entity.' started', [
            'run_id' => $run->id,
            'entity' => $entity,
        ]);
    }

    public function logEntityFinished(SyncRun $run, string $entity, string $status, ?string $message = null): void
    {
        $this->send($entity, (string) $run->id.':'.$entity, 'Sync '.$entity.' '.$status, [
            'run_id' => $run->id,
            'entity' => $entity,
            'status' => $status,
            'message' => $message,
        ], $status, $message);
    }

    public function logRunFinished(SyncRun $run, string $status, ?string $message = null): void
    {
        $this->send('sync_run', (string) $run->id, 'Sync '.$status, [
            'run_id' => $run->id,
            'entity' => $run->entity,
            'status' => $status,
            'source_count' => $run->source_count,
            'upserted_count' => $run->upserted_count,
            'failed_count' => $run->failed_count,
        ], $status, $message);
    }

    public function logMessage(SyncRun $run, string $level, string $message): void
    {
        Log::log($level, 'Sync Run #'.$run->id.': '.$message, [
            'run_id' => $run->id,
            'entity' => $run->entity,
        ]);
    }

    private function send(
        string $entity,
        string $externalKey,
        string $message,
        array $payload,
        string $status = 'processed',
        ?string $processedMessage = null,
    ): void {
        $baseUrl = strtolower(rtrim((string) config('sync.target_api.base_url', 'mock'), '/'));
        $token = (string) config('sync.target_api.token', '');

        if (in_array($baseUrl, ['', 'mock', 'local'], true) || $token === '') {
            Log::info('[SyncDeck] '.$message, array_merge($payload, [
                'external_key' => $externalKey,
                'status' => $status,
                'detail' => $processedMessage,
            ]));

            return;
        }

        try {
            Http::withToken($token)
                ->timeout((int) config('sync.target_api.timeout_seconds', 30))
                ->post(rtrim((string) config('sync.target_api.base_url'), '/').'/api/sync/log-event', [
                    'entity' => $entity,
                    'external_key' => $externalKey,
                    'payload' => array_merge($payload, ['message' => $message]),
                    'processed_status' => $status,
                    'processed_message' => $processedMessage ?? $message,
                ]);
        } catch (\Throwable $exception) {
            Log::warning('Failed to send sync event log: '.$exception->getMessage());
        }
    }
}
