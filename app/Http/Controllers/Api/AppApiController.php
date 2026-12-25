<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Auth;
use App\Models\ActorDirector;
use App\Models\User;
use App\Models\Slider;
use App\Models\Series;
use App\Models\Season; 
use App\Models\Episodes;
use App\Models\Movies;
use App\Models\HomeSections;

use App\Models\RecentlyWatched;
use App\Models\Settings;
use App\Models\Language;
use App\Models\Genres;
use App\Models\Watchlist;

use App\Models\UsersDeviceHistory;



use Carbon\Carbon;
use Illuminate\Http\Request;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

 
class AppApiController extends Controller
{

    protected function getcong($key)
    {
        $settings = Cache::remember('web_settings', 86400, function () {
            $obj = Settings::first();
            return $obj ? $obj->toArray() : null;
        });
        if ($settings) {
            $settingsObj = (object) $settings;
            return $settingsObj->$key ?? null;
        }
        return null;
    }

    public function index()
    {    
          $response[] = array('msg' => "API",'success'=>'1'); 
        
        return Response::json(array(            
            'Niox_Play_App' => $response,
            'status_code' => 200
        ));   
         
    }
    public function app_details(Request $request)
    {   
        if($request->has('user_id') && $request->input('user_id')!='')
        {
            $user_id=$request->input('user_id');        
            $user_info = User::getUserInfo($user_id);

           if(!empty($user_info))
           {
                if($user_info!='' AND $user_info->status==1)
                {
                    $user_status=true;
                }
                else
                {
                    $user_status=false;
                }

                //User ad enable/diable
                $user_ad_status=false;

            }
            else
            {
               $user_status=false; 

               $user_ad_status=false;
            }
        }
        else
        {
            $user_status=false;

            $user_ad_status=false;
        }
        

        $app_name='';
        $app_logo='';
        $app_version='1.0';
        $app_company='';
        $app_email='';
        $app_website='';
        $app_contact='';
        $app_about='';
        $app_privacy='';
        $app_terms='';

        $app_update_hide_show=0;
        $app_update_version_code='1';
        $app_update_desc='';
        $app_update_link='';
        $app_update_cancel_option=0;
        
        $web_settings = Settings::find('1') ?: new Settings();

        $menu_shows=$web_settings->menu_shows?"true":"false";
        $menu_movies=$web_settings->menu_movies?"true":"false";
        $menu_sports=$web_settings->menu_sports?"true":"false";
        $menu_livetv=$web_settings->menu_livetv?"true":"false";

        $app_package_name=env('BUYER_APP_PACKAGE_NAME')?env('BUYER_APP_PACKAGE_NAME'):"";

        $globalAdConfigRow = DB::table('ad_settings')->where('key', 'global_ad_config')->value('value');
        $globalAdConfig = $globalAdConfigRow ? json_decode($globalAdConfigRow, true) : null;
        $ad_on_off = DB::table('ad_settings')->where('key', 'ad_on_off')->value('value') ?: ($globalAdConfig['ads_global_enabled'] ?? true ? 'on' : 'off');

        $response[] = array(
            'app_package_name'=>$app_package_name,
            'app_name' => $app_name,
            'app_logo' => $app_logo,
            'app_version' => $app_version,
            'app_company' => $app_company,
            'app_email' => $app_email,
            'app_website' => $app_website,
            'app_contact' => $app_contact,
            'app_about' => $app_about,
            'app_privacy' => $app_privacy,
            'app_terms'=>$app_terms,
            'ads_list'=>[],
            'app_update_hide_show' => $app_update_hide_show,
            'app_update_version_code' => $app_update_version_code,
            'app_update_desc' => $app_update_desc,
            'app_update_link' => $app_update_link,
            'app_update_cancel_option' => $app_update_cancel_option,
            'menu_shows'=>$menu_shows,
            'menu_movies'=>$menu_movies,
            'menu_sports'=>$menu_sports,
            'menu_livetv'=>$menu_livetv,
            'ad_on_off'=>$ad_on_off,
            'ad_url'=>'',
            'global_ad_config'=>$globalAdConfig,
            'success'=>'1'
        );

        return Response::json(array(            
            'Niox_Play_App' => $response,
            'user_status' => $user_status,
            'user_ad_status' => $user_ad_status,
            'status_code' => 200
        )); 

    }

      
    public function postSignup(Request $request)
    { 
        $phone=$request->input('phone', '');
        $otp=$request->input('otp', '');
        $name=$request->input('name', '');
        $email=$request->input('email', '');

        if ($phone=='' || $otp=='') {
            $response[] = array('msg' => "Phone number and OTP are required",'success'=>'0'); 
            return Response::json(array(            
                'Niox_Play_App' => $response,
                'status_code' => 200
            ));
        }

        // Verify the OTP (using '123456' as a universal test OTP)
        if ($otp !== '1234') {
            $response[] = array('msg' => trans('words.invalid_otp') ?? "Invalid OTP", 'success' => '0');
            return Response::json(array('Niox_Play_App' => $response, 'status_code' => 200));
        }

        $cleanPhone = substr(preg_replace('/[^0-9]/', '', $phone), -10);
        $user = User::whereIn('phone', [$phone, $cleanPhone, '91' . $cleanPhone, '+91' . $cleanPhone])->first();
        $isNewUser = false;

        // Auto-register user if they don't exist
        if (!$user) {
            $isNewUser = true;
            $user = new User;
            $user->usertype = 'User';
            $user->name = $name ?: 'User_' . substr($cleanPhone, -4); 
            $user->phone = $cleanPhone ?: $phone;
            $user->email = $email ?: ($cleanPhone ?: preg_replace('/[^0-9]/', '', $phone)) . '@placeholder.com';         
            $user->password = bcrypt(Str::random(12)); 
            $user->status = 1;
           
            $user->save();
        }

        if ($user->status == '0' && $user->deleted_at != NULL) {
            $response[] = array('msg' => trans('words.account_delete_msg'),'success'=>'0');
            return Response::json(array('Niox_Play_App' => $response, 'status_code' => 200));
        } else if ($user->status == 0) {
            $response[] = array('msg' => trans('words.account_banned'),'success'=>'0');
            return Response::json(array('Niox_Play_App' => $response, 'status_code' => 200));
        }

        // Log the user in
        \Auth::login($user);

        // Create Sanctum Token for API-based frontends
        $token = $user->createToken('vue-app')->plainTextToken;

        // Session tracking for active devices
        $brand = $request->input('brand', '');
        $model = $request->input('model', '');
        $platform = $request->input('platform', '');
        $user_device_name = trim($brand.' '.$model.' '.$platform);

        $user_session_name = Session::getId();

        $ck_user_device_obj = UsersDeviceHistory::where('user_id', $user->id)
            ->where('user_session_name', $user_session_name)
            ->first();

        if ($ck_user_device_obj) {
            $ck_user_device_obj->user_device_name = $user_device_name;   
            $ck_user_device_obj->save();
        } else {
            $user_device_obj = new UsersDeviceHistory;
            $user_device_obj->user_id = $user->id;
            $user_device_obj->user_device_name = $user_device_name;   
            $user_device_obj->user_session_name = $user_session_name;   
            $user_device_obj->save();
        }

        $user_image = \URL::asset('images/user_icon.png');

        $response[] = array(
            'token' => $token,
            'user_session_name' => $user_session_name,
            'device_limit_reached' => false,
            'user_id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'user_image' => $user_image,
            'is_new_user' => $isNewUser,
            'msg' => 'Login successfully...',
            'success' => '1'
        );

        return Response::json(array(            
            'Niox_Play_App' => $response,
            'status_code' => 200
        ));
    }

    public function forgot_password(Request $request)
    {   
        $email = $request->input('email', '');
 
        $user = User::where('email', $email)->first();
 
        if(!$user)
        {
            $response[] = array('msg' => 'We can\'t find a user with that e-mail address.','success'=>'1');
        }
        else
        {   
             
            $token = Str::random(64);
  
            DB::table('password_resets')->insert([
                'email' => $email, 
                'token' => $token, 
                'created_at' => Carbon::now()
              ]);
    
            Mail::send('emails.forget_password', ['token' => $token], function($message) use($email){
                $message->to($email);
                $message->subject('Reset Password');
            });
     
           
           $response[] = array('msg' => 'We have e-mailed your password reset link!','success'=>'1');
 
        }

        return Response::json(array(            
            'Niox_Play_App' => $response,
            'status_code' => 200
        ));
    }

    public function profile(Request $request)
    {
        $user = $request->user();
        $user_id = $user->id;

                 
        $user_image=\URL::asset('images/user_icon.png');

        $current_plan='';
        $expires_on='';
        $last_invoice_date='';
        $last_invoice_plan='';
        $last_invoice_amount=''; 
        
        $transactions_response=array();
        

        $response[] = array('user_id' => $user_id,'name' => $user->name,'email' => $user->email,'user_image' => $user_image,'current_plan' => $current_plan,'expires_on' => $expires_on,'last_invoice_date' => $last_invoice_date,'last_invoice_plan' => $last_invoice_plan,'last_invoice_amount' => $last_invoice_amount,'transactions_list' => $transactions_response,'msg' => 'Dashboard','success'=>'1');


        return Response::json(array(            
            'Niox_Play_App' => $response,
            'status_code' => 200
        ));
    }
    
    public function profile_update(Request $request)
    { 
        $user = $request->user();
        $user_id = $user->id;

        $user->name = $request->input('name', '');          
        $user->email = $request->input('email', ''); 
        $user->phone = $request->input('phone', '');
         
        if($request->input('password'))
        {
            $user->password = bcrypt($request->input('password'));
        }         
       
        $user->save();


        $response[] = array('msg' => trans('words.successfully_updated'),'success'=>'1');
        return Response::json(array(            
            'Niox_Play_App' => $response,
            'status_code' => 200
        ));
    }

    public function logout(Request $request)
    {
        $user = $request->user();
        $user_id = $user->id;
 
        //Delete session file
        $user_session_name = $request->input('user_session_name');
        if($user_session_name) {
            \Session::getHandler()->destroy($user_session_name);
            UsersDeviceHistory::where('user_id',$user_id)->where('user_session_name',$user_session_name)->delete();
        }
        
        $user->currentAccessToken()->delete();

        $response[] = array('msg' => trans('words.logout'),'success'=>'1');
        
        return Response::json(array(            
            'Niox_Play_App' => $response,
            'status_code' => 200
        ));
    }


