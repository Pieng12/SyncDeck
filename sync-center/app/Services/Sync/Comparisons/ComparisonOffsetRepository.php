<?php

namespace App\Services\Sync\Comparisons;

use App\Models\Sync\SyncComparisonOffset;
use Illuminate\Support\Carbon;

class ComparisonOffsetRepository
{
    public function get(string $entity): SyncComparisonOffset
    {
        return SyncComparisonOffset::query()->firstOrCreate(
            ['entity' => $entity],
            [
                'source_watermark' => null,
                'target_watermark' => null,
                'last_full_scan_at' => null,
                'last_run_id' => null,
            ],
        );
    }

    public function updateWatermarks(
        string $entity,
        ?Carbon $source,
        ?Carbon $target,
        ?int $runId,
        ?string $sourceChecksum = null,
        ?string $targetChecksum = null,
        bool $updateChecksums = false,
    ): void
    {
        $offset = $this->get($entity);

        $payload = [
            'source_watermark' => $source ?? $offset->source_watermark,
            'target_watermark' => $target ?? $offset->target_watermark,
            'last_run_id' => $runId ?? $offset->last_run_id,
        ];

        if ($updateChecksums) {
            $payload['source_checksum'] = $sourceChecksum;
            $payload['target_checksum'] = $targetChecksum;
        }

        $offset->fill($payload);
        $offset->save();
    }

    public function markFullScan(string $entity, ?int $runId): void
    {
        $offset = $this->get($entity);
        $offset->fill([
            'last_full_scan_at' => now(),
            'last_run_id' => $runId,
        ]);
        $offset->save();
    }
}
