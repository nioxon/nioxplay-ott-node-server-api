<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Movies extends Model
{
    protected $table = 'movie_videos';

    protected $garded = [];


	public $timestamps = false;
 
	 
	
	public static function getMoviesInfo($id,$field_name) 
    { 
    	$movie_info = Movies::where('status','1')->where('id',$id)->first();
		
		if($movie_info)
		{
			return  $movie_info->$field_name;
		}
		else
		{
			return  '';
		}
		
	}

	
}
