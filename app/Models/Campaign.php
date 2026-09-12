<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Campaign extends Model
{
    protected $guarded = [];

    public function creatives()
    {
        return $this->hasMany(Creative::class);
    }

    public function devices()
    {
        return $this->belongsToMany(Device::class);
    }
}
