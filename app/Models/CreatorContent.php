<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CreatorContent extends Model
{
    protected $table = 'creator_contents';

    protected $fillable = [
        'id',
        'creator_id',
        'type',
        'rights_type',
        'title',
        'genre',
        'release_year',
        'age_rating',
        'duration',
        'monetization_model',
        'monetization_status',
        'visibility',
        'approval_status',
        'views',
        'watch_hours',
        'revenue',
        'company_revenue',
        'creator_share_percentage',
        'data_size_mb',
        'reward_coins',
        'ad_impressions',
        'cpm',
        'thumbnail',
        'video_url',
        'local_video_path',
        'local_thumbnail_path',
        'cast',
        'director',
        'synopsis',
        'tags',
        'layout_format',
        'sound_track',
        'published_at',
        'language',
        'admin_notes',
        'thumbnail_url',
        'poster_url',
        'trailer_url',
    ];

    protected $casts = [
        'monetization_status' => 'boolean',
        'tags' => 'array',
        'views' => 'integer',
        'watch_hours' => 'integer',
        'ad_impressions' => 'integer',
        'data_size_mb' => 'integer',
        'reward_coins' => 'integer',
        'revenue' => 'float',
        'company_revenue' => 'float',
        'creator_share_percentage' => 'float',
        'cpm' => 'float',
        'release_year' => 'integer',
        'published_at' => 'date',
    ];
}
