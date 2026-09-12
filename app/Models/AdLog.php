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
        'session_id',
        'ip_address',
        'mobile',
        'event',
        'played_at',
        'is_synced'
    ];

    protected $casts = [
        'played_at' => 'datetime',
        'is_synced' => 'boolean',
        'mobile' => 'boolean',
    ];
}
