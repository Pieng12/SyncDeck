<?php

namespace App\Services\Sync\State;

use App\Models\Sync\SyncOffset;

class SyncStateRepository
{
    public function getWatermark(string $entity): array
    {
        $offset = SyncOffset::query()->where('entity', $entity)->first();

        return $offset?->watermark ?? [];
    }

    public function updateWatermark(string $entity, array $watermark, int $runId): void
    {
        SyncOffset::query()->updateOrCreate(
            ['entity' => $entity],
            [
                'watermark' => $watermark,
                'last_run_id' => $runId,
            ],
        );
    }
}