    public function home(Request $request)
    {   
         
        $slider= Slider::where('status',1)->whereRaw("find_in_set('Home',slider_display_on)")->orderby('id','DESC')->get();

        foreach($slider as $slider_data)
        { 
            $slider_desc = '';
            $slider_video = '';
            $slider_duration = '';
            $slider_seasons = '';

            if($slider_data->slider_type=="Movies")
            {               

               $movies_info = Movies::where('status',1)->where('id',$slider_data->slider_post_id)->first();

                if(!empty($movies_info))
                {
                    $lang_cat_id=$movies_info->movie_lang_id;
                    $video_access= $movies_info->video_access;
                    $slider_desc = $movies_info->video_description ?? '';
                    $slider_video = $movies_info->trailer_url ?? '';
                    $slider_duration = $movies_info->duration ?? '';
                }
                else
                {
                    $lang_cat_id='';
                    $video_access='';
                }
                
                $lang_cat_name =  Language::getLanguageInfo($lang_cat_id,'language_name');

            }
            else if($slider_data->slider_type=="Shows")
            {
                $series_info = Series::where('status',1)->where('id',$slider_data->slider_post_id)->first();

                if(!empty($series_info))
                {
                    $lang_cat_id=$series_info->series_lang_id;
                    $video_access= $series_info->series_access;
                    $slider_desc = $series_info->series_info ?? '';
                    
                    $first_season = DB::table('season')->where('series_id', $series_info->id)->where('status', 1)->first();
                    $slider_video = $first_season->trailer_url ?? '';
                    
                    $seasons_count = DB::table('season')->where('series_id', $series_info->id)->count();
                    $slider_seasons = $seasons_count > 0 ? ($seasons_count . ($seasons_count > 1 ? ' Seasons' : ' Season')) : '';
                }
                else
                {
                    $lang_cat_id='';
                    $video_access='';
                }
                
                $lang_cat_name =  Language::getLanguageInfo($lang_cat_id,'language_name');

            }
            else
            {
                $lang_cat_name ='';
                $video_access='';
            }

            $post_id=isset($slider_data->slider_post_id)?$slider_data->slider_post_id:'';

            $response['slider'][]=array(
                "slider_title"=>stripslashes($slider_data->slider_title),
                "slider_type"=>$slider_data->slider_type,
                "slider_post_id"=>$post_id,
                "slider_image"=>niox_media_url($slider_data->slider_image),
                "video_access"=>$video_access,
                "lang_cat_name"=>$lang_cat_name,
                "slider_desc"=>$slider_desc,
                "slider_video"=>$slider_video,
                "slider_duration"=>$slider_duration,
                "slider_seasons"=>$slider_seasons
            );
        }

        //Recently Watched
        if($request->has('user_id') && $request->input('user_id')!='')
        {   
            $current_user_id=$request->input('user_id');
            //exit;

            if($this->getcong('menu_movies')==0 AND $this->getcong('menu_shows')==0)
            {
                $recently_watched = RecentlyWatched::where('user_id',$current_user_id)->where('video_type','!=','Movies')->where('video_type','!=','Episodes')->orderby('id','DESC')->get();
            }
            else if($this->getcong('menu_movies')==0)
            {
                $recently_watched = RecentlyWatched::where('user_id',$current_user_id)->where('video_type','!=','Movies')->orderby('id','DESC')->get();
            }   
            else if($this->getcong('menu_shows')==0)
            {
                $recently_watched = RecentlyWatched::where('user_id',$current_user_id)->where('video_type','!=','Episodes')->orderby('id','DESC')->get();
            }
            else
            {
                $recently_watched = RecentlyWatched::where('user_id',$current_user_id)->orderby('id','DESC')->get();
            }             
             
            if(count($recently_watched) > 0)
            {  
                foreach($recently_watched as $watched_videos)
                {
                     
                    if($watched_videos->video_type=="Movies")
                    {
                        $watched_info = recently_watched_info($watched_videos->video_type,$watched_videos->video_id);
                        if(!$watched_info) continue;

                        $thumb_image=niox_media_url($watched_info->video_image);

                        $video_thumb_image=$thumb_image?$thumb_image:"";

                        $video_id=$watched_videos->video_id;
                        $video_type=$watched_videos->video_type;

                        $season_id= '';

                        $episode_id= '';
                    }
                    else if($watched_videos->video_type=="Episodes")
                    { 
                        $watched_info = recently_watched_info($watched_videos->video_type,$watched_videos->video_id);
                        $episode_info = Episodes::where('id',$watched_videos->video_id)->first();
                        if(!$watched_info || !$episode_info) continue;

                        $thumb_image= niox_media_url($watched_info->video_image);   

                        $video_thumb_image=$thumb_image?$thumb_image:"";

                        $video_id=$watched_info->episode_series_id;
                        $video_type="Shows";
                            
                        $season_id= $episode_info->episode_season_id;
                        $episode_id= $episode_info->id;

                        
                    }
                    else
                    {
                        $video_thumb_image="";

                        $video_id=$watched_videos->video_id;
                        $video_type=$watched_videos->video_type;

                        $season_id= '';

                        $episode_id= '';
                    }

                    $response['recently_watched'][] = array("video_id"=>$video_id,"video_type"=>$video_type,"season_id"=>$season_id,"episode_id"=>$episode_id,"video_thumb_image"=>$video_thumb_image);
                }
            }
            else
            {
                

                $response['recently_watched'] = array();
            }
        }
        else
        {
                $response['recently_watched'] = array();
        }

        $upcoming_movies = Movies::where('upcoming',1)->orderby('id','DESC')->get();
        $upcoming_series = Series::where('upcoming',1)->orderby('id','DESC')->get();

        //Upcoming Movies
        if($upcoming_movies->count() >0)
        {   
            if($this->getcong('menu_movies'))
            {
                foreach($upcoming_movies as $upcoming_m_data)
                {             
                        $movie_id= $upcoming_m_data->id;
                        $movie_title=  stripslashes($upcoming_m_data->video_title);
                        $movie_poster=  niox_media_url($upcoming_m_data->video_image_thumb);
                        $movie_duration= $upcoming_m_data->duration;
                        $movie_access= $upcoming_m_data->video_access;

                        $response['upcoming_movies'][]=array("movie_id"=>$movie_id,"movie_title"=>stripslashes($movie_title),"movie_poster"=>$movie_poster,"movie_duration"=>$movie_duration,"movie_access"=>$movie_access);               
                }
            }
            else
            {
                $response['upcoming_movies']=array();
            }
        }
        else
        {
            $response['upcoming_movies']=array();
        }

        //Upcoming Series
        if($upcoming_series->count() >0)
        {   
            if($this->getcong('menu_shows'))
            {
                foreach($upcoming_series as $upcoming_s_data)
                {             
                   
                    $show_id= $upcoming_s_data->id;
                    $show_title=  stripslashes($upcoming_s_data->series_name);
                    $show_poster=  niox_media_url($upcoming_s_data->series_poster);
                    $show_access= $upcoming_s_data->series_access;
                    
                    $response['upcoming_series'][]=array("show_id"=>$show_id,"show_title"=>stripslashes($show_title),"show_poster"=>$show_poster,"show_access"=>$show_access);               
                }
            }
            else
            {
                 $response['upcoming_series']=array();   
            }
        }
        else
        {
            $response['upcoming_series']=array();
        }


        $home_sections = HomeSections::where('status',1)->orderby('id')->get();
        $response['home_sections'] = [];

        foreach($home_sections as $sections_data)
        {   
            if($sections_data->post_type=="Movie")
            {
                foreach(array_filter(explode(",",(string)$sections_data->movie_ids)) as $movie_data)
                {
                    $movies_info = Movies::where('id',trim($movie_data))->first();

                    if($movies_info && $movies_info->status==1)
                    {
                        $video_id=$movies_info->id;
                        $video_type="Movie";
                        $video_title= $movies_info->video_title;
                        $video_access= $movies_info->video_access;
                        $video_image=niox_media_url($movies_info->video_image_thumb); 
                        $movie_duration= $movies_info->duration;

                    $home_content1[]= array("video_id"=>$video_id,"video_slug"=>$movies_info->video_slug,"video_type"=>$video_type,"video_title"=>stripslashes($video_title),"movie_duration"=>$movie_duration,"video_access"=>$video_access,"video_image"=>$video_image);     
                    }                        
                    
                }
                
                    $home_content1 = isset($home_content1)?$home_content1:array();
                 
                    $response['home_sections'][]=array("home_id"=>$sections_data->id,"home_title"=>$sections_data->section_name,"home_type"=>$sections_data->post_type,"home_content"=>$home_content1);

                    unset($home_content1);
               
            }  

            if($sections_data->post_type=="Shows")
            {
                foreach(array_filter(explode(",",(string)$sections_data->show_ids)) as $show_data)
                {
                    $series_info = Series::where('id',trim($show_data))->first();

                    if($series_info && $series_info->status==1)
                    {
                        $video_id=$series_info->id;
                        $video_type="Shows";
                        $video_title= $series_info->series_name;
                        $video_access= $series_info->series_access;
                        $video_image=niox_media_url($series_info->series_poster);

                        
                        $home_content2[]= array("video_id"=>$video_id,"video_slug"=>$series_info->series_slug,"video_type"=>$video_type,"video_title"=>stripslashes($video_title),"video_access"=>$video_access,"video_image"=>$video_image);
                    }
                 
                }

                $home_content2 = isset($home_content2)?$home_content2:array();

                $response['home_sections'][]=array("home_id"=>$sections_data->id,"home_title"=>$sections_data->section_name,"home_type"=>$sections_data->post_type,"home_content"=>$home_content2);

                unset($home_content2);
            }  
             
        }

 
        return Response::json(array(            
            'Niox_Play_App' => $response,
            'status_code' => 200
        ));
    }

    public function home_collections(Request $request)
    {
        $id = $request->input('id');

        $home_section = HomeSections::where('id',$id)->where('status',1)->first();
        $response = ['home_sections' => []];

        if($home_section && $home_section->post_type=="Movie")
        {
            foreach(array_filter(explode(",",(string)$home_section->movie_ids)) as $movie_data)
            {
                $movies_info = Movies::where('id',trim($movie_data))->first();

                if($movies_info && $movies_info->status==1)
                {
                    $video_id=$movies_info->id;
                    $video_type="Movie";
                    $video_title= $movies_info->video_title;
                    $video_access= $movies_info->video_access;
                    $video_image=niox_media_url($movies_info->video_image_thumb); 
                    $movie_duration= $movies_info->duration;

                    $home_content1[]= array("video_id"=>$video_id,"video_slug"=>$movies_info->video_slug,"video_type"=>$video_type,"video_title"=>stripslashes($video_title),"video_access"=>$video_access,"movie_duration"=>$movie_duration,"video_image"=>$video_image);
                }
                
            }

            $home_content1 = isset($home_content1)?$home_content1:array();

            $response['home_sections'][]=array("home_id"=>$home_section->id,"home_title"=>$home_section->section_name,"home_type"=>$home_section->post_type,"home_content"=>$home_content1);
        }

        if($home_section && $home_section->post_type=="Shows")
        {
            foreach(array_filter(explode(",",(string)$home_section->show_ids)) as $show_data)
            {
                $series_info = Series::where('id',trim($show_data))->first();

                if($series_info && $series_info->status==1)
                {
                    $video_id=$series_info->id;
                    $video_type="Shows";
                    $video_title= $series_info->series_name;
                    $video_access= $series_info->series_access;
                    $video_image=niox_media_url($series_info->series_poster);
                    

                    $home_content2[]= array("video_id"=>$video_id,"video_slug"=>$series_info->series_slug,"video_type"=>$video_type,"video_title"=>stripslashes($video_title),"video_access"=>$video_access,"video_image"=>$video_image);
                }
                
            }

            $home_content2 = isset($home_content2)?$home_content2:array();

            $response['home_sections'][]=array("home_id"=>$home_section->id,"home_title"=>$home_section->section_name,"home_type"=>$home_section->post_type,"home_content"=>$home_content2);
        }  

        return Response::json(array(            
            'Niox_Play_App' => $response,
            'status_code' => 200
        ));
    }

    public function languages()
    {   
        
        $lang_list = Cache::remember('api_languages', 86400, function() {
            return Language::where('status',1)->orderby('id')->get()->toArray();
        });

        $lang_list = array_map(fn($item) => (object) $item, $lang_list);

        foreach($lang_list as $lang_data)
        {
                $language_id= $lang_data->id;
                $language_name= stripslashes($lang_data->language_name);      
                $response[]=array("language_id"=>$language_id,"language_name"=>$language_name);   
        }    

        $response = isset($response) ? $response : array();

        return Response::json(array(            
            'Niox_Play_App' => $response,
            'status_code' => 200
        ));
    }

    public function genres()
    {   
        
        $genres_list = Cache::remember('api_genres', 86400, function() {
            return Genres::where('status',1)->orderby('id')->get()->toArray();
        });

        $genres_list = array_map(fn($item) => (object) $item, $genres_list);

        foreach($genres_list as $genres_data)
        {
                $genre_id= $genres_data->id;
                $genre_name= stripslashes($genres_data->genre_name);     
                $response[]=array("genre_id"=>$genre_id,"genre_name"=>$genre_name);   
        }    

        $response = isset($response) ? $response : array();

        return Response::json(array(            
            'Niox_Play_App' => $response,
            'status_code' => 200
        ));
    }
    
    public function shows_by_language(Request $request)
    {
            $series_lang_id = $request->input('lang_id');

            if($request->has('filter'))
            {
                $keyword = $request->input('filter');  

                if($keyword=='old')
                {
                    $series_list = Series::where('status',1)->where('upcoming',0)->where('series_lang_id',$series_lang_id)->orderBy('id','ASC')->paginate(12);
                    $series_list->appends(\Request::only('filter'))->links();
                }
                else if($keyword=='alpha')
                {
                    $series_list = Series::where('status',1)->where('upcoming',0)->where('series_lang_id',$series_lang_id)->orderBy('series_name','ASC')->paginate(12);
                    $series_list->appends(\Request::only('filter'))->links();
                }
                else if($keyword=='rand')
                {
                    $series_list = Series::where('status',1)->where('upcoming',0)->where('series_lang_id',$series_lang_id)->inRandomOrder()->paginate(12);
                    $series_list->appends(\Request::only('filter'))->links();
                }
                else
                {
                    $series_list = Series::where('status',1)->where('upcoming',0)->where('series_lang_id',$series_lang_id)->orderBy('id','DESC')->paginate(12);
                    $series_list->appends(\Request::only('filter'))->links();
                }
                
            }
            else
            {  
              $series_list = Series::where('status',1)->where('upcoming',0)->where('series_lang_id',$series_lang_id)->orderBy('id','DESC')->paginate(12);

            }


            $total_records=Series::where('status',1)->where('upcoming',0)->where('series_lang_id',$series_lang_id)->count();

           if($series_list->count()) 
           { 
                foreach($series_list as $series_data)
                {   
                        $show_id= $series_data->id;
                        $show_title=  stripslashes($series_data->series_name);
                        $show_poster=  niox_media_url($series_data->series_poster);
                        $show_access= $series_data->series_access;
                        
                        $response[]=array("show_id"=>$show_id,"show_title"=>$show_title,"show_poster"=>$show_poster,"show_access"=>$show_access);            
                }
           }
           else
           {
                $response=array();
           }

            return Response::json(array(            
                'Niox_Play_App' => $response,
                'total_records' => $total_records,
                'status_code' => 200
            ));
    }

    public function shows_by_genre(Request $request)
    {
            $series_genres_id = $request->input('genre_id');

            if($request->has('filter'))
            {
                $keyword = $request->input('filter');  
 
                if($keyword=='old')
                {
                    $series_list = Series::where('status',1)->where('upcoming',0)->whereRaw("find_in_set('$series_genres_id',series_genres)")->orderBy('id','ASC')->paginate(12);
                    $series_list->appends(\Request::only('filter'))->links();
                }
                else if($keyword=='alpha')
                {
                    $series_list = Series::where('status',1)->where('upcoming',0)->whereRaw("find_in_set('$series_genres_id',series_genres)")->orderBy('series_name','ASC')->paginate(12);
                    $series_list->appends(\Request::only('filter'))->links();
                }
                else if($keyword=='rand')
                {
                    $series_list = Series::where('status',1)->where('upcoming',0)->whereRaw("find_in_set('$series_genres_id',series_genres)")->where('upcoming',0)->inRandomOrder()->paginate(12);
                    $series_list->appends(\Request::only('filter'))->links();
                }
                else
                {
                    $series_list = Series::where('status',1)->where('upcoming',0)->whereRaw("find_in_set('$series_genres_id',series_genres)")->orderBy('id','DESC')->paginate(12);
                    $series_list->appends(\Request::only('filter'))->links();
                }
                
            }
            else
            {  
              $series_list = Series::where('status',1)->where('upcoming',0)->whereRaw("find_in_set('$series_genres_id',series_genres)")->orderBy('id','DESC')->paginate(12);

            }


            $total_records=Series::where('status',1)->where('upcoming',0)->whereRaw("find_in_set('$series_genres_id',series_genres)")->count();

           if($series_list->count()) 
           { 
                foreach($series_list as $series_data)
                {   
                        $show_id= $series_data->id;
                        $show_title=  stripslashes($series_data->series_name);
                        $show_poster=  niox_media_url($series_data->series_poster);
                        $show_access= $series_data->series_access;

                        $content_rating= $series_data->content_rating?$series_data->content_rating:'';
                        
                        $response[]=array("show_id"=>$show_id,"content_rating"=>$content_rating,"show_title"=>$show_title,"show_poster"=>$show_poster,"show_access"=>$show_access);            
                }
           }
           else
           {
                $response=array();
           }

            return Response::json(array(            
                'Niox_Play_App' => $response,
                'total_records' => $total_records,
                'status_code' => 200
            ));
    }

    public function shows(Request $request)
    {  
        $slider= Slider::where('status',1)->whereRaw("find_in_set('Shows',slider_display_on)")->orderby('id','DESC')->get();

        foreach($slider as $slider_data)
        { 
            $response['slider'][]=array("slider_title"=>stripslashes($slider_data->slider_title),"slider_type"=>$slider_data->slider_type,"slider_post_id"=>$slider_data->slider_post_id,"slider_image"=>niox_media_url($slider_data->slider_image));
        }

        if(isset($get_data['filter']))
        {
            $keyword = $get_data['filter'];  

            if($keyword=='old')
            {
                $series_list = Series::where('status',1)->where('upcoming',0)->orderBy('id','ASC')->paginate(12);
                $series_list->appends(\Request::only('filter'))->links();
            }
            else if($keyword=='alpha')
            {
                $series_list = Series::where('status',1)->where('upcoming',0)->orderBy('series_name','ASC')->paginate(12);
                $series_list->appends(\Request::only('filter'))->links();
            }
            else if($keyword=='rand')
            {
                $series_list = Series::where('status',1)->where('upcoming',0)->inRandomOrder()->paginate(12);
                $series_list->appends(\Request::only('filter'))->links();
            }
            else
            {
                $series_list = Series::where('status',1)->where('upcoming',0)->orderBy('id','DESC')->paginate(12);
                $series_list->appends(\Request::only('filter'))->links();
            }
            
        }
        else
        {  
          $series_list = Series::where('status','1')->where('upcoming',0)->orderBy('id','DESC')->paginate(12);

        }



        $total_records=Series::where('status','1')->where('upcoming',0)->count();

       if($series_list->count()) 
       { 
            foreach($series_list as $series_data)
            {   
                    $show_id= $series_data->id;
                    $show_title=  stripslashes($series_data->series_name);
                    $show_poster=  niox_media_url($series_data->series_poster);

                    $content_rating= $series_data->content_rating?$series_data->content_rating:'';

                    $show_access= $series_data->series_access;
                    
                    $response['shows'][]=array("show_id"=>$show_id,"show_slug"=>$series_data->series_slug,"series_access"=>$show_access,"content_rating"=>$content_rating,"show_title"=>$show_title,"show_poster"=>$show_poster);            
            }
       }
       else
       {
            $response=array();
       }

        return Response::json(array(            
            'Niox_Play_App' => $response,
            'total_records' => $total_records,
            'status_code' => 200
        ));
    }

