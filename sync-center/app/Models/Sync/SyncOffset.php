<?php

namespace App\Models\Sync;

use Illuminate\Database\Eloquent\Model;

class SyncOffset extends Model
{
    protected $fillable = [
        'entity',
        'watermark',
        'last_run_id',
    ];

    protected function casts(): array
    {
        return [
            'watermark' => 'array',
        ];
    }
}
