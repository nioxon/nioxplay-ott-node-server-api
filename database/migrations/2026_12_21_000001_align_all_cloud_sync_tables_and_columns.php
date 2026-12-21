<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('home_sections')) {
            Schema::table('home_sections', function (Blueprint $table) {
                if (!Schema::hasColumn('home_sections', 'sport_ids')) {
                    $table->text('sport_ids')->nullable()->after('show_ids');
                }
                if (!Schema::hasColumn('home_sections', 'tv_ids')) {
                    $table->text('tv_ids')->nullable()->after('sport_ids');
                }
            });
        }

        if (Schema::hasTable('slider')) {
            Schema::table('slider', function (Blueprint $table) {
                if (!Schema::hasColumn('slider', 'slider_image_mobile')) {
                    $table->string('slider_image_mobile', 500)->nullable()->after('slider_image');
                }
                $table->string('slider_image', 500)->nullable()->change();
                $table->string('slider_title', 500)->nullable()->change();
            });
        }

        if (Schema::hasTable('series')) {
            Schema::table('series', function (Blueprint $table) {
                if (Schema::hasColumn('series', 'series_genre_id')) {
                    $table->text('series_genre_id')->nullable()->change();
                }
                $table->text('series_genres')->nullable()->change();
                $table->text('series_info')->nullable()->change();
                $table->string('series_poster', 500)->nullable()->change();
            });
        }

        if (Schema::hasTable('season')) {
            Schema::table('season', function (Blueprint $table) {
                $table->string('season_poster', 500)->nullable()->change();
            });
        }

        if (Schema::hasTable('movie_videos')) {
            Schema::table('movie_videos', function (Blueprint $table) {
                $table->text('movie_genre_id')->nullable()->change();
                $table->string('video_image_thumb', 500)->nullable()->change();
                $table->string('video_image', 500)->nullable()->change();
                $table->longText('video_url_480')->nullable()->change();
                $table->longText('video_url_720')->nullable()->change();
                $table->longText('video_url_1080')->nullable()->change();
            });
        }

        if (Schema::hasTable('episodes')) {
            Schema::table('episodes', function (Blueprint $table) {
                $table->string('video_image', 500)->nullable()->change();
            });
        }

        if (Schema::hasTable('settings')) {
            Schema::table('settings', function (Blueprint $table) {
                $table->string('site_name')->nullable()->change();
                $table->string('site_email')->nullable()->change();
                $table->string('site_logo')->nullable()->change();
                $table->string('site_favicon')->nullable()->change();
                $table->text('site_copyright')->nullable()->change();
                $table->string('currency_code')->nullable()->change();
            });
        }

        if (Schema::hasTable('creator_contents')) {
            Schema::table('creator_contents', function (Blueprint $table) {
                if (!Schema::hasColumn('creator_contents', 'language')) {
                    $table->string('language', 100)->nullable()->default('Hindi')->after('genre');
                }
                if (!Schema::hasColumn('creator_contents', 'admin_notes')) {
                    $table->text('admin_notes')->nullable()->after('approval_status');
                }
                if (!Schema::hasColumn('creator_contents', 'thumbnail_url')) {
                    $table->text('thumbnail_url')->nullable()->after('thumbnail');
                }
                if (!Schema::hasColumn('creator_contents', 'poster_url')) {
                    $table->text('poster_url')->nullable()->after('thumbnail_url');
                }
                if (!Schema::hasColumn('creator_contents', 'trailer_url')) {
                    $table->text('trailer_url')->nullable()->after('video_url');
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('home_sections')) {
            Schema::table('home_sections', function (Blueprint $table) {
                if (Schema::hasColumn('home_sections', 'tv_ids')) {
                    $table->dropColumn('tv_ids');
                }
                if (Schema::hasColumn('home_sections', 'sport_ids')) {
                    $table->dropColumn('sport_ids');
                }
            });
        }
    }
};
