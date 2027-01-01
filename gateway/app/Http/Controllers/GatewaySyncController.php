<?php

namespace App\Http\Controllers;

use App\Services\Gateway\DeltaExportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class GatewaySyncController extends Controller
{
    public function __construct(
        private readonly DeltaExportService $service,
    ) {
    }

    public function health(): JsonResponse
    {
        $connName = (string) config('gateway.source_connection', 'source_readonly');
        $connCfg = (array) config("database.connections.{$connName}", []);
        $driver = (string) ($connCfg['driver'] ?? 'unknown');

        return response()->json([
            'status' => 'ok',
            'service' => 'syncdeck-gateway',
            'timestamp' => now()->toIso8601String(),
            'source' => [
                'connection' => $connName,
                'driver' => $driver,
                'host' => (string) ($connCfg['host'] ?? ($driver === 'sqlite' ? 'local-file' : '')),
                'port' => isset($connCfg['port']) ? (string) $connCfg['port'] : null,
                'database' => (string) ($connCfg['database'] ?? ''),
                'read_only' => true,
            ],
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'entity' => ['nullable', 'string', 'max:64'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $entity = isset($validated['entity']) ? (string) $validated['entity'] : null;
        $limit = (int) ($validated['limit'] ?? 20);

        return response()->json($this->service->summary($entity, $limit));
    }

    public function runEvents(Request $request, string $runId): JsonResponse
    {
        $validated = $request->validate([
            'event_type' => ['nullable', 'string', 'max:64'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $eventType = isset($validated['event_type']) ? (string) $validated['event_type'] : null;
        $limit = (int) ($validated['limit'] ?? 100);

        return response()->json($this->service->runEvents($runId, $eventType, $limit));
    }

    public function state(string $entity): JsonResponse
    {
        if (!$this->service->isSupportedEntity($entity)) {
            return response()->json([
                'message' => 'Entity not supported.',
                'entity' => $entity,
            ], 422);
        }

        return response()->json($this->service->state($entity));
    }

    public function states(): JsonResponse
    {
        return response()->json($this->service->states());
    }

    public function export(Request $request, string $entity): JsonResponse
    {
        if (!$this->service->isSupportedEntity($entity)) {
            return response()->json([
                'message' => 'Entity not supported.',
                'entity' => $entity,
            ], 422);
        }

        $validated = $request->validate([
            'since_key' => ['nullable', 'string', 'max:255'],
            'since_ts' => ['nullable', 'string', 'max:64'],
            'limit' => ['nullable', 'integer', 'min:1'],
            'run_id' => ['nullable', 'string', 'max:64'],
            'preview' => ['nullable', 'boolean'],
        ]);

        $runId = (string) ($validated['run_id'] ?? Str::uuid()->toString());
        $sinceKey = isset($validated['since_key']) ? (string) $validated['since_key'] : null;
        $sinceTs = isset($validated['since_ts']) ? (string) $validated['since_ts'] : null;
        $limit = (int) ($validated['limit'] ?? config('gateway.max_limit', 500));
        $preview = filter_var($validated['preview'] ?? false, FILTER_VALIDATE_BOOL);

        $result = $this->service->exportDelta($entity, $sinceKey, $limit, $runId, $request->ip(), $sinceTs, $preview);

        return response()->json($result);
    }
}