    public function show_details(Request $request)
    {
        $series_id=$request->input('show_id');

        if (!is_numeric($series_id)) {
            $series = Series::where('series_slug', $series_id)->first();
            if ($series) {
                $series_id = $series->id;
            }
        }

        $series_info = Series::where('status',1)->where('id',$series_id)->first();

        $show_poster=  $series_info->series_poster?niox_media_url($series_info->series_poster):"";

        $show_lang=Language::getLanguageInfo($series_info->series_lang_id,'language_name');

        //Genres List
        $series_genres_ids= $series_info->series_genres;
        foreach(explode(',',$series_genres_ids) as $genres_ids)
        {   
            $genre_name= Genres::getGenresInfo($genres_ids,'genre_name');
            $genre_list[]=array('genre_id'=>$genres_ids,'genre_name'=>$genre_name);
        }

        $imdb_rating=$series_info->imdb_rating?$series_info->imdb_rating:"";

        $content_rating= $series_info->content_rating?$series_info->content_rating:'';

        $series_access= $series_info->series_access;

        //Actor List
        $series_actor_ids=  $series_info->actor_id;
        
        if(!is_null($series_actor_ids)>0)
        {
            foreach(explode(',',$series_actor_ids,6) as $actor_ids)
            {    
                $ad_info = ActorDirector::where('id',$actor_ids)->first(); 

                
                $ad_name= isset($ad_info->ad_name)?$ad_info->ad_name:'';
                $ad_image= isset($ad_info->ad_image)?$ad_info->ad_image:'';
                
                if($ad_image) 
                {
                    $ad_image_url= niox_media_url($ad_image);
                }                             
                else
                {
                    $ad_image_url= URL::to('admin_assets/images/placeholder.png');
                }
                    

                $actor_list[]=array('ad_id'=>$actor_ids,'ad_name'=>$ad_name,'ad_image'=>$ad_image_url);
            }
        }
        else
        {
            $actor_list=array();
        }

        //Director List
        $series_director_ids= $series_info->director_id;
        
        if(!is_null($series_director_ids)>0)
        {
            foreach(explode(',',$series_director_ids,6) as $director_ids)
            {   
                $ad_info = ActorDirector::where('id',$director_ids)->first(); 

                $ad_name= isset($ad_info->ad_name)?$ad_info->ad_name:'';
                $ad_image= isset($ad_info->ad_image)?$ad_info->ad_image:'';
 
                if($ad_image) 
                {
                    $ad_image_url= niox_media_url($ad_image);
                }                             
                else
                {
                    $ad_image_url= URL::to('admin_assets/images/placeholder.png');
                }
                    

                $director_list[]=array('ad_id'=>$director_ids,'ad_name'=>$ad_name,'ad_image'=>$ad_image_url);
            }
        }
        else
        {
            $director_list=array();
        }

        $upcoming= $series_info->upcoming?'true':'false';

        $response=array("show_id"=>$series_info->id,"show_slug"=>$series_info->series_slug,"series_access"=>$series_access,"upcoming"=>$upcoming,"content_rating"=>$content_rating,"show_name"=>stripslashes($series_info->series_name),"show_info"=>stripslashes($series_info->series_info),"imdb_rating"=>$imdb_rating,"show_poster"=>$show_poster,'show_lang'=>$show_lang,"genre_list"=>$genre_list,'actor_list'=>$actor_list,'director_list'=>$director_list); 

        //Season List
        $season_list = Season::where('status',1)->where('series_id',$series_id)->get();

       if($season_list->count()) 
       { 
            foreach($season_list as $season_data)
            {   
                    $season_id= $season_data->id;
                    $season_name=  stripslashes($season_data->season_name);
                    $season_poster=  niox_media_url($season_data->season_poster);
                    $season_trailer_url= $season_data->trailer_url;    


                    $response['season_list'][]=array("season_id"=>$season_id,"season_name"=>$season_name,"season_poster"=>$season_poster,"trailer_url"=>$season_trailer_url);            
            }
       }
       else
       {
            $response['season_list']=array();
       }


       //Related Shows 
       $series_list = Series::where('status','1')->where('id',"!=",$series_info->id)->where('series_lang_id',$series_info->series_lang_id)->orderBy('id','DESC')->take(5)->get();

       if($series_list->count()) 
       { 
            foreach($series_list as $series_data)
            {   
                    $show_id= $series_data->id;
                    $show_title=  stripslashes($series_data->series_name);
                    $show_poster=  niox_media_url($series_data->series_poster);
                    $content_rating= $series_data->content_rating?$series_data->content_rating:'';

                    $show_access= $series_data->series_access;
                    
                    $response['related_shows'][]=array("show_id"=>$show_id,"content_rating"=>$content_rating,"show_access"=>$show_access,"show_title"=>$show_title,"show_poster"=>$show_poster);            
            }
       }
       else
       {
            $response['related_shows']=array();
       }

        return Response::json(array(            
            'Niox_Play_App' => $response,             
            'status_code' => 200
        ));
    }

    public function seasons(Request $request)
    {
        $series_id=$request->input('show_id');

        if (!is_numeric($series_id)) {
            $series = Series::where('series_slug', $series_id)->first();
            if ($series) {
                $series_id = $series->id;
            }
        }

        $season_list = Season::where('status',1)->where('series_id',$series_id)->get();

        if($season_list->count()) 
       { 
            foreach($season_list as $season_data)
            {   
                    $season_id= $season_data->id;
                    $season_name=  stripslashes($season_data->season_name);
                    $season_poster=  niox_media_url($season_data->season_poster);
                    
                    $response[]=array("season_id"=>$season_id,"season_name"=>$season_name,"season_poster"=>$season_poster);            
            }
       }
       else
       {
            $response=array();
       }

        return Response::json(array(            
            'Niox_Play_App' => $response,             
            'status_code' => 200
        ));
    }

    public function episodes(Request $request)
    {
        $user_id=$request->input('user_id', '');

        $user_plan_status = $user_id != '' ? true : false;
        

        $season_id=$request->season_id;

        $season_info = Season::where('id',$season_id)->first();
        $season_trailer_url =$season_info->trailer_url?$season_info->trailer_url:'';

        $episode_list = Episodes::where('status',1)->where('episode_season_id',$season_id)->get();

       if($episode_list->count()) 
       { 
            foreach($episode_list as $episode_data)
            {       

                    $episode_slug= $episode_data->video_slug;
                     
                    $episode_id= $episode_data->id;
                    $episode_title=  stripslashes($episode_data->video_title);
                    $episode_image=  niox_media_url($episode_data->video_image);
                    $video_access=  $episode_data->video_access;
                    $description=  stripslashes($episode_data->video_description);
                    
                    $duration=  $episode_data->duration;
                    $release_date= isset($episode_data->release_date) ? date('M d Y',$episode_data->release_date) : '';

                    $video_type=  $episode_data->video_type;

                    $imdb_rating=$episode_data->imdb_rating?$episode_data->imdb_rating:"";

                    if($video_type=="Local")
                    {
                        $video_url=  $episode_data->video_url?niox_media_url($episode_data->video_url):"";
                    }
                    else
                    {
                        $video_url=  $episode_data->video_url?URL::to($episode_data->video_url):"";
                    }

                    $video_url_480=  $episode_data->video_url_480?URL::to($episode_data->video_url_480):'';
                    $video_url_720=  $episode_data->video_url_720?URL::to($episode_data->video_url_720):'';
                    $video_url_1080=  $episode_data->video_url_1080?URL::to($episode_data->video_url_1080):'';

                    $subtitle_language1=  $episode_data->subtitle_language1?$episode_data->subtitle_language1:'';
                    $subtitle_url1=  $episode_data->subtitle_url1?URL::to($episode_data->subtitle_url1):'';

                    $subtitle_language2=  $episode_data->subtitle_language2?$episode_data->subtitle_language2:'';
                    $subtitle_url2=  $episode_data->subtitle_url2?URL::to($episode_data->subtitle_url2):'';

                    $subtitle_language3=  $episode_data->subtitle_language3?$episode_data->subtitle_language3:'';
                    $subtitle_url3=  $episode_data->subtitle_url3?URL::to($episode_data->subtitle_url3):'';

                    $download_enable=  $episode_data->download_enable?'true':'false';
                    $download_url=  $episode_data->download_url?URL::to($episode_data->download_url):"";

                    $series_name= Series::getSeriesInfo($episode_data->episode_series_id,'series_name');
                    $season_name= Season::getSeasonInfo($episode_data->episode_season_id,'season_name');

                    $series_lang_id= Series::getSeriesInfo($episode_data->episode_series_id,'series_lang_id');

                    //Genres List
                    $series_genres_ids= Series::getSeriesInfo($episode_data->episode_series_id,'series_genres');
                    foreach(explode(',',$series_genres_ids) as $genres_ids)
                    {   
                        $genre_name= Genres::getGenresInfo($genres_ids,'genre_name');
                        $genre_list[]=$genre_name;
                    }

                    $language_name= Language::getLanguageInfo($series_lang_id,'language_name');

                    //Actor List
                    $series_actor_ids= Series::getSeriesInfo($episode_data->episode_series_id,'actor_id');
                    
                    if(!is_null($series_actor_ids)>0)
                    {
                        foreach(explode(',',$series_actor_ids) as $actor_ids)
                        {   
                            $ad_info = ActorDirector::where('id',$actor_ids)->first(); 

                            $ad_name= isset($ad_info->ad_name)?$ad_info->ad_name:'';
                            $ad_image= isset($ad_info->ad_image)?$ad_info->ad_image:'';
                            
                             if($ad_image) 
                             {
                                $ad_image_url= niox_media_url($ad_image);
                             }                             
                             else
                             {
                                $ad_image_url= URL::to('images/user_icon.png');
                             }
                                

                            $actor_list[]=array('ad_id'=>$actor_ids,'ad_name'=>$ad_name,'ad_image'=>$ad_image_url);
                        }
                    }
                    else
                    {
                        $actor_list=array();
                    }

                    //Director List
                    $series_director_ids= Series::getSeriesInfo($episode_data->episode_series_id,'director_id');
                    
                    if(!is_null($series_director_ids)>0)
                    {
                        foreach(explode(',',$series_director_ids) as $director_ids)
                        {   
                            $ad_info = ActorDirector::where('id',$director_ids)->first(); 

                           
                            $ad_name= isset($ad_info->ad_name)?$ad_info->ad_name:'';
                            $ad_image= isset($ad_info->ad_image)?$ad_info->ad_image:'';
                            
                             if($ad_image) 
                             {
                                $ad_image_url= niox_media_url($ad_image);
                             }                             
                             else
                             {
                                $ad_image_url= URL::to('images/user_icon.png');
                             }
                                

                            $director_list[]=array('ad_id'=>$director_ids,'ad_name'=>$ad_name,'ad_image'=>$ad_image_url);
                        }
                    }
                    else
                    {
                        $director_list=array();
                    }

                    $video_quality= $episode_data->video_quality?'true':'false';
                    $subtitle_on_off= $episode_data->subtitle_on_off?'true':'false';

                    $share_url= share_url_get('series',$episode_slug,$episode_id);

                    $series_content_rating= Series::getSeriesInfo($episode_data->episode_series_id,'content_rating');

                    $video_views= number_format_short($episode_data->views);

                    if($user_id!="")
                    {
                        if(check_watchlist($user_id,$episode_id,'Shows'))
                        {
                            $in_watchlist=true;
                        }
                        else
                        {
                            $in_watchlist=false;
                        }
                    }   
                    else
                    {
                        $in_watchlist=false;
                    }
                    
                    
                    $response[]=array("episode_id"=>$episode_id,"slug"=>$episode_slug,"episode_title"=>$episode_title,"episode_image"=>$episode_image,"video_access"=>$video_access,"description"=>$description,"duration"=>$duration,"release_date"=>$release_date,"imdb_rating"=>$imdb_rating,'video_type'=>$video_type,'video_url'=>$video_url,'video_url_480'=>$video_url_480,'video_url_720'=>$video_url_720,'video_url_1080'=>$video_url_1080,'lang_id'=>$series_lang_id,'language_name'=>$language_name,'genre_list'=>$genre_list,"series_name"=>stripslashes($series_name),"season_name"=>$season_name,"download_enable"=>$download_enable,"download_url"=>$download_url,'subtitle_language1'=>$subtitle_language1,'subtitle_url1'=>$subtitle_url1,'subtitle_language2'=>$subtitle_language2,'subtitle_url2'=>$subtitle_url2,'subtitle_language3'=>$subtitle_language3,'subtitle_url3'=>$subtitle_url3,'video_quality'=>$video_quality,'subtitle_on_off'=>$subtitle_on_off,'season_trailer_url'=>$season_trailer_url,'share_url'=>$share_url,'series_content_rating'=>$series_content_rating,'views'=>$video_views,'actor_list'=>$actor_list,'director_list'=>$director_list,'in_watchlist'=>$in_watchlist);     

                    unset($genre_list);       
            }
       }
       else
       {
            $response=array();
       }

       $total_records=Episodes::where('status',1)->where('episode_season_id',$season_id)->count();

        return Response::json(array(            
            'Niox_Play_App' => $response,            
            'user_plan_status' => $user_plan_status,
            'total_records' => $total_records,
            'status_code' => 200
        ));
    } 

