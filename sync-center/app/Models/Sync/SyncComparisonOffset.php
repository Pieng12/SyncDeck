<?php

namespace App\Models\Sync;

use Illuminate\Database\Eloquent\Model;

class SyncComparisonOffset extends Model
{
    protected $fillable = [
        'entity',
        'source_watermark',
        'target_watermark',
        'source_checksum',
        'target_checksum',
        'last_full_scan_at',
        'last_run_id',
    ];

    protected $casts = [
        'source_watermark' => 'datetime',
        'target_watermark' => 'datetime',
        'last_full_scan_at' => 'datetime',
    ];
}
