<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class GatewaySyncEvent extends Model
{
    use HasFactory;

    protected $table = 'gateway_sync_events';

    protected $fillable = [
        'run_id',
        'entity',
        'event_type',
        'payload',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
        ];
    }
}
