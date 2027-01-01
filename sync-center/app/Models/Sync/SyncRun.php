<?php

namespace App\Models\Sync;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SyncRun extends Model
{
    protected $fillable = [
        'entity',
        'status',
        'force',
        'triggered_by',
        'started_at',
        'finished_at',
        'source_count',
        'upserted_count',
        'failed_count',
        'error_summary',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'force' => 'boolean',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'meta' => 'array',
        ];
    }

    public function failures(): HasMany
    {
        return $this->hasMany(SyncFailure::class);
    }

    public function recordLogs(): HasMany
    {
        return $this->hasMany(SyncRecordLog::class);
    }

    public function comparisons(): HasMany
    {
        return $this->hasMany(SyncComparisonLog::class);
    }
}