    public function episodes_recently_watched(Request $request)
    {
        //Recently Watched
        if($request->has('user_id') && $request->input('user_id')!="")
        {
             $current_user_id=$request->input('user_id');
             $video_id=$request->input('episode_id');

             $recently_video_count = RecentlyWatched::where('video_type','Episodes')->where('user_id',$current_user_id)->where('video_id',$video_id)->count();

            if($recently_video_count <=0)
            {
                //Current user recently count
                $current_user_video_count = RecentlyWatched::where('user_id',$current_user_id)->count();

                if($current_user_video_count == 10)
                {   
                    DB::table("recently_watched")
                    ->where("user_id", "=", $current_user_id)
                    ->orderBy("id", "ASC")
                    ->take(1)
                    ->delete();

                    $video_recent_obj = new RecentlyWatched;
                    $video_recent_obj->video_type = 'Episodes';
                    $video_recent_obj->user_id = $current_user_id;
                    $video_recent_obj->video_id = $video_id;
                    $video_recent_obj->save();
                }
                else
                {
                    $video_recent_obj = new RecentlyWatched;
                    $video_recent_obj->video_type = 'Episodes';
                    $video_recent_obj->user_id = $current_user_id;
                    $video_recent_obj->video_id = $video_id;
                    $video_recent_obj->save();
                }
            } 

            $response=array('success'=>true);

        }
        else
        {
            $response=array('success'=>true);
        }

        //View Update
        if($request->has('episode_id')) {
            $v_id=$request->input('episode_id');
            $video_obj = Episodes::findOrFail($v_id);        
            $video_obj->increment('views');     
            $video_obj->save();
        }

        return Response::json(array(            
            'Niox_Play_App' => $response,
             'status_code' => 200
        ));

    }
 
    public function movies(Request $request)
    {   
        $slider= Slider::where('status',1)->whereRaw("find_in_set('Movies',slider_display_on)")->orderby('id','DESC')->get();

        foreach($slider as $slider_data)
        { 
            $response['slider'][]=array("slider_title"=>stripslashes($slider_data->slider_title),"slider_type"=>$slider_data->slider_type,"slider_post_id"=>$slider_data->slider_post_id,"slider_image"=>niox_media_url($slider_data->slider_image));
        }

        if(isset($get_data['filter']))
        {
            $keyword = $get_data['filter'];  

            if($keyword=='old')
            {
                $movies_list = Movies::where('status',1)->where('upcoming',0)->orderBy('id','ASC')->paginate(12);
                $movies_list->appends(\Request::only('filter'))->links();
            }
            else if($keyword=='alpha')
            {
                $movies_list = Movies::where('status',1)->where('upcoming',0)->orderBy('video_title','ASC')->paginate(12);
                $movies_list->appends(\Request::only('filter'))->links();
            }
            else if($keyword=='rand')
            {
                $movies_list = Movies::where('status',1)->where('upcoming',0)->inRandomOrder()->paginate(12);
                $movies_list->appends(\Request::only('filter'))->links();
            }
            else
            {
                $movies_list = Movies::where('status',1)->where('upcoming',0)->orderBy('id','DESC')->paginate(12);
                $movies_list->appends(\Request::only('filter'))->links();
            }
            
        }
        else
        {
            $movies_list = Movies::where('status',1)->where('upcoming',0)->orderBy('id','DESC')->paginate(12);   
        }

      $total_records=Movies::where('status','1')->where('upcoming',0)->count();

      if($movies_list->count()) 
       {
            foreach($movies_list  as $movie_data)
            {   
                  
                    $movie_id= $movie_data->id;
                    $movie_title= stripslashes($movie_data->video_title); 
                    $movie_poster= niox_media_url($movie_data->video_image_thumb);
                    $movie_duration= $movie_data->duration;
                    $movie_access= $movie_data->video_access;

                    $content_rating= $movie_data->content_rating?$movie_data->content_rating:'';


                    $response['movies'][]=array("movie_id"=>$movie_id,"video_slug"=>$movie_data->video_slug,"content_rating"=>$content_rating,"movie_title"=>$movie_title,"movie_poster"=>$movie_poster,"movie_duration"=>$movie_duration,"movie_access"=>$movie_access);
                   
            }
        }
        else
        {
            $response=array();
        }

        return Response::json(array(            
            'Niox_Play_App' => $response,
            'total_records' => $total_records,
            'status_code' => 200
        ));
    }

    public function movies_by_language(Request $request)
    {
        $movie_lang_id = $request->input('lang_id');

        if($request->has('filter'))
        {
            $keyword = $request->input('filter');  

            if($keyword=='old')
            {
                $movies_list = Movies::where('status',1)->where('upcoming',0)->where('movie_lang_id',$movie_lang_id)->orderBy('id','ASC')->paginate(12);
                $movies_list->appends(\Request::only('filter'))->links();
            }
            else if($keyword=='alpha')
            {
                $movies_list = Movies::where('status',1)->where('upcoming',0)->where('movie_lang_id',$movie_lang_id)->orderBy('video_title','ASC')->paginate(12);
                $movies_list->appends(\Request::only('filter'))->links();
            }
            else if($keyword=='rand')
            {
                $movies_list = Movies::where('status',1)->where('upcoming',0)->where('movie_lang_id',$movie_lang_id)->inRandomOrder()->paginate(12);
                $movies_list->appends(\Request::only('filter'))->links();
            }
            else
            {
                $movies_list = Movies::where('status',1)->where('upcoming',0)->where('movie_lang_id',$movie_lang_id)->orderBy('id','DESC')->paginate(12);
                $movies_list->appends(\Request::only('filter'))->links();
            }
            
        }
        else
        {
            $movies_list = Movies::where('status',1)->where('upcoming',0)->where('movie_lang_id',$movie_lang_id)->orderBy('id','DESC')->paginate(12);   
        }

      $total_records=Movies::where('status','1')->where('upcoming',0)->where('movie_lang_id',$movie_lang_id)->count();

      if($movies_list->count()) 
       {
            foreach($movies_list  as $movie_data)
            {   
                  
                    $movie_id= $movie_data->id;
                    $movie_title= stripslashes($movie_data->video_title); 
                    $movie_poster= niox_media_url($movie_data->video_image_thumb);
                    $movie_duration= $movie_data->duration;
                    $movie_access= $movie_data->video_access;

                    $content_rating= $movie_data->content_rating?$movie_data->content_rating:'';

                    $response[]=array("movie_id"=>$movie_id,"content_rating"=>$content_rating,"movie_title"=>$movie_title,"movie_poster"=>$movie_poster,"movie_duration"=>$movie_duration,"movie_access"=>$movie_access);
                   
            }
        }
        else
        {
            $response=array();
        }

        return Response::json(array(            
            'Niox_Play_App' => $response,
            'total_records' => $total_records,
            'status_code' => 200
        ));

    }

    public function movies_by_genre(Request $request)
    {
        $movie_genre_id = $request->input('genre_id');

        if($request->has('filter'))
        {
            $keyword = $request->input('filter');  

            if($keyword=='old')
            {
                $movies_list = Movies::where('status',1)->where('upcoming',0)->whereRaw("find_in_set('$movie_genre_id',movie_genre_id)")->orderBy('id','ASC')->paginate(12);
                $movies_list->appends(\Request::only('filter'))->links();
            }
            else if($keyword=='alpha')
            {
                $movies_list = Movies::where('status',1)->where('upcoming',0)->whereRaw("find_in_set('$movie_genre_id',movie_genre_id)")->orderBy('video_title','ASC')->paginate(12);
                $movies_list->appends(\Request::only('filter'))->links();
            }
            else if($keyword=='rand')
            {
                $movies_list = Movies::where('status',1)->where('upcoming',0)->whereRaw("find_in_set('$movie_genre_id',movie_genre_id)")->inRandomOrder()->paginate(12);
                $movies_list->appends(\Request::only('filter'))->links();
            }
            else
            {
                $movies_list = Movies::where('status',1)->where('upcoming',0)->whereRaw("find_in_set('$movie_genre_id',movie_genre_id)")->orderBy('id','DESC')->paginate(12);
                $movies_list->appends(\Request::only('filter'))->links();
            }
            
        }
        else
        {
            $movies_list = Movies::where('status',1)->where('upcoming',0)->whereRaw("find_in_set('$movie_genre_id',movie_genre_id)")->orderBy('id','DESC')->paginate(12);
        }

       $total_records=Movies::where('status','1')->where('upcoming',0)->whereRaw("find_in_set('$movie_genre_id',movie_genre_id)")->count();

      if($movies_list->count()) 
       {
            foreach($movies_list  as $movie_data)
            {   
                  
                    $movie_id= $movie_data->id;
                    $movie_title= stripslashes($movie_data->video_title); 
                    $movie_poster= niox_media_url($movie_data->video_image_thumb);
                    $movie_duration= $movie_data->duration;
                    $movie_access= $movie_data->video_access;

                    $content_rating= $movie_data->content_rating?$movie_data->content_rating:'';

                    $response[]=array("movie_id"=>$movie_id,"content_rating"=>$content_rating,"movie_title"=>$movie_title,"movie_poster"=>$movie_poster,"movie_duration"=>$movie_duration,"movie_access"=>$movie_access);
                   
            }
        }
        else
        {
            $response=array();
        }

        return Response::json(array(            
            'Niox_Play_App' => $response,
            'total_records' => $total_records,
            'status_code' => 200
        ));

    }

    public function movies_details(Request $request)
    {
        $user_id=$request->input('user_id', '');

        $user_plan_status = $user_id != '' ? true : false;
 

        $movie_id=$request->movie_id;

        if(is_null($movie_id)){
            return Response::json(array( ['Movie Not Found' => 'Movie Not Found']));
        }

        if (!is_numeric($movie_id)) {
            $movies_find = Movies::where('video_slug', $movie_id)->first();
            if ($movies_find) {
                $movie_id = $movies_find->id;
            }
        }

        //$get_data['movie_id'];
        $movies_info = Movies::where('id',$movie_id)->first();  
        
        $movie_slug= $movies_info->video_slug;

        $movie_id= $movies_info->id;
        $movie_title=  stripslashes($movies_info->video_title);
        $movie_image=  niox_media_url($movies_info->video_image);
        $movie_access=  $movies_info->video_access;
        $description=  stripslashes($movies_info->video_description);
        
        $duration=  $movies_info->duration;
        $release_date= isset($movies_info->release_date) ? date('M d Y',$movies_info->release_date) : '';

        $imdb_rating=$movies_info->imdb_rating?$movies_info->imdb_rating:"";

        $video_type=  $movies_info->video_type;
        
        if($video_type=="Local")
        {
            
            $video_url=  $movies_info->video_url?niox_media_url($movies_info->video_url):"";
        }
        else
        {
            $video_url=  $movies_info->video_url?URL::to($movies_info->video_url):"";
        }
        
        $video_url_480=  $movies_info->video_url_480?URL::to($movies_info->video_url_480):'';
        $video_url_720=  $movies_info->video_url_720?URL::to($movies_info->video_url_720):'';
        $video_url_1080=  $movies_info->video_url_1080?URL::to($movies_info->video_url_1080):'';

        $subtitle_language1=  $movies_info->subtitle_language1?$movies_info->subtitle_language1:'';
        $subtitle_url1=  $movies_info->subtitle_url1?URL::to($movies_info->subtitle_url1):'';

        $subtitle_language2=  $movies_info->subtitle_language2?$movies_info->subtitle_language2:'';
        $subtitle_url2=  $movies_info->subtitle_url2?URL::to($movies_info->subtitle_url2):'';

        $subtitle_language3=  $movies_info->subtitle_language3?$movies_info->subtitle_language3:'';
        $subtitle_url3=  $movies_info->subtitle_url3?URL::to($movies_info->subtitle_url3):'';

        $download_enable=  $movies_info->download_enable?'true':'false';
        $download_url=  $movies_info->download_url?URL::to($movies_info->download_url):"";

        $movie_lang_id= $movies_info->movie_lang_id;
         
        //Genres List
        $movies_genres_ids= $movies_info->movie_genre_id;
        foreach(explode(',',$movies_genres_ids) as $genres_ids)
        {   
            $genre_name= Genres::getGenresInfo($genres_ids,'genre_name');
            $genre_list[]=array('genre_id'=>$genres_ids,'genre_name'=>$genre_name);
        }

        $language_name= Language::getLanguageInfo($movie_lang_id,'language_name');

        //Actor List         
        if(!is_null($movies_info->actor_id)>0)
        {
            foreach(explode(',',$movies_info->actor_id) as $actor_ids)
            {   
                $ad_info = ActorDirector::where('id',$actor_ids)->first(); 
 

                $ad_name= isset($ad_info->ad_name)?$ad_info->ad_name:'';
                $ad_image= isset($ad_info->ad_image)?$ad_info->ad_image:'';
                
                if($ad_image) 
                {
                    $ad_image_url= niox_media_url($ad_image);
                }                             
                else
                {
                    $ad_image_url= URL::to('admin_assets/images/placeholder.png');
                }
                    

                $actor_list[]=array('ad_id'=>$actor_ids,'ad_name'=>$ad_name,'ad_image'=>$ad_image_url);
            }
        }
        else
        {
            $actor_list=array();
        }

        //Director List       
        
        if(!is_null($movies_info->director_id)>0)
        {
            foreach(explode(',',$movies_info->director_id) as $director_ids)
            {   
                $ad_info = ActorDirector::where('id',$director_ids)->first(); 

                $ad_name= isset($ad_info->ad_name)?$ad_info->ad_name:'';
                $ad_image= isset($ad_info->ad_image)?$ad_info->ad_image:'';
                
                if($ad_image) 
                {
                    $ad_image_url= niox_media_url($ad_image);
                }                             
                else
                {
                    $ad_image_url= URL::to('admin_assets/images/placeholder.png');
                }
                    

                $director_list[]=array('ad_id'=>$director_ids,'ad_name'=>$ad_name,'ad_image'=>$ad_image_url);
            }
        }
        else
        {
            $director_list=array();
        }

        $video_quality= $movies_info->video_quality?'true':'false';
        $subtitle_on_off= $movies_info->subtitle_on_off?'true':'false';

        $movies_trailer_url =$movies_info->trailer_url?$movies_info->trailer_url:'';

        $content_rating= $movies_info->content_rating?$movies_info->content_rating:'';

        $share_url= share_url_get('movies',$movie_slug,$movie_id);

        $video_views= number_format_short($movies_info->views);

        if($user_id!="")
        {
            if(check_watchlist($user_id,$movie_id,'Movies'))
            {
                $in_watchlist=true;
            }
            else
            {
                $in_watchlist=false;
            }
        }   
        else
        {
            $in_watchlist=false;
        }

        $upcoming= $movies_info->upcoming?'true':'false';
        
        $response=array("movie_id"=>$movie_id,"content_rating"=>$content_rating,"movie_title"=>$movie_title,"video_slug"=>$movies_info->video_slug,"movie_image"=>$movie_image,"movie_access"=>$movie_access,"description"=>$description,"movie_duration"=>$duration,"release_date"=>$release_date,"imdb_rating"=>$imdb_rating,"video_type"=>$video_type,"video_url"=>$video_url,'video_url_480'=>$video_url_480,'video_url_720'=>$video_url_720,'video_url_1080'=>$video_url_1080,"download_enable"=>$download_enable,"download_url"=>$download_url,'lang_id'=>$movie_lang_id,'language_name'=>$language_name,'genre_list'=>$genre_list,'subtitle_language1'=>$subtitle_language1,'subtitle_url1'=>$subtitle_url1,'subtitle_language2'=>$subtitle_language2,'subtitle_url2'=>$subtitle_url2,'subtitle_language3'=>$subtitle_language3,'subtitle_url3'=>$subtitle_url3,'video_quality'=>$video_quality,'subtitle_on_off'=>$subtitle_on_off,'movies_trailer_url'=>$movies_trailer_url,'share_url'=>$share_url,'views'=>$video_views,'actor_list'=>$actor_list,'director_list'=>$director_list,'in_watchlist'=>$in_watchlist,'upcoming'=>$upcoming);    

         

        //Related Movies List
        $related_movies_list = Movies::where('status',1)->where('id','!=',$movie_id)->where('movie_lang_id',$movies_info->movie_lang_id)->orderBy('id','DESC')->get();     

        if($related_movies_list->count()) 
           { 
                foreach($related_movies_list as $related_movies_data)
                {   
                    $r_movie_id= $related_movies_data->id;
                    $r_movie_title=  stripslashes($related_movies_data->video_title);
                    $r_movie_poster=  niox_media_url($related_movies_data->video_image_thumb);
                    $r_movie_access=  $related_movies_data->video_access;
                    $r_duration=  $related_movies_data->duration;

                    $r_content_rating= $related_movies_data->content_rating?$related_movies_data->content_rating:'';

                    $response['related_movies'][]=array("movie_id"=>$r_movie_id,"video_slug"=>$related_movies_data->video_slug,"content_rating"=>$r_content_rating,"movie_title"=>$r_movie_title,"movie_poster"=>$r_movie_poster,"movie_duration"=>$r_duration,"movie_access"=>$r_movie_access);            
                }
           }
           else
           {
                   $response['related_movies']=array();
           }
        
        //Recently Watched
        if($request->has('user_id') && $request->input('user_id')!="")
        {
             $current_user_id=$request->input('user_id');
             $video_id=$movies_info->id;

             $recently_video_count = RecentlyWatched::where('video_type','Movies')->where('user_id',$current_user_id)->where('video_id',$video_id)->count();

            if($recently_video_count <=0)
            {
                //Current user recently count
                $current_user_video_count = RecentlyWatched::where('user_id',$current_user_id)->count();

                if($current_user_video_count == 10)
                {   
                    DB::table("recently_watched")
                    ->where("user_id", "=", $current_user_id)
                    ->orderBy("id", "ASC")
                    ->take(1)
                    ->delete();

                    $video_recent_obj = new RecentlyWatched;
                    $video_recent_obj->video_type = 'Movies';
                    $video_recent_obj->user_id = $current_user_id;
                    $video_recent_obj->video_id = $video_id;
                    $video_recent_obj->save();
                }
                else
                {
                    $video_recent_obj = new RecentlyWatched;
                    $video_recent_obj->video_type = 'Movies';
                    $video_recent_obj->user_id = $current_user_id;
                    $video_recent_obj->video_id = $video_id;
                    $video_recent_obj->save();
                }
            } 

        }

        //View Update
        $v_id=$movies_info->id;
        $video_obj = Movies::findOrFail($v_id);        
        $video_obj->increment('views');     
        $video_obj->save();

        return Response::json(array(            
            'Niox_Play_App' => $response,
            'user_plan_status'=>$user_plan_status,
            'status_code' => 200
        ));
    }

