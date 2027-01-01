<?php

namespace App\Http\Controllers\Api;

use App\Models\Sync\SyncRun;
use App\Models\Sync\SyncComparisonLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SyncComparisonController extends \Illuminate\Routing\Controller
{
    /**
     * Get comparison report for a specific sync run
     */
    public function showForRun(SyncRun $run): JsonResponse
    {
        $page = max(1, (int) request()->query('page', 1));
        $perPage = min(200, max(25, (int) request()->query('per_page', 100)));

        $query = $run->comparisons()->orderByDesc('created_at');
        $total = (int) $query->count();
        $comparisons = $query
            ->forPage($page, $perPage)
            ->get();

        $grouped = [
            'missing_in_target' => [],
            'missing_in_source' => [],
            'timestamp_conflict' => [],
        ];

        $summary = [
            'total' => $total,
            'detected' => 0,
            'resolved' => 0,
            'ignored' => 0,
        ];

        foreach ($comparisons as $comparison) {
            $type = $comparison->discrepancy_type;
            $status = $comparison->status;

            if (!isset($grouped[$type])) {
                $grouped[$type] = [];
            }

            $grouped[$type][] = [
                'external_key' => $comparison->external_key,
                'status' => $status,
                'resolution' => $comparison->resolution,
                'created_at' => $comparison->created_at?->toIso8601String(),
            ];

            $summary[$status]++;
        }

        return response()->json([
            'sync_run_id' => $run->id,
            'entity' => $run->entity,
            'summary' => $summary,
            'by_type' => $grouped,
            'pagination' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'has_more' => ($page * $perPage) < $total,
            ],
        ]);
    }

    /**
     * Get all comparison reports for entity
     */
    public function indexByEntity(Request $request, string $entity): JsonResponse
    {
        $limit = (int) ($request->query('limit', 50));
        $limit = min($limit, 500); // Max 500 per request

        $comparisons = SyncComparisonLog::query()
            ->where('entity', $entity)
            ->orderByDesc('created_at')
            ->limit($limit)
            ->get();

        $grouped = [];
        $types = ['missing_in_target', 'missing_in_source', 'timestamp_conflict'];

        foreach ($types as $type) {
            $grouped[$type] = $comparisons
                ->where('discrepancy_type', $type)
                ->map(fn ($c) => [
                    'external_key' => $c->external_key,
                    'sync_run_id' => $c->sync_run_id,
                    'status' => $c->status,
                    'resolution' => $c->resolution,
                    'created_at' => $c->created_at?->toIso8601String(),
                ])
                ->values();
        }

        return response()->json([
            'entity' => $entity,
            'total_records' => $comparisons->count(),
            'by_type' => $grouped,
        ]);
    }

    /**
     * Get detailed comparison for specific external key
     */
    public function show(string $entity, string $externalKey): JsonResponse
    {
        $comparisons = SyncComparisonLog::query()
            ->where('entity', $entity)
            ->where('external_key', $externalKey)
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        if ($comparisons->isEmpty()) {
            return response()->json(['message' => 'Comparison not found'], 404);
        }

        return response()->json([
            'entity' => $entity,
            'external_key' => $externalKey,
            'comparisons' => $comparisons->map(fn ($c) => [
                'sync_run_id' => $c->sync_run_id,
                'discrepancy_type' => $c->discrepancy_type,
                'status' => $c->status,
                'source_record' => $c->source_record,
                'target_record' => $c->target_record,
                'resolution' => $c->resolution,
                'created_at' => $c->created_at?->toIso8601String(),
            ]),
        ]);
    }
}
