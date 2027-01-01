<?php

namespace App\Http\Controllers\MockTarget;

use App\Http\Controllers\Controller;
use App\Services\Sync\MockTargetService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MockTargetApiController extends Controller
{
    public function __construct(
        private readonly MockTargetService $mockTarget,
    ) {
    }

    public function ingest(Request $request, string $entity): JsonResponse
    {
        return response()->json($this->mockTarget->ingest($entity, $request->all()));
    }

    public function existingKeys(Request $request, string $entity): JsonResponse
    {
        $keys = (array) $request->input('keys', []);

        return response()->json([
            'entity' => $entity,
            'existing_keys' => $this->mockTarget->existingKeys($entity, $keys),
        ]);
    }

    public function remoteState(): JsonResponse
    {
        return response()->json($this->mockTarget->remoteState());
    }

    public function exportExternalKeys(Request $request, string $entity): JsonResponse
    {
        $since = $request->query('since');

        return response()->json(
            $this->mockTarget->exportExternalKeys($entity, is_string($since) ? $since : null),
        );
    }

    public function exportRecord(string $entity, string $externalKey): JsonResponse
    {
        $record = $this->mockTarget->exportRecord($entity, $externalKey);
        if ($record === null) {
            return response()->json(['message' => 'Record not found.'], 404);
        }

        return response()->json($record);
    }

    public function rollbackRun(Request $request): JsonResponse
    {
        $syncedKeys = (array) $request->input('synced_external_keys', []);

        return response()->json($this->mockTarget->rollbackRun($syncedKeys));
    }

    public function metaSummary(): JsonResponse
    {
        return response()->json($this->mockTarget->metaSummary());
    }
}
