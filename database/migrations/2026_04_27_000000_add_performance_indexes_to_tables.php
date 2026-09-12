<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('movie_videos', function (Blueprint $table) {
            $table->index('status');
            $table->fullText('video_title');
        });

        Schema::table('series', function (Blueprint $table) {
            $table->index('status');
            $table->index('series_type');
            $table->fullText('series_name');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->index('status');
        });
        
        Schema::table('campaigns', function (Blueprint $table) {
            $table->index('status');
            $table->index('is_deleted');
        });
    }

    public function down(): void
    {
        Schema::table('movie_videos', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropFullText(['video_title']);
        });

        Schema::table('series', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropIndex(['series_type']);
            $table->dropFullText(['series_name']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['status']);
        });
        
        Schema::table('campaigns', function (Blueprint $table) {
            $table->dropIndex(['status']);
            $table->dropIndex(['is_deleted']);
        });
    }
};
