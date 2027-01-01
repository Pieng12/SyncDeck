<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class GatewaySyncOffset extends Model
{
    use HasFactory;

    protected $table = 'gateway_sync_offsets';

    protected $fillable = [
        'entity',
        'last_key',
        'last_run_id',
    ];
}
