<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class GatewaySyncRun extends Model
{
    use HasFactory;

    protected $table = 'gateway_sync_runs';

    protected $fillable = [
        'run_id',
        'entity',
        'request_ip',
        'last_key_before',
        'last_key_after',
        'record_count',
        'limit_count',
        'checksum',
        'status',
        'error_message',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'finished_at' => 'datetime',
        ];
    }
}