    public function search(Request $request)
    {
        $keyword = $request->input('search_text', '');  
        
        //Movie Data
        $movies_list = Movies::where('status',1)->where('upcoming',0)->where("video_title", "LIKE","%$keyword%")->orderBy('video_title')->get();

           if($movies_list->count()) 
           {    
                if($this->getcong('menu_movies'))
                {
                    foreach($movies_list  as $movie_data)
                    {   
                          
                            $movie_id= $movie_data->id;
                            $movie_title= stripslashes($movie_data->video_title); 
                            $movie_poster= niox_media_url($movie_data->video_image_thumb);
                            $movie_duration= $movie_data->duration;
                            $movie_access= $movie_data->video_access;

                            $response['movies'][]=array("movie_id"=>$movie_id,"video_slug"=>$movie_data->video_slug,"movie_title"=>$movie_title,"movie_poster"=>$movie_poster,"movie_duration"=>$movie_duration,"movie_access"=>$movie_access);
                           
                    }
                }
                else
                {
                    $response['movies']=array();
                }
            }
            else
            {
                $response['movies']=array();
            }

        //Movie End

        //Show Start
        $series_list = Series::where('status',1)->where('upcoming',0)->where("series_name", "LIKE","%$keyword%")->orderBy('series_name')->get();

           if($series_list->count()) 
           {    
                if($this->getcong('menu_shows'))
                {

                    foreach($series_list as $series_data)
                    {   
                            $show_id= $series_data->id;
                            $show_title=  stripslashes($series_data->series_name);
                            $show_poster=  niox_media_url($series_data->series_poster);
                            $show_access= $series_data->series_access;
                            
                            $response['shows'][]=array("show_id"=>$show_id,"show_slug"=>$series_data->series_slug,"show_title"=>$show_title,"show_poster"=>$show_poster,"show_access"=>$show_access);            
                    }
                }
                else
                {
                    $response['shows']=array();
                }
           }
           else
           {
                $response['shows']=array();
           }
        //Show End

        return Response::json(array(            
            'Niox_Play_App' => $response,
             'status_code' => 200
        ));
    }

    public function my_watchlist(Request $request)
    {
            $user_id = $request->user()->id;


            if($this->getcong('menu_movies')==0 AND $this->getcong('menu_shows')==0)
        {            
            $my_watchlist = Watchlist::where('user_id',$user_id)->where('post_type','!=','Movies')->where('post_type','!=','Shows')->orderby('id','DESC')->get();
        }
        else if($this->getcong('menu_movies')==0)
        {
            $my_watchlist = Watchlist::where('user_id',$user_id)->where('post_type','!=','Movies')->orderby('id','DESC')->get();
        }   
        else if($this->getcong('menu_shows')==0)
        {             
            $my_watchlist = Watchlist::where('user_id',$user_id)->where('post_type','!=','Shows')->orderby('id','DESC')->get();
        }
        else
        {
            $my_watchlist = Watchlist::where('user_id',$user_id)->orderby('id','DESC')->get();
        }


           if($my_watchlist->count()) 
           {
                foreach($my_watchlist  as $watchlist_data)
                {   
                      
                        $id= $watchlist_data->id;                        
                        $post_type= $watchlist_data->post_type;
                        
                        
                        if($watchlist_data->post_type=="Movies")
                        {
                            $post_id= $watchlist_data->post_id;

                            $movies_info = Movies::where('id',$post_id)->first();
                            $movies_slug = $movies_info ? $movies_info->video_slug : '';

                            $post_title= stripslashes($movies_info->video_title);

                            $post_image= niox_media_url($movies_info->video_image); 

                            $video_thumb_image=$post_image?$post_image:"";

                            $season_id= '';

                            $episode_id= '';
                            $response[]=array("id"=>$id,"post_id"=>$post_id,"season_id"=>$season_id,"episode_id"=>$episode_id,"post_type"=>$post_type,"post_title"=>$post_title,"post_image"=>$video_thumb_image,"video_slug"=>$movies_slug);
                        }

                        if($watchlist_data->post_type=="Shows")
                        {
                            $post_id1= $watchlist_data->post_id;
 
                            $episode_info = Episodes::where('id',$post_id1)->first();
                            
                            $post_id= $episode_info->episode_series_id;
                            $season_id= $episode_info->episode_season_id;
                            $episode_id= $episode_info->id;

                            $post_title= stripslashes($episode_info->video_title);

                            $post_image= niox_media_url($episode_info->video_image); 

                            $video_thumb_image=$post_image?$post_image:"";
                            $series_slug = Series::getSeriesInfo($post_id, 'series_slug');
                            $response[]=array("id"=>$id,"post_id"=>$post_id,"season_id"=>$season_id,"episode_id"=>$episode_id,"post_type"=>$post_type,"post_title"=>$post_title,"post_image"=>$video_thumb_image,"video_slug"=>$episode_info->video_slug,"series_slug"=>$series_slug);
                        }
                       
                }
            }
            else
            {
                $response=array();
            }


            return Response::json(array(            
            'Niox_Play_App' => $response,
             'status_code' => 200
        ));
    }

    public function watchlist_add(Request $request)
    {
        $user_id = $request->user()->id;
        $post_id = $request->input('post_id'); 
        $post_type = $request->input('post_type'); 

        $watch_obj = new Watchlist;

        $watch_obj->user_id = $user_id;
        $watch_obj->post_id = $post_id;
        $watch_obj->post_type = $post_type;
        $watch_obj->save(); 

        \Session::flash('flash_message', );

        $response[]=array("msg"=>trans('words.add_watchlist_msg'),'success'=>'1');

        return Response::json(array(            
            'Niox_Play_App' => $response,
             'status_code' => 200
        ));
    }

    public function watchlist_remove(Request $request)
    {       
            $user_id = $request->user()->id;
            $post_id = $request->input('post_id'); 
            $post_type = $request->input('post_type');

            $watch_obj = Watchlist::where('user_id', $user_id)->where('post_id', $post_id)->where('post_type', $post_type)->delete();

 
            $response[]= array("msg"=>trans('words.remove_watchlist_msg'),'success'=>'1');


            return Response::json(array(            
            'Niox_Play_App' => $response,
             'status_code' => 200
        ));
    }


    public function actor_details(Request $request)
    {
        $a_id = $request->input('a_id');

        $ad_info = ActorDirector::where('id',$a_id)->first();   

        $ad_id= $ad_info->id;
        $ad_name= $ad_info->ad_name;
        $ad_place_of_birth= $ad_info->ad_place_of_birth;
        $ad_birthdate= $ad_info->ad_birthdate?date('d F Y',$ad_info->ad_birthdate):'';
        $ad_bio= stripslashes($ad_info->ad_bio);
        $ad_image= $ad_info->ad_image;
        
         if($ad_image) 
         {
            $ad_image_url= niox_media_url($ad_image);
         }                             
         else
         {
            $ad_image_url= URL::to('images/user_icon.png');
         }
                       
       
       $response=array('ad_id'=>$ad_id,'ad_name'=>$ad_name,'ad_place_of_birth'=>$ad_place_of_birth,'ad_birthdate'=>$ad_birthdate,'ad_bio'=>$ad_bio,'ad_image'=>$ad_image_url);

       $actor_id = $ad_id;

       $movies_list = Movies::where('status',1)->where('upcoming',0)->whereRaw("find_in_set('$actor_id',actor_id)")->orderBy('id','DESC')->get();

       $series_list = Series::where('status',1)->where('upcoming',0)->whereRaw("find_in_set('$actor_id',actor_id)")->orderBy('id','DESC')->get(); 

       //Movies
       if($movies_list->count()) 
       {    
            if($this->getcong('menu_movies'))
            {
                foreach($movies_list as $related_movies_data)
                {   
                    $r_movie_id= $related_movies_data->id;
                    $r_movie_title=  stripslashes($related_movies_data->video_title);
                    $r_movie_poster=  niox_media_url($related_movies_data->video_image_thumb);
                    $r_movie_access=  $related_movies_data->video_access;
                    $r_duration=  $related_movies_data->duration;

                    $r_content_rating= $related_movies_data->content_rating?$related_movies_data->content_rating:'';

                    $response['movies'][]=array("movie_id"=>$r_movie_id,"content_rating"=>$r_content_rating,"movie_title"=>$r_movie_title,"movie_poster"=>$r_movie_poster,"movie_duration"=>$r_duration,"movie_access"=>$r_movie_access);            
                }
            }
            else
            {
                $response['movies']=array();
            }
       }
       else
       {
               $response['movies']=array();
       }

       //Series
       if($series_list->count()) 
       {    
            if($this->getcong('menu_shows'))
            {
                foreach($series_list as $series_data)
                {   
                        $show_id= $series_data->id;
                        $show_title=  stripslashes($series_data->series_name);
                        $show_poster=  niox_media_url($series_data->series_poster);
                        $content_rating= $series_data->content_rating?$series_data->content_rating:'';
                        $show_access= $series_data->series_access;
                        
                        $response['shows'][]=array("show_id"=>$show_id,"content_rating"=>$content_rating,"show_title"=>$show_title,"show_poster"=>$show_poster,"show_access"=>$show_access);            
                }
            }
            else
            {
                 $response['shows']=array();   
            }
       }
       else
       {
            $response['shows']=array();
       }


       return Response::json(array(            
            'Niox_Play_App' => $response,
            'status_code' => 200
             ));

    }

    public function director_details(Request $request)
    {
       $d_id = $request->input('d_id');

        $ad_info = ActorDirector::where('id',$d_id)->first();   

        $ad_id= $ad_info->id;
        $ad_name= $ad_info->ad_name;
        $ad_place_of_birth= $ad_info->ad_place_of_birth;
        $ad_birthdate= $ad_info->ad_birthdate?date('d F Y',$ad_info->ad_birthdate):'';
        $ad_bio= stripslashes($ad_info->ad_bio);
        $ad_image= $ad_info->ad_image;
        
         if($ad_image) 
         {
            $ad_image_url= niox_media_url($ad_image);
         }                             
         else
         {
            $ad_image_url= URL::to('images/user_icon.png');
         }
                       
       
       $response=array('ad_id'=>$ad_id,'ad_name'=>$ad_name,'ad_place_of_birth'=>$ad_place_of_birth,'ad_birthdate'=>$ad_birthdate,'ad_bio'=>$ad_bio,'ad_image'=>$ad_image_url);

       $director_id = $d_id;

       $movies_list = Movies::where('status',1)->where('upcoming',0)->whereRaw("find_in_set('$director_id',director_id)")->orderBy('id','DESC')->get();

       $series_list = Series::where('status',1)->where('upcoming',0)->whereRaw("find_in_set('$director_id',director_id)")->orderBy('id','DESC')->get();

       //Movies       
       if($movies_list->count()) 
       {    
            if($this->getcong('menu_movies'))
            {
                foreach($movies_list as $related_movies_data)
                {   
                    $r_movie_id= $related_movies_data->id;
                    $r_movie_title=  stripslashes($related_movies_data->video_title);
                    $r_movie_poster=  niox_media_url($related_movies_data->video_image_thumb);
                    $r_movie_access=  $related_movies_data->video_access;
                    $r_duration=  $related_movies_data->duration;

                    $r_content_rating= $related_movies_data->content_rating?$related_movies_data->content_rating:'';

                    $response['movies'][]=array("movie_id"=>$r_movie_id,"content_rating"=>$r_content_rating,"movie_title"=>$r_movie_title,"movie_poster"=>$r_movie_poster,"movie_duration"=>$r_duration,"movie_access"=>$r_movie_access);            
                }
            }
            else
            {
                $response['movies']=array();
            }
       }
       else
       {
               $response['movies']=array();
       }

       //Series
       if($series_list->count()) 
       { 
            if($this->getcong('menu_shows'))
            {
                foreach($series_list as $series_data)
                {   
                        $show_id= $series_data->id;
                        $show_title=  stripslashes($series_data->series_name);
                        $show_poster=  niox_media_url($series_data->series_poster);
                        $content_rating= $series_data->content_rating?$series_data->content_rating:'';
                        $show_access= $series_data->series_access;
                        
                        $response['shows'][]=array("show_id"=>$show_id,"content_rating"=>$content_rating,"show_title"=>$show_title,"show_poster"=>$show_poster,"show_access"=>$show_access);            
                }
            }
            else
            {
                $response['shows']=array();
            }
       }
       else
       {
            $response['shows']=array();
       }


       return Response::json(array(            
            'Niox_Play_App' => $response,
            'status_code' => 200
             ));

    }
    //Movies, Shows Filter   
    
