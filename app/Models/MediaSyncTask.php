<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MediaSyncTask extends Model
{
    protected $table = 'media_sync_tasks';

    protected $fillable = [
        'batch_id',
        'category',
        'entity_type',
        'entity_id',
        'title',
        'source_url',
        'relative_path',
        'status',
        'priority',
        'attempts',
        'max_attempts',
        'bytes_downloaded',
        'total_bytes',
        'speed_bps',
        'progress_pct',
        'last_error',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'entity_id' => 'integer',
        'priority' => 'integer',
        'attempts' => 'integer',
        'max_attempts' => 'integer',
        'bytes_downloaded' => 'integer',
        'total_bytes' => 'integer',
        'speed_bps' => 'integer',
        'progress_pct' => 'integer',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
    ];
}
