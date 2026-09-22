<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AdLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'campaign_id',
        'creative_id',
        'content_id',
        'content_type',
        'device_id',
        'device_model',
        'seat_number',
        'session_id',
        'ip_address',
        'mobile',
        'user_id',
        'user_phone',
        'event',
        'placement_type',
        'pod_index',
        'total_pod_ads',
        'content_title',
        'bus_id',
        'watch_duration',
        'completed',
        'played_at',
        'is_synced'
    ];

    protected $casts = [
        'played_at' => 'datetime',
        'is_synced' => 'boolean',
        'completed' => 'boolean',
        'watch_duration' => 'integer',
    ];
}