    public function lang_genre_cat_list()
    {   
        
        $lang_list = Cache::remember('api_languages', 86400, function() {
            return Language::where('status',1)->orderby('id')->get()->toArray();
        });

        $lang_list = array_map(fn($item) => (object) $item, $lang_list);

        foreach($lang_list as $lang_data)
        {
                $language_id= $lang_data->id;
                $language_name= stripslashes($lang_data->language_name);      
                $response['language'][]=array("language_id"=>$language_id,"language_name"=>$language_name);   
        }  

        $genres_list = Cache::remember('api_genres', 86400, function() {
            return Genres::where('status',1)->orderby('id')->get()->toArray();
        });

        $genres_list = array_map(fn($item) => (object) $item, $genres_list);

        foreach($genres_list as $genres_data)
        {
                $genre_id= $genres_data->id;
                $genre_name= stripslashes($genres_data->genre_name);     
                $response['genre'][]=array("genre_id"=>$genre_id,"genre_name"=>$genre_name);   
        }  

        $response = isset($response)?$response:array();

        return Response::json(array(            
            'Niox_Play_App' => $response,
            'status_code' => 200
        ));
    } 

    public function movies_filter(Request $request)
    {   
        $keyword=$request->input('filter', 'new');
        $filter_lang_id=$request->input('lang_id', '');
        $filter_genre_id=$request->input('genre_id', '');
         
        if($keyword=='old')
        {
            $lang_ids = $filter_lang_id?json_decode("[$filter_lang_id]", true):'';  
            $genre_id = $filter_genre_id?explode(',',$filter_genre_id):''; 


            $movies_list = Movies::where('status',1)->where('upcoming',0)->when($lang_ids, function ($q) use ($lang_ids) {
                return $q->whereIn('movie_lang_id',$lang_ids);
            })             
            ->when($genre_id, function ($q) use ($genre_id) {
                foreach($genre_id as $term) {
                    $q->whereRaw("find_in_set('$term',movie_genre_id)");
                };                 
            })->orderby('id','ASC')->paginate(12);

 
        }
        else if($keyword=='alpha')
        {
            $lang_ids = $filter_lang_id?json_decode("[$filter_lang_id]", true):'';  
            $genre_id = $filter_genre_id?explode(',',$filter_genre_id):''; 


            $movies_list = Movies::where('status',1)->where('upcoming',0)->when($lang_ids, function ($q) use ($lang_ids) {
                return $q->whereIn('movie_lang_id',$lang_ids);
            })             
            ->when($genre_id, function ($q) use ($genre_id) {
                foreach($genre_id as $term) {
                    $q->whereRaw("find_in_set('$term',movie_genre_id)");
                };                 
            })->orderby('video_title','ASC')->paginate(12);
        }
        else if($keyword=='rand')
        {   
            $lang_ids = $filter_lang_id?json_decode("[$filter_lang_id]", true):'';  
            $genre_id = $filter_genre_id?explode(',',$filter_genre_id):''; 


            $movies_list = Movies::where('status',1)->where('upcoming',0)->when($lang_ids, function ($q) use ($lang_ids) {
                return $q->whereIn('movie_lang_id',$lang_ids);
            })             
            ->when($genre_id, function ($q) use ($genre_id) {
                foreach($genre_id as $term) {
                    $q->whereRaw("find_in_set('$term',movie_genre_id)");
                };                 
            })->inRandomOrder()->paginate(12);

        }
        else
        {
            $lang_ids = $filter_lang_id?json_decode("[$filter_lang_id]", true):'';  
            $genre_id = $filter_genre_id?explode(',',$filter_genre_id):''; 


            $movies_list = Movies::where('status',1)->where('upcoming',0)->when($lang_ids, function ($q) use ($lang_ids) {
                return $q->whereIn('movie_lang_id',$lang_ids);
            })             
            ->when($genre_id, function ($q) use ($genre_id) {
                foreach($genre_id as $term) {
                    $q->whereRaw("find_in_set('$term',movie_genre_id)");
                };                 
            })->orderby('id','DESC')->paginate(12);
        
        }

        if($movies_list->currentPage() == $movies_list->lastPage())
        {
            $load_more=false;  
        }
        else
        {
            $load_more=true;  
        }
        

    if($movies_list->count()) 
    {
            foreach($movies_list  as $movie_data)
            {   
                
                    $movie_id= $movie_data->id;
                    $movie_title= stripslashes($movie_data->video_title); 
                    $movie_poster= niox_media_url($movie_data->video_image_thumb);
                    $movie_duration= $movie_data->duration;
                    $movie_access= $movie_data->video_access;

                    $content_rating= $movie_data->content_rating?$movie_data->content_rating:'';


                    $response[]=array("movie_id"=>$movie_id,"content_rating"=>$content_rating,"movie_title"=>$movie_title,"movie_poster"=>$movie_poster,"movie_duration"=>$movie_duration,"movie_access"=>$movie_access);
                
            }
        }
        else
        {
            $response=array();
        }

        return Response::json(array(            
            'Niox_Play_App' => $response,
            'load_more' => $load_more,
            'status_code' => 200
        ));
    }

    public function shows_filter(Request $request)
    {   
        $keyword=$request->input('filter', 'new');
        $filter_lang_id=$request->input('lang_id', '');
        $filter_genre_id=$request->input('genre_id', '');


        if($keyword=='old')
        {
            $lang_ids = $filter_lang_id?json_decode("[$filter_lang_id]", true):'';  
            $genre_id = $filter_genre_id?explode(',',$filter_genre_id):''; 


            $series_list = Series::where('status',1)->where('upcoming',0)->when($lang_ids, function ($q) use ($lang_ids) {
                return $q->whereIn('series_lang_id',$lang_ids);
            })             
            ->when($genre_id, function ($q) use ($genre_id) {
                foreach($genre_id as $term) {
                    $q->whereRaw("find_in_set('$term',series_genres)");
                };                 
            })->orderby('id','ASC')->paginate(12);

  
        }
        else if($keyword=='alpha')
        {
            $lang_ids = $filter_lang_id?json_decode("[$filter_lang_id]", true):'';  
            $genre_id = $filter_genre_id?explode(',',$filter_genre_id):''; 


            $series_list = Series::where('status',1)->where('upcoming',0)->when($lang_ids, function ($q) use ($lang_ids) {
                return $q->whereIn('series_lang_id',$lang_ids);
            })             
            ->when($genre_id, function ($q) use ($genre_id) {
                foreach($genre_id as $term) {
                    $q->whereRaw("find_in_set('$term',series_genres)");
                };                 
            })->orderby('video_title','ASC')->paginate(12);
        }
        else if($keyword=='rand')
        {   
            $lang_ids = $filter_lang_id?json_decode("[$filter_lang_id]", true):'';  
            $genre_id = $filter_genre_id?explode(',',$filter_genre_id):''; 


            $series_list = Series::where('status',1)->where('upcoming',0)->when($lang_ids, function ($q) use ($lang_ids) {
                return $q->whereIn('series_lang_id',$lang_ids);
            })             
            ->when($genre_id, function ($q) use ($genre_id) {
                foreach($genre_id as $term) {
                    $q->whereRaw("find_in_set('$term',series_genres)");
                };                 
            })->inRandomOrder()->paginate(12);

        }
        else
        {
            $lang_ids = $filter_lang_id?json_decode("[$filter_lang_id]", true):'';  
            $genre_id = $filter_genre_id?explode(',',$filter_genre_id):''; 


            $series_list = Series::where('status',1)->where('upcoming',0)->when($lang_ids, function ($q) use ($lang_ids) {
                return $q->whereIn('series_lang_id',$lang_ids);
            })             
            ->when($genre_id, function ($q) use ($genre_id) {
                foreach($genre_id as $term) {
                    $q->whereRaw("find_in_set('$term',series_genres)");
                };                 
            })->orderby('id','DESC')->paginate(12);
        
        }

        if($series_list->currentPage() == $series_list->lastPage())
        {
            $load_more=false;  
        }
        else
        {
            $load_more=true;  
        }

       if($series_list->count()) 
       { 
            foreach($series_list as $series_data)
            {   
                    $show_id= $series_data->id;
                    $show_title=  stripslashes($series_data->series_name);
                    $show_poster=  niox_media_url($series_data->series_poster);

                    $content_rating= $series_data->content_rating?$series_data->content_rating:'';
                    
                    $show_access= $series_data->series_access;
                    
                    $response[]=array("show_id"=>$show_id,"show_access"=>$show_access,"content_rating"=>$content_rating,"show_title"=>$show_title,"show_poster"=>$show_poster);            
            }
       }
       else
       {
            $response=array();
       }
    
        return Response::json(array(            
            'Niox_Play_App' => $response,
            'load_more' => $load_more,
            'status_code' => 200
        ));
    }

    // =========================================================================
    // MASALA (SHORT CLIPS/VIDEOS)
    // =========================================================================

    public function masala(Request $request)
    {  
        $slider= Slider::where('status',1)->whereRaw("find_in_set('Masala',slider_display_on)")->orderby('id','DESC')->get();

        foreach($slider as $slider_data) { 
            $response['slider'][]=array("slider_title"=>stripslashes($slider_data->slider_title),"slider_type"=>$slider_data->slider_type,"slider_post_id"=>$slider_data->slider_post_id,"slider_image"=>niox_media_url($slider_data->slider_image));
        }

        if($request->has('filter')) {
            $keyword = $request->input('filter');  

            if($keyword=='old') {
                $series_list = Series::where('status',1)->where('series_type','masala')->where('upcoming',0)->orderBy('id','ASC')->paginate(12);
            } else if($keyword=='alpha') {
                $series_list = Series::where('status',1)->where('series_type','masala')->where('upcoming',0)->orderBy('series_name','ASC')->paginate(12);
            } else if($keyword=='rand') {
                $series_list = Series::where('status',1)->where('series_type','masala')->where('upcoming',0)->inRandomOrder()->paginate(12);
            } else {
                $series_list = Series::where('status',1)->where('series_type','masala')->where('upcoming',0)->orderBy('id','DESC')->paginate(12);
            }
            $series_list->appends(\Request::only('filter'))->links();
        } else {  
          $series_list = Series::where('status','1')->where('series_type','masala')->where('upcoming',0)->orderBy('id','DESC')->paginate(12);
        }

        $total_records=Series::where('status','1')->where('series_type','masala')->where('upcoming',0)->count();

       if($series_list->count()) { 
            foreach($series_list as $series_data) {   
                    $show_id= $series_data->id;
                    $show_title=  stripslashes($series_data->series_name);
                    $show_poster=  niox_media_url($series_data->series_poster);
                    $content_rating= $series_data->content_rating?$series_data->content_rating:'';
                    $series_access= $series_data->series_access;
                    
                    $response['masala'][]=array("masala_id"=>$show_id,"masala_access"=>$series_access,"content_rating"=>$content_rating,"masala_title"=>$show_title,"masala_poster"=>$show_poster);            
            }
       } else {
            $response=array();
       }

        return Response::json(array(            
            'Niox_Play_App' => $response,
            'total_records' => $total_records,
            'status_code' => 200
        ));
    }

    public function masala_by_language(Request $request)
    {
            $series_lang_id = $request->input('lang_id');

            if($request->has('filter')) {
                $keyword = $request->input('filter');  
                if($keyword=='old') {
                    $series_list = Series::where('status',1)->where('series_type','masala')->where('upcoming',0)->where('series_lang_id',$series_lang_id)->orderBy('id','ASC')->paginate(12);
                } else if($keyword=='alpha') {
                    $series_list = Series::where('status',1)->where('series_type','masala')->where('upcoming',0)->where('series_lang_id',$series_lang_id)->orderBy('series_name','ASC')->paginate(12);
                } else if($keyword=='rand') {
                    $series_list = Series::where('status',1)->where('series_type','masala')->where('upcoming',0)->where('series_lang_id',$series_lang_id)->inRandomOrder()->paginate(12);
                } else {
                    $series_list = Series::where('status',1)->where('series_type','masala')->where('upcoming',0)->where('series_lang_id',$series_lang_id)->orderBy('id','DESC')->paginate(12);
                }
                $series_list->appends(\Request::only('filter'))->links();
            } else {  
              $series_list = Series::where('status',1)->where('series_type','masala')->where('upcoming',0)->where('series_lang_id',$series_lang_id)->orderBy('id','DESC')->paginate(12);
            }

            $total_records=Series::where('status',1)->where('series_type','masala')->where('upcoming',0)->where('series_lang_id',$series_lang_id)->count();

           if($series_list->count()) { 
                foreach($series_list as $series_data) {   
                        $show_id= $series_data->id;
                        $show_title=  stripslashes($series_data->series_name);
                        $show_poster=  niox_media_url($series_data->series_poster);
                        $show_access= $series_data->series_access;
                        
                        $response[]=array("masala_id"=>$show_id,"masala_title"=>$show_title,"masala_poster"=>$show_poster,"masala_access"=>$show_access);            
                }
           } else {
                $response=array();
           }

            return Response::json(array(            
                'Niox_Play_App' => $response,
                'total_records' => $total_records,
                'status_code' => 200
            ));
    }

    public function masala_by_genre(Request $request)
    {
           $series_genres_id = $request->input('genre_id');

            if($request->has('filter')) {
                $keyword = $request->input('filter');  
                if($keyword=='old') {
                    $series_list = Series::where('status',1)->where('series_type','masala')->where('upcoming',0)->whereRaw("find_in_set('$series_genres_id',series_genres)")->orderBy('id','ASC')->paginate(12);
                } else if($keyword=='alpha') {
                    $series_list = Series::where('status',1)->where('series_type','masala')->where('upcoming',0)->whereRaw("find_in_set('$series_genres_id',series_genres)")->orderBy('series_name','ASC')->paginate(12);
                } else if($keyword=='rand') {
                    $series_list = Series::where('status',1)->where('series_type','masala')->where('upcoming',0)->whereRaw("find_in_set('$series_genres_id',series_genres)")->inRandomOrder()->paginate(12);
                } else {
                    $series_list = Series::where('status',1)->where('series_type','masala')->where('upcoming',0)->whereRaw("find_in_set('$series_genres_id',series_genres)")->orderBy('id','DESC')->paginate(12);
                }
                $series_list->appends(\Request::only('filter'))->links();
            } else {  
              $series_list = Series::where('status',1)->where('series_type','masala')->where('upcoming',0)->whereRaw("find_in_set('$series_genres_id',series_genres)")->orderBy('id','DESC')->paginate(12);
            }

            $total_records=Series::where('status',1)->where('series_type','masala')->where('upcoming',0)->whereRaw("find_in_set('$series_genres_id',series_genres)")->count();

           if($series_list->count()) { 
                foreach($series_list as $series_data) {   
                        $show_id= $series_data->id;
                        $show_title=  stripslashes($series_data->series_name);
                        $show_poster=  niox_media_url($series_data->series_poster);
                        $show_access= $series_data->series_access;
                        $content_rating= $series_data->content_rating?$series_data->content_rating:'';
                        
                        $response[]=array("masala_id"=>$show_id,"content_rating"=>$content_rating,"masala_title"=>$show_title,"masala_poster"=>$show_poster,"masala_access"=>$show_access);            
                }
           } else {
                $response=array();
           }

            return Response::json(array(            
                'Niox_Play_App' => $response,
                'total_records' => $total_records,
                'status_code' => 200
            ));
    }

