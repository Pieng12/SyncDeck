<?php

namespace App\Models\Sync;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SyncComparisonLog extends Model
{
    protected $fillable = [
        'sync_run_id',
        'entity',
        'discrepancy_type',
        'external_key',
        'source_record',
        'target_record',
        'resolution',
        'status',
    ];

    protected $casts = [
        'source_record' => 'array',
        'target_record' => 'array',
        'resolution' => 'array',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function syncRun(): BelongsTo
    {
        return $this->belongsTo(SyncRun::class);
    }
}
