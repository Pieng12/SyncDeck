<?php

namespace App\Http\Controllers\Sync;

use App\Http\Controllers\Controller;
use App\Services\Sync\SourceStateChecker;
use Illuminate\Http\JsonResponse;

class SyncOfflineStateController extends Controller
{
    public function __construct(private readonly SourceStateChecker $checker)
    {
    }

    public function index(): JsonResponse
    {
        $sourceState = $this->checker->getOfflineState(fresh: request()->boolean('fresh', false));

        if (!$sourceState) {
            $error = $this->checker->lastError();

            return response()->json([
                'ok' => false,
                'message' => $error['title'] ?? 'Failed to fetch source database state.',
                'error' => $error,
            ], 500);
        }

        return response()->json([
            'ok' => true,
            'offline_state' => $sourceState,
        ]);
    }
}
