<?php

namespace App\Services\Sync\Comparisons;

use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class DeltaComparisonPlanner
{
    public function resolveTimestampColumn(string $connectionName, string $table): ?string
    {
        $candidates = [
            'updated_at',
            'updated_on',
            'modified_at',
            'modified_on',
            'modified_date',
            'modification_date',
            'last_update',
            'last_updated_at',
            'created_at',
        ];

        foreach ($candidates as $column) {
            if (Schema::connection($connectionName)->hasColumn($table, $column)) {
                return $column;
            }
        }

        return null;
    }

    public function shouldForceFullScan(?string $timestampColumn): bool
    {
        return $timestampColumn === null;
    }
}
