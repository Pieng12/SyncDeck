<?php

namespace App\Http\Controllers\Sync;

use App\Http\Controllers\Controller;
use App\Services\Sync\RemoteStateChecker;
use Illuminate\Http\JsonResponse;

class SyncRemoteStateController extends Controller
{
    public function __construct(private readonly RemoteStateChecker $checker)
    {
    }

    public function index(): JsonResponse
    {
        $remoteState = $this->checker->getRemoteState(fresh: request()->boolean('fresh', false));

        if (!$remoteState) {
            $error = $this->checker->lastError();

            return response()->json([
                'ok' => false,
                'message' => $error['title'] ?? 'Failed to fetch target state.',
                'error' => $error,
            ], 500);
        }

        return response()->json([
            'ok' => true,
            'remote_state' => $remoteState,
        ]);
    }
}