    public function masala_details(Request $request)
    {
        $series_id=$request->input('masala_id', $request->input('show_id'));
        $series_info = Series::where('status',1)->where('series_type','masala')->where('id',$series_id)->first();

        if (!$series_info) {
             return Response::json(['Niox_Play_App' => [], 'status_code' => 200]);
        }

        $show_poster=  $series_info->series_poster?niox_media_url($series_info->series_poster):"";
        $show_lang=Language::getLanguageInfo($series_info->series_lang_id,'language_name');

        $genre_list = [];
        if ($series_info->series_genres) {
            foreach(explode(',',$series_info->series_genres) as $genres_ids) {   
                $genre_list[]=array('genre_id'=>$genres_ids,'genre_name'=>Genres::getGenresInfo($genres_ids,'genre_name'));
            }
        }

        $upcoming= $series_info->upcoming?'true':'false';
        $response=array("masala_id"=>$series_info->id,"masala_access"=>$series_info->series_access,"upcoming"=>$upcoming,"content_rating"=>$series_info->content_rating?$series_info->content_rating:'',"masala_name"=>stripslashes($series_info->series_name),"masala_info"=>stripslashes($series_info->series_info),"imdb_rating"=>$series_info->imdb_rating?$series_info->imdb_rating:"","masala_poster"=>$show_poster,'masala_lang'=>$show_lang,"genre_list"=>$genre_list,'actor_list'=>[],'director_list'=>[]); 

        $season_list = Season::where('status',1)->where('series_id',$series_id)->get();
       if($season_list->count()) { 
            foreach($season_list as $season_data) {   
                    $response['season_list'][]=array("season_id"=>$season_data->id,"season_name"=>stripslashes($season_data->season_name),"season_poster"=>niox_media_url($season_data->season_poster),"trailer_url"=>$season_data->trailer_url);            
            }
       } else { $response['season_list']=array(); }

       $series_list = Series::where('status','1')->where('series_type','masala')->where('id',"!=",$series_info->id)->where('series_lang_id',$series_info->series_lang_id)->orderBy('id','DESC')->take(5)->get();
       if($series_list->count()) { 
            foreach($series_list as $series_data) {   
                    $response['related_masalas'][]=array("masala_id"=>$series_data->id,"content_rating"=>$series_data->content_rating?$series_data->content_rating:'',"masala_access"=>$series_data->series_access,"masala_title"=>stripslashes($series_data->series_name),"masala_poster"=>niox_media_url($series_data->series_poster));            
            }
       } else { $response['related_masalas']=array(); }

        return Response::json(array('Niox_Play_App' => $response, 'status_code' => 200));
    }

    public function masala_seasons(Request $request)
    {
        // Wrapper specifically accepting `masala_id` gracefully
        $series_id=$request->input('masala_id', $request->input('show_id'));
        $season_list = Season::where('status',1)->where('series_id',$series_id)->get();
        $response = [];
        if($season_list->count()) { 
            foreach($season_list as $season_data) {   
                    $response[]=array("season_id"=>$season_data->id,"season_name"=>stripslashes($season_data->season_name),"season_poster"=>niox_media_url($season_data->season_poster));            
            }
        }
        return Response::json(array('Niox_Play_App' => $response, 'status_code' => 200));
    }

    public function masala_episodes(Request $request)
    {
        $user_id=$request->input('user_id', '');
        

        $season_id=$request->input('season_id');
        $season_info = Season::where('id',$season_id)->first();
        $season_trailer_url =$season_info->trailer_url ?? '';
        $episode_list = Episodes::where('status',1)->where('episode_season_id',$season_id)->get();
        $response = array();

        if($episode_list->count()) { 
            foreach($episode_list as $episode_data) {       
                $episode_slug= $episode_data->video_slug;
                $episode_id= $episode_data->id;
                $episode_title=  stripslashes($episode_data->video_title);
                $episode_image=  niox_media_url($episode_data->video_image);
                $video_access=  $episode_data->video_access;
                $description=  stripslashes($episode_data->video_description);
                $duration=  $episode_data->duration;
                $release_date= isset($episode_data->release_date) ? date('M d Y',$episode_data->release_date) : '';
                $video_type=  $episode_data->video_type;
                $imdb_rating=$episode_data->imdb_rating ?? "";

                $video_url=  $episode_data->video_url ? ($video_type=="Local" ? niox_media_url($episode_data->video_url) : URL::to($episode_data->video_url)) : "";
                $video_url_480=  $episode_data->video_url_480 ? URL::to($episode_data->video_url_480) : '';
                $video_url_720=  $episode_data->video_url_720 ? URL::to($episode_data->video_url_720) : '';
                $video_url_1080=  $episode_data->video_url_1080 ? URL::to($episode_data->video_url_1080) : '';

                $subtitle_language1=  $episode_data->subtitle_language1 ?? '';
                $subtitle_url1=  $episode_data->subtitle_url1 ? URL::to($episode_data->subtitle_url1) : '';
                $subtitle_language2=  $episode_data->subtitle_language2 ?? '';
                $subtitle_url2=  $episode_data->subtitle_url2 ? URL::to($episode_data->subtitle_url2) : '';
                $subtitle_language3=  $episode_data->subtitle_language3 ?? '';
                $subtitle_url3=  $episode_data->subtitle_url3 ? URL::to($episode_data->subtitle_url3) : '';

                $download_enable=  $episode_data->download_enable?'true':'false';
                $download_url=  $episode_data->download_url ? URL::to($episode_data->download_url) : "";

                $series_name= Series::getSeriesInfo($episode_data->episode_series_id,'series_name');
                $season_name= Season::getSeasonInfo($episode_data->episode_season_id,'season_name');
                $series_lang_id= Series::getSeriesInfo($episode_data->episode_series_id,'series_lang_id');

                $genre_list = [];
                $series_genres_ids= Series::getSeriesInfo($episode_data->episode_series_id,'series_genres');
                if ($series_genres_ids) {
                    foreach(explode(',',$series_genres_ids) as $genres_ids) {   
                        $genre_list[]=Genres::getGenresInfo($genres_ids,'genre_name');
                    }
                }

                $language_name= Language::getLanguageInfo($series_lang_id,'language_name');

                $actor_list = [];
                $series_actor_ids= Series::getSeriesInfo($episode_data->episode_series_id,'actor_id');
                if(!empty($series_actor_ids)) {
                    foreach(explode(',',$series_actor_ids) as $actor_ids) {   
                        $ad_info = ActorDirector::where('id',$actor_ids)->first(); 
                        $ad_name= $ad_info->ad_name ?? '';
                        $ad_image_url= !empty($ad_info->ad_image) ? niox_media_url($ad_info->ad_image) : URL::to('images/user_icon.png');
                        $actor_list[]=array('ad_id'=>$actor_ids,'ad_name'=>$ad_name,'ad_image'=>$ad_image_url);
                    }
                }

                $director_list = [];
                $series_director_ids= Series::getSeriesInfo($episode_data->episode_series_id,'director_id');
                if(!empty($series_director_ids)) {
                    foreach(explode(',',$series_director_ids) as $director_ids) {   
                        $ad_info = ActorDirector::where('id',$director_ids)->first(); 
                        $ad_name= $ad_info->ad_name ?? '';
                        $ad_image_url= !empty($ad_info->ad_image) ? niox_media_url($ad_info->ad_image) : URL::to('images/user_icon.png');
                        $director_list[]=array('ad_id'=>$director_ids,'ad_name'=>$ad_name,'ad_image'=>$ad_image_url);
                    }
                }

                $video_quality= $episode_data->video_quality?'true':'false';
                $subtitle_on_off= $episode_data->subtitle_on_off?'true':'false';
                $share_url= share_url_get('series',$episode_slug,$episode_id);
                $series_content_rating= Series::getSeriesInfo($episode_data->episode_series_id,'content_rating');
                $video_views= number_format_short($episode_data->views);

                $in_watchlist = false;
                if($user_id!="") {
                    if(check_watchlist($user_id,$episode_id,'Masala') || check_watchlist($user_id,$episode_id,'Shows')) {
                        $in_watchlist=true;
                    }
                }   
                
                $response[]=array("episode_id"=>$episode_id,"episode_title"=>$episode_title,"episode_image"=>$episode_image,"video_access"=>$video_access,"description"=>$description,"duration"=>$duration,"release_date"=>$release_date,"imdb_rating"=>$imdb_rating,'video_type'=>$video_type,'video_url'=>$video_url,'video_url_480'=>$video_url_480,'video_url_720'=>$video_url_720,'video_url_1080'=>$video_url_1080,'lang_id'=>$series_lang_id,'language_name'=>$language_name,'genre_list'=>$genre_list,"masala_name"=>stripslashes($series_name),"season_name"=>$season_name,"download_enable"=>$download_enable,"download_url"=>$download_url,'subtitle_language1'=>$subtitle_language1,'subtitle_url1'=>$subtitle_url1,'subtitle_language2'=>$subtitle_language2,'subtitle_url2'=>$subtitle_url2,'subtitle_language3'=>$subtitle_language3,'subtitle_url3'=>$subtitle_url3,'video_quality'=>$video_quality,'subtitle_on_off'=>$subtitle_on_off,'season_trailer_url'=>$season_trailer_url,'share_url'=>$share_url,'masala_content_rating'=>$series_content_rating,'views'=>$video_views,'actor_list'=>$actor_list,'director_list'=>$director_list,'in_watchlist'=>$in_watchlist);     
            }
        }

        $total_records=Episodes::where('status',1)->where('episode_season_id',$season_id)->count();

        return Response::json(array(            
            'Niox_Play_App' => $response,            
            'total_records' => $total_records,
            'status_code' => 200
        ));
    }

    public function masala_episodes_recently_watched(Request $request)
    {
        if($request->has('user_id') && $request->input('user_id')!="") {
             $current_user_id=$request->input('user_id');
             $video_id=$request->input('episode_id');

             $recently_video_count = RecentlyWatched::where('video_type','Episodes')->where('user_id',$current_user_id)->where('video_id',$video_id)->count();

            if($recently_video_count <=0) {
                $current_user_video_count = RecentlyWatched::where('user_id',$current_user_id)->count();

                if($current_user_video_count == 10) {   
                    DB::table("recently_watched")->where("user_id", "=", $current_user_id)->orderBy("id", "ASC")->take(1)->delete();
                }
                $video_recent_obj = new RecentlyWatched;
                $video_recent_obj->video_type = 'Episodes';
                $video_recent_obj->user_id = $current_user_id;
                $video_recent_obj->video_id = $video_id;
                $video_recent_obj->save();
            } 
        }

        if($request->has('episode_id')) {
            $video_obj = Episodes::find($request->input('episode_id'));
            if ($video_obj) {
                $video_obj->increment('views');     
                $video_obj->save();
            }
        }

        return Response::json(array(            
            'Niox_Play_App' => array('success'=>true),
             'status_code' => 200
        ));
    }
    
    public function masala_filter(Request $request)
    {   
        $keyword=$request->input('filter', 'new');
        $filter_lang_id=$request->input('lang_id', '');
        $filter_genre_id=$request->input('genre_id', '');

        $lang_ids = $filter_lang_id ? json_decode("[$filter_lang_id]", true) : '';  
        $genre_id = $filter_genre_id ? explode(',',$filter_genre_id) : ''; 

        $query = Series::where('status',1)->where('series_type','masala')->where('upcoming',0)
            ->when($lang_ids, function ($q) use ($lang_ids) {
                return $q->whereIn('series_lang_id',$lang_ids);
            })             
            ->when($genre_id, function ($q) use ($genre_id) {
                foreach($genre_id as $term) {
                    $q->whereRaw("find_in_set('$term',series_genres)");
                };                 
            });

        if($keyword=='old') {
            $series_list = $query->orderBy('id','ASC')->paginate(12);
        } else if($keyword=='alpha') {
            $series_list = $query->orderBy('series_name','ASC')->paginate(12);
        } else if($keyword=='rand') {   
            $series_list = $query->inRandomOrder()->paginate(12);
        } else {
            $series_list = $query->orderBy('id','DESC')->paginate(12);
        }

        $load_more = ($series_list->currentPage() != $series_list->lastPage());
        $response = array();

        if($series_list->count()) { 
            foreach($series_list as $series_data) {   
                $response[]=array(
                    "masala_id" => $series_data->id,
                    "masala_access" => $series_data->series_access,
                    "content_rating" => $series_data->content_rating ?? '',
                    "masala_title" => stripslashes($series_data->series_name),
                    "masala_poster" => niox_media_url($series_data->series_poster)
                );            
            }
        }
    
        return Response::json(array(            
            'Niox_Play_App' => $response,
            'load_more' => $load_more,
            'status_code' => 200
        ));
    }

