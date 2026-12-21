<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Slider extends Model
{
    protected $table = 'slider';

    protected $fillable = ['slider_title', 'slider_image', 'slider_image_mobile'];


	public $timestamps = false; 
	 
	 
}
