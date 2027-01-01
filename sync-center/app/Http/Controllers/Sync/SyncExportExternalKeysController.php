<?php

namespace App\Http\Controllers\Sync;

use App\Http\Controllers\Controller;
use App\Services\Sync\Writers\TargetApiWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SyncExportExternalKeysController extends Controller
{
    public function __construct(private readonly TargetApiWriter $writer)
    {
    }

    public function index(Request $request, string $entity): JsonResponse
    {
        $since = $request->query('since');
        $response = $this->writer->getAllExternalKeys($entity, is_string($since) ? $since : null);

        if ($response === null) {
            return response()->json([
                'message' => 'Failed to fetch external keys from target database.',
            ], 422);
        }

        return response()->json($response);
    }
}