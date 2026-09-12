<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Add content tracking to ad_logs
        Schema::table('ad_logs', function (Blueprint $table) {
            if (!Schema::hasColumn('ad_logs', 'content_id')) {
                $table->unsignedBigInteger('content_id')->nullable()->after('creative_id');
                $table->string('content_type', 50)->nullable()->after('content_id');
                $table->index('content_id');
            }
        });

        // 2. Create local creator_contents library table for edge offline playback
        if (!Schema::hasTable('creator_contents')) {
            Schema::create('creator_contents', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('creator_id')->nullable();
                $table->string('type', 50)->default('movie');
                $table->string('rights_type', 30)->default('Exclusive');
                $table->string('title');
                $table->string('genre')->nullable();
                $table->integer('release_year')->nullable();
                $table->string('age_rating')->default('UA 16+');
                $table->string('duration')->nullable();
                $table->string('monetization_model')->default('100% Ad Revenue (AVOD)');
                $table->boolean('monetization_status')->default(true);
                $table->string('visibility')->default('Public');
                $table->string('approval_status')->default('approved');
                $table->bigInteger('views')->default(0);
                $table->bigInteger('watch_hours')->default(0);
                $table->decimal('revenue', 12, 2)->default(0.00);
                $table->decimal('company_revenue', 12, 2)->default(0.00);
                $table->decimal('creator_share_percentage', 5, 2)->default(70.00);
                $table->integer('data_size_mb')->default(500);
                $table->integer('reward_coins')->default(20);
                $table->bigInteger('ad_impressions')->default(0);
                $table->decimal('cpm', 8, 2)->default(50.00);
                $table->text('thumbnail')->nullable();
                $table->text('video_url')->nullable();
                $table->text('local_video_path')->nullable();
                $table->text('local_thumbnail_path')->nullable();
                $table->text('cast')->nullable();
                $table->string('director')->nullable();
                $table->text('synopsis')->nullable();
                $table->json('tags')->nullable();
                $table->string('layout_format')->nullable();
                $table->string('sound_track')->nullable();
                $table->date('published_at')->nullable();
                $table->timestamps();

                $table->index('type');
                $table->index('approval_status');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ad_logs', function (Blueprint $table) {
            if (Schema::hasColumn('ad_logs', 'content_id')) {
                $table->dropIndex(['content_id']);
                $table->dropColumn(['content_id', 'content_type']);
            }
        });

        Schema::dropIfExists('creator_contents');
    }
};
