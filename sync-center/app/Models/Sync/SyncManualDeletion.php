<?php

namespace App\Models\Sync;

use Illuminate\Database\Eloquent\Model;

class SyncManualDeletion extends Model
{
    protected $fillable = [
        'entity',
        'external_key',
        'status',
        'deleted_at',
        'restored_at',
        'deleted_by',
        'sync_run_id',
    ];

    protected function casts(): array
    {
        return [
            'deleted_at' => 'datetime',
            'restored_at' => 'datetime',
        ];
    }
}