    public function ads(Request $request)
    {
        $placement = $request->input('placement', 'video_player');
        $phone = $request->input('user_phone') ?: $request->input('mobile') ?: $request->input('phone');
        $contentType = $request->input('content_type') ?: $request->input('ad_type');
        $genre = $request->input('genre');
        $currentTime = \Carbon\Carbon::now()->format('H:i');
        $currentDay = strtolower(\Carbon\Carbon::now()->format('D'));

        // Check Global Ads On/Off & Placement filters
        $globalAdConfigRow = DB::table('ad_settings')->where('key', 'global_ad_config')->value('value');
        $globalAdConfig = $globalAdConfigRow ? json_decode($globalAdConfigRow, true) : null;
        $adOnOffSetting = DB::table('ad_settings')->where('key', 'ad_on_off')->value('value') ?: 'on';

        if ($adOnOffSetting === 'off' || ($globalAdConfig && empty($globalAdConfig['ads_global_enabled']))) {
            return Response::json([
                'Niox_Play_App' => ($placement === 'hero_slider' || $placement === 'poster' || $placement === 'ticket') ? [] : null,
                'status_code' => 200,
                'message' => 'Ads are globally disabled'
            ]);
        }

        if ($globalAdConfig) {
            if ($placement === 'video_player' && empty($globalAdConfig['placement_video_player'])) {
                return Response::json(['Niox_Play_App' => null, 'status_code' => 200]);
            }
            if ($placement === 'hero_slider' && empty($globalAdConfig['placement_hero_slider'])) {
                return Response::json(['Niox_Play_App' => [], 'status_code' => 200]);
            }
            if (($placement === 'poster' || $placement === 'post_feed') && empty($globalAdConfig['placement_post_feed'])) {
                return Response::json(['Niox_Play_App' => [], 'status_code' => 200]);
            }
            if ($placement === 'ticket' && empty($globalAdConfig['placement_ticket'])) {
                return Response::json(['Niox_Play_App' => [], 'status_code' => 200]);
            }
        }

        // Find active video campaigns
        $query = \App\Models\Campaign::where('status', 'active')
            ->where(function($query) {
                $query->whereNull('is_deleted')->orWhere('is_deleted', 0);
            })
            ->where(function($query) {
                $query->whereNull('start_date')
                      ->orWhereDate('start_date', '<=', now());
            })
            ->where(function($query) {
                $query->whereNull('end_date')
                      ->orWhereDate('end_date', '>=', now());
            })
            ->where(function($query) {
                $query->whereNull('budget')
                      ->orWhere('budget', '<=', 0)
                      ->orWhereRaw('COALESCE(spent, 0) < budget');
            });

        // 1. Placement filter
        if ($placement === 'hero_slider') {
            $query->where(function($q) {
                $q->whereJsonContains('placement_types', 'hero_slider')
                  ->orWhere('placement_types', 'like', '%hero_slider%');
            });
        } elseif ($placement === 'poster') {
            $query->where(function($q) {
                $q->whereJsonContains('placement_types', 'poster')
                  ->orWhere('placement_types', 'like', '%poster%');
            });
        } elseif ($placement === 'ticket') {
            $query->where(function($q) {
                $q->whereJsonContains('placement_types', 'ticket')
                  ->orWhere('placement_types', 'like', '%ticket%');
            });
        } else { // default 'video_player'
            $query->where('format', 'video')
                ->where(function($q) {
                    $q->whereNull('placement_types')
                      ->orWhereJsonContains('placement_types', 'video_player')
                      ->orWhere('placement_types', 'like', '%video_player%');
                });
        }

        // 2. Dayparting hours
        $query->where(function ($q) use ($currentTime) {
            $q->whereNull('active_hours_start')
              ->orWhereNull('active_hours_end')
              ->orWhere(function ($sub) use ($currentTime) {
                  $sub->where('active_hours_start', '<=', $currentTime)
                      ->where('active_hours_end', '>=', $currentTime);
              });
        });

        // 3. Active days of week
        $dayOfWeekNum = (int)\Carbon\Carbon::now()->dayOfWeek;
        $dayOfWeekIso = (int)\Carbon\Carbon::now()->dayOfWeekIso;
        $dayNameFull = strtolower(\Carbon\Carbon::now()->format('l'));

        $query->where(function ($q) use ($currentDay, $dayOfWeekNum, $dayOfWeekIso, $dayNameFull) {
            $q->whereNull('active_days')
              ->orWhereJsonContains('active_days', $currentDay)
              ->orWhereJsonContains('active_days', $dayNameFull)
              ->orWhereJsonContains('active_days', $dayOfWeekNum)
              ->orWhereJsonContains('active_days', (string)$dayOfWeekNum)
              ->orWhereJsonContains('active_days', $dayOfWeekIso)
              ->orWhereJsonContains('active_days', (string)$dayOfWeekIso)
              ->orWhere('active_days', 'like', "%\"{$currentDay}\"%")
              ->orWhere('active_days', 'like', "%{$dayOfWeekNum}%");
        });

        // 4. Content Type targeting
        if ($contentType && !in_array($contentType, ['all', 'video', 'banner'])) {
            $query->where(function ($q) use ($contentType) {
                $q->whereNull('target_content_types')
                  ->orWhereJsonContains('target_content_types', $contentType)
                  ->orWhere('target_content_types', 'like', "%{$contentType}%");
            });
        }

        // Order by sponsorship & priority, then newest updated
        $campaigns = $query->orderBy('is_sponsorship', 'desc')
            ->orderBy('priority', 'desc')
            ->orderBy('updated_at', 'desc')
            ->orderBy('id', 'desc')
            ->get();

        $eligible = [];

        foreach ($campaigns as $campaign) {
            // Check User Mobile Frequency Cap
            if ($phone && ($campaign->user_daily_frequency_cap ?? 5) > 0) {
                $cap = (int)($campaign->user_daily_frequency_cap ?? 5);
                $todayCount = \App\Models\AdLog::where('campaign_id', $campaign->id)
                    ->where(function($q) use ($phone) {
                        $clean = preg_replace('/[^0-9]/', '', (string)$phone);
                        $last10 = substr($clean, -10);
                        $q->where('user_phone', 'like', "%{$last10}%")
                          ->orWhere('mobile', $phone)
                          ->orWhere('user_phone', $clean);
                    })
                    ->whereDate('created_at', \Carbon\Carbon::today())
                    ->count();

                if ($todayCount >= $cap) {
                    continue; // Skip because user reached daily impression cap
                }
            }

            // Get valid creative (prioritize downloaded files for instant offline zero-buffering playback)
            $creativeQuery = $campaign->creatives()
                ->whereNotNull('file_url')
                ->where('file_url', '!=', '')
                ->where('file_url', 'not like', '%example.com%')
                ->where('file_url', 'not like', '%e2e-ad.mp4%')
                ->orderBy('is_downloaded', 'desc');

            if ($placement === 'video_player') {
                $creativeQuery->where('type', 'video');
            }

            $creative = $creativeQuery->first();
            if ($creative) {
                $eligible[] = [
                    'campaign' => $campaign,
                    'creative' => $creative
                ];
            }
        }

        if (count($eligible) === 0) {
            return Response::json([
                'Niox_Play_App' => [],
                'status_code' => 200
            ]);
        }

        $mediaService = app(\App\Services\MediaDownloadService::class);

        // For hero_slider or poster, return all matching items
        if ($placement === 'hero_slider' || $placement === 'poster' || $placement === 'ticket') {
            $items = [];
            foreach ($eligible as $match) {
                $camp = $match['campaign'];
                $creat = $match['creative'];
                $rawFileUrl = $mediaService->getPlayableUrl($creat) ?: $creat->file_url;
                $fileUrl = niox_media_url($rawFileUrl) ?: (function_exists('cdn_media_url') ? cdn_media_url($creat->file_url) : $creat->file_url);
                $items[] = [
                    'id' => (string)$creat->id,
                    'campaign_id' => (string)$camp->id,
                    'creative_id' => (string)$creat->id,
                    'title' => $camp->name,
                    'description' => $camp->description ?: '',
                    'sponsor_tag' => $camp->sponsor_tag ?: ($camp->is_sponsorship ? 'Sponsored' : 'Featured'),
                    'is_sponsorship' => (bool)$camp->is_sponsorship,
                    'cta_text' => $camp->cta_text ?: 'Learn More',
                    'click_url' => $camp->click_url ?: ($creat->click_url ?: ''),
                    'image_url' => $fileUrl,
                    'file_url' => $fileUrl,
                    'video_url' => $creat->type === 'video' ? $fileUrl : null,
                ];
            }
            return Response::json([
                'Niox_Play_App' => $items,
                'status_code' => 200
            ]);
        }

        // For video_player: Multi-Ad Pod (configured via global ad settings)
        $configuredMaxPod = isset($globalAdConfig['max_pod_ads']) ? (int)$globalAdConfig['max_pod_ads'] : 2;
        $topCamp = $eligible[0]['campaign'];
        $maxPodAds = min(max(1, $configuredMaxPod), (int)($topCamp->max_pod_ads ?: 2));
        $podCount = min($maxPodAds, count($eligible));
        $selectedMatches = array_slice($eligible, 0, $podCount);

        $defaultSkipSeconds = (int)($globalAdConfig['skip_countdown_seconds'] ?? 5);
        $defaultCta = $globalAdConfig['cta_default_text'] ?? 'Learn More';
        $rewardCoins = (int)($globalAdConfig['ad_watch_reward_coins'] ?? 10);
        $cooldownSec = (int)($globalAdConfig['ad_cooldown_buffer_sec'] ?? 120);
        $movieInterval = (int)($globalAdConfig['midroll_interval_movie_sec'] ?? 180);
        $masalaInterval = (int)($globalAdConfig['midroll_interval_masala_sec'] ?? 60);

        $podAds = [];
        for ($i = 0; $i < count($selectedMatches); $i++) {
            $c = $selectedMatches[$i]['campaign'];
            $cr = $selectedMatches[$i]['creative'];
            $rawFileUrl = $mediaService->getPlayableUrl($cr) ?: $cr->file_url;
            $fileUrl = niox_media_url($rawFileUrl) ?: (function_exists('cdn_media_url') ? cdn_media_url($cr->file_url) : $cr->file_url);
            $clickUrl = $c->click_url ?: ($cr->click_url ?: '');

            $podAds[] = [
                'id' => (string)$cr->id,
                'campaign_id' => (string)$c->id,
                'creative_id' => (string)$cr->id,
                'ad_index' => $i + 1,
                'total_ads' => count($selectedMatches),
                'video_url' => $fileUrl,
                'title' => $c->name,
                'description' => $c->description ?: '',
                'sponsor_tag' => $c->sponsor_tag ?: ($c->is_sponsorship ? 'Sponsored' : 'Ad'),
                'is_sponsorship' => (bool)$c->is_sponsorship,
                'cta_text' => $c->cta_text ?: $defaultCta,
                'click_url' => $clickUrl,
                'skip_time' => $c->skippable ? ($c->skip_duration ?: $defaultSkipSeconds) : 0,
            ];
        }

        $firstAd = $podAds[0];
        $response = array_merge($firstAd, [
            'is_pod' => count($podAds) > 1,
            'total_ads' => count($podAds),
            'ads' => $podAds,
            'midroll_interval_sec' => ($contentType === 'masala' || $contentType === 'short') ? $masalaInterval : $movieInterval,
            'cooldown_buffer_sec' => $cooldownSec,
            'reward_coins' => $rewardCoins,
            'global_config' => $globalAdConfig,
        ]);

        return Response::json([
            'Niox_Play_App' => $response,
            'status_code' => 200
        ]);
    }

    /**
     * 🎬 Creator Content & Expanded Media Catalog (Podcasts, Documentaries, Devotionals, News, Short Movies)
     */
    public function creatorContent(Request $request)
    {
        $type = $request->input('type');
        $query = \App\Models\CreatorContent::where('approval_status', 'approved');
        if ($type && $type !== 'all') {
            $query->where('type', $type);
        }
        $contents = $query->latest()->get();

        $list = $contents->map(function ($item) {
            $videoUrl = $item->video_url;
            if (!empty($item->local_video_path) && \Illuminate\Support\Facades\Storage::disk('public')->exists($item->local_video_path)) {
                $videoUrl = asset('storage/' . $item->local_video_path);
            }

            $imageUrl = $item->thumbnail;
            if (!empty($item->local_thumbnail_path) && \Illuminate\Support\Facades\Storage::disk('public')->exists($item->local_thumbnail_path)) {
                $imageUrl = asset('storage/' . $item->local_thumbnail_path);
            }

            return [
                'id' => $item->id,
                'content_id' => $item->id,
                'video_slug' => \Illuminate\Support\Str::slug($item->title) . '-' . $item->id,
                'movie_title' => $item->title,
                'title' => $item->title,
                'movie_image' => $imageUrl,
                'image' => $imageUrl,
                'type' => $item->type,
                'genre' => $item->genre,
                'movie_duration' => $item->duration,
                'duration' => $item->duration,
                'movie_access' => 'Free',
                'video_url' => $videoUrl,
                'data_size_mb' => $item->data_size_mb ?: 500,
                'reward_coins' => $item->reward_coins ?: 20,
                'views' => $item->views,
                'description' => $item->synopsis,
            ];
        });

        return Response::json([
            'Niox_Play_App' => $list,
            'status_code' => 200
        ]);
    }

    public function podcasts(Request $request)
    {
        $request->merge(['type' => 'podcast']);
        return $this->creatorContent($request);
    }

    public function documentaries(Request $request)
    {
        $request->merge(['type' => 'documentary']);
        return $this->creatorContent($request);
    }

    public function devotionals(Request $request)
    {
        $request->merge(['type' => 'devotional']);
        return $this->creatorContent($request);
    }

    public function newsCatalog(Request $request)
    {
        $request->merge(['type' => 'news']);
        return $this->creatorContent($request);
    }

    public function shortMovies(Request $request)
    {
        $request->merge(['type' => 'short_movie']);
        return $this->creatorContent($request);
    }

    /**
     * 🎬 Record content view and watch time telemetry on bus edge node
     */
    public function contentView(Request $request)
    {
        try {
            $contentId = $request->input('content_id') ?? $request->input('id');
            $type = strtolower($request->input('type') ?? $request->input('content_type') ?? 'movie');
            $slug = $request->input('slug') ?? $request->input('video_slug');
            $watchSeconds = (int)($request->input('watch_seconds') ?? $request->input('duration') ?? 1);

            // Increment views on Movies
            if ($type === 'movie') {
                $query = \App\Models\Movies::query();
                if ($contentId && is_numeric($contentId)) {
                    $query->where('id', $contentId);
                } elseif ($slug) {
                    $query->where('video_slug', $slug);
                }
                $movie = $query->first();
                if ($movie && $watchSeconds <= 10) {
                    $movie->increment('views');
                }
            } 
            // Increment views on Episodes
            elseif ($type === 'episode' || $type === 'show') {
                $query = \App\Models\Episodes::query();
                if ($contentId && is_numeric($contentId)) {
                    $query->where('id', $contentId);
                } elseif ($slug) {
                    $query->where('video_slug', $slug);
                }
                $ep = $query->first();
                if ($ep && $watchSeconds <= 10) {
                    $ep->increment('views');
                }
            }
            // Increment views on Creator Contents if present
            elseif ($type === 'masala' || $type === 'creator') {
                if (\Illuminate\Support\Facades\Schema::hasTable('creator_contents')) {
                    $query = \App\Models\CreatorContent::query();
                    if ($contentId && is_numeric($contentId)) {
                        $query->where('id', $contentId);
                    }
                    $cnt = $query->first();
                    if ($cnt && $watchSeconds <= 10) {
                        $cnt->increment('views');
                    }
                }
            }

            return Response::json([
                'status' => true,
                'success' => true,
                'message' => 'Content view recorded successfully'
            ], 200);

        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Error recording content view in node server: ' . $e->getMessage());
            return Response::json([
                'status' => true,
                'success' => true,
                'message' => 'Processed'
            ], 200);
        }
    }
}
