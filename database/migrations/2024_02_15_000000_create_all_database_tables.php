<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::create('actor_director', function (Blueprint $table) {
            $table->increments('id');
            $table->string('ad_type')->nullable();
            $table->string('ad_name', 60);
            $table->text('ad_bio')->nullable();
            $table->integer('ad_birthdate')->nullable();
            $table->string('ad_place_of_birth')->nullable();
            $table->string('ad_tmdb_id')->nullable();
            $table->string('ad_slug');
            $table->string('ad_image')->nullable();
            $table->timestamps();
        });


        Schema::create('episodes', function (Blueprint $table) {
            $table->id();
            $table->string('video_access')->default('Paid');
            $table->integer('episode_series_id');
            $table->integer('episode_season_id');
            $table->text('video_title');
            $table->integer('release_date')->nullable();
            $table->string('duration')->nullable();
            $table->text('video_description')->nullable();
            $table->string('video_slug', 200)->nullable();
            $table->string('video_image', 200)->nullable();
            $table->string('video_type')->nullable();
            $table->integer('video_quality')->nullable();
            $table->longText('video_url')->nullable();
            $table->longText('video_url_480')->nullable();
            $table->longText('video_url_720')->nullable();
            $table->longText('video_url_1080')->nullable();
            $table->integer('download_enable')->nullable();
            $table->string('download_url', 500)->nullable();
            $table->integer('subtitle_on_off')->nullable();
            $table->string('subtitle_language1')->nullable();
            $table->string('subtitle_url1', 500)->nullable();
            $table->string('subtitle_language2')->nullable();
            $table->string('subtitle_url2')->nullable();
            $table->string('subtitle_language3')->nullable();
            $table->string('subtitle_url3')->nullable();
            $table->string('imdb_id')->nullable();
            $table->string('imdb_rating')->nullable();
            $table->string('imdb_votes')->nullable();
            $table->string('seo_title')->nullable();
            $table->string('seo_description', 500)->nullable();
            $table->string('seo_keyword', 500)->nullable();
            $table->bigInteger('views')->default(0);
            $table->integer('status')->default(1);
            $table->timestamps();
        });

        Schema::create('genres', function (Blueprint $table) {
            $table->increments('id');
            $table->string('genre_name')->nullable();
            $table->string('genre_slug');
            $table->integer('status')->default(1);
        });

        Schema::create('home_sections', function (Blueprint $table) {
            $table->increments('id');
            $table->string('section_name', 500);
            $table->string('section_slug');
            $table->string('post_type')->nullable();
            $table->text('movie_ids')->nullable();
            $table->text('show_ids')->nullable();
            $table->integer('status')->default(1);
        });

        Schema::create('language', function (Blueprint $table) {
            $table->increments('id');
            $table->string('language_name', 60);
            $table->string('language_slug');
            $table->string('language_image')->nullable();
            $table->integer('status')->default(1);
        });

        Schema::create('movie_videos', function (Blueprint $table) {
            $table->id();
            $table->string('video_access')->default('Paid');
            $table->integer('movie_lang_id');
            $table->text('movie_genre_id');
            $table->integer('upcoming')->default(0);
            $table->text('video_title');
            $table->integer('release_date')->nullable();
            $table->string('duration')->nullable();
            $table->text('video_description')->nullable();
            $table->text('actor_id')->nullable();
            $table->text('director_id')->nullable();
            $table->string('video_slug', 200)->nullable();
            $table->string('video_image_thumb')->nullable();
            $table->string('video_image', 200)->nullable();
            $table->text('trailer_url')->nullable();
            $table->string('video_type')->nullable();
            $table->integer('video_quality')->nullable();
            $table->longText('video_url')->nullable();
            $table->string('video_url_480')->nullable();
            $table->string('video_url_720')->nullable();
            $table->string('video_url_1080')->nullable();
            $table->integer('download_enable')->nullable();
            $table->string('download_url', 500)->nullable();
            $table->integer('subtitle_on_off')->nullable();
            $table->string('subtitle_language1')->nullable();
            $table->string('subtitle_url1', 500)->nullable();
            $table->string('subtitle_language2')->nullable();
            $table->string('subtitle_url2')->nullable();
            $table->string('subtitle_language3')->nullable();
            $table->string('subtitle_url3')->nullable();
            $table->string('imdb_id')->nullable();
            $table->string('imdb_rating')->nullable();
            $table->string('imdb_votes')->nullable();
            $table->string('seo_title')->nullable();
            $table->string('seo_description', 500)->nullable();
            $table->string('seo_keyword', 500)->nullable();
            $table->bigInteger('views')->default(0);
            $table->string('content_rating')->nullable();
            $table->integer('status')->default(1);
            $table->timestamps();
        });

        Schema::create('pages', function (Blueprint $table) {
            $table->increments('id');
            $table->string('page_title', 500);
            $table->string('page_slug', 500);
            $table->text('page_content');
            $table->integer('page_order')->nullable();
            $table->integer('status')->default(1);
            $table->timestamps();
        });

        Schema::create('password_resets', function (Blueprint $table) {
            $table->increments('id');
            $table->string('email')->index();
            $table->string('token')->index();
            $table->timestamps();
        }); 

        Schema::create('recently_watched', function (Blueprint $table) {
            $table->increments('id');
            $table->string('video_type');
            $table->integer('user_id');
            $table->integer('video_id');
            $table->timestamps();
        });

        Schema::create('season', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('series_id');
            $table->string('season_name', 500);
            $table->string('season_slug');
            $table->string('season_poster', 500);
            $table->text('trailer_url')->nullable();
            $table->string('seo_title')->nullable();
            $table->string('seo_description', 500)->nullable();
            $table->string('seo_keyword', 500)->nullable();
            $table->integer('status')->default(1);
            $table->timestamps();
        });

        Schema::create('series', function (Blueprint $table) {
            $table->increments('id');
            $table->integer('series_lang_id');
            $table->enum('series_type',['masala','series'])->default('masala');
            $table->text('series_genre_id');
            $table->text('series_genres');
            $table->integer('upcoming')->default(0);
            $table->string('series_access')->default('Paid');
            $table->string('series_name', 500);
            $table->string('series_slug');
            $table->text('series_info');
            $table->text('actor_id')->nullable();
            $table->text('director_id')->nullable();
            $table->string('series_poster', 500);
            $table->string('imdb_id')->nullable();
            $table->string('imdb_rating')->nullable();
            $table->string('imdb_votes')->nullable();
            $table->string('seo_title')->nullable();
            $table->string('seo_description', 500)->nullable();
            $table->string('seo_keyword', 500)->nullable();
            $table->string('content_rating')->nullable();
            $table->integer('status')->default(1);
            $table->timestamps();
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->increments('id');
            $table->string('time_zone')->default('UTC');
            $table->string('default_language')->default('en');
            $table->string('styling')->default('light');
            $table->string('site_name');
            $table->string('site_email');
            $table->string('site_logo');
            $table->string('site_favicon');
            $table->text('site_description')->nullable();
            $table->text('site_keywords')->nullable();
            $table->text('site_header_code')->nullable();
            $table->text('site_footer_code')->nullable();
            $table->text('site_copyright');
            $table->string('currency_code');
            $table->string('footer_fb_link', 500)->nullable();
            $table->string('footer_twitter_link', 500)->nullable();
            $table->string('footer_instagram_link', 500)->nullable();
            $table->string('footer_google_play_link', 500)->nullable();
            $table->string('footer_apple_store_link', 500)->nullable();
            $table->string('smtp_host')->nullable();
            $table->string('smtp_port')->nullable();
            $table->string('smtp_email')->nullable();
            $table->string('smtp_password')->nullable();
            $table->string('smtp_encryption')->nullable();
            $table->integer('gdpr_cookie_on_off')->default(1);
            $table->string('gdpr_cookie_title', 500)->nullable();
            $table->text('gdpr_cookie_text')->nullable();
            $table->string('gdpr_cookie_url')->nullable();
            $table->string('omdb_api_key')->nullable(); 
            $table->integer('menu_shows')->default(1);
            $table->integer('menu_movies')->default(1);
            $table->integer('menu_sports')->default(1);
            $table->integer('menu_livetv')->default(1);
            $table->string('recaptcha_site_key')->nullable();
            $table->string('recaptcha_secret_key')->nullable();
            $table->integer('recaptcha_on_login')->default(0);
            $table->integer('recaptcha_on_signup')->default(0);
            $table->integer('recaptcha_on_forgot_pass')->default(0);
            $table->integer('recaptcha_on_contact_us')->default(0);
            $table->string('tmdb_api_key', 500)->nullable();
            $table->string('tmdb_api_language', 20)->default('en-US');
            $table->timestamps();
        
        });
        
        Schema::create('slider', function (Blueprint $table) {
            $table->increments('id');
            $table->string('slider_title', 500);
            $table->string('slider_image');
            $table->string('slider_type')->nullable();
            $table->integer('slider_post_id')->nullable();
            $table->string('slider_display_on')->default('Home');
            $table->text('slider_url')->nullable();
            $table->integer('status')->default(1);
            $table->timestamps();
        });

        

        Schema::create('watchlist', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->integer('user_id');
            $table->integer('post_id');
            $table->string('post_type');
            $table->timestamps();
        });

    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {

        Schema::dropIfExists('watchlist');
        Schema::dropIfExists('slider');
        Schema::dropIfExists('settings');
        Schema::dropIfExists('series');
        Schema::dropIfExists('season');
        Schema::dropIfExists('recently_watched');
        Schema::dropIfExists('password_resets');
        Schema::dropIfExists('pages');
        Schema::dropIfExists('movie_videos');
        Schema::dropIfExists('language');
        Schema::dropIfExists('home_sections');
        Schema::dropIfExists('genres');
        Schema::dropIfExists('episodes');
        Schema::dropIfExists('actor_director');
    }
};
