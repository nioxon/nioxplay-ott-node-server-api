<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Campaign extends Model
{
    protected $guarded = [];

    protected $casts = [
        'skippable' => 'boolean',
        'is_sponsorship' => 'boolean',
        'placement_types' => 'array',
        'active_days' => 'array',
        'midroll_cue_points' => 'array',
        'target_content_types' => 'array',
        'target_genres' => 'array',
        'target_languages' => 'array',
        'target_content_ids' => 'array',
        'start_date' => 'datetime',
        'end_date' => 'datetime',
    ];

    public function creatives()
    {
        return $this->hasMany(Creative::class);
    }

    public function devices()
    {
        return $this->belongsToMany(Device::class);
    }

    public function adLogs()
    {
        return $this->hasMany(AdLog::class);
    }
}
