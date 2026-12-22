<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('media_sync_tasks')) {
            return;
        }

        Schema::create('media_sync_tasks', function (Blueprint $table) {
            $table->id();
            $table->string('batch_id', 64)->nullable()->index();
            $table->string('category', 32)->default('movies')->index(); // movies, series, masala, ads, artwork, actors
            $table->string('entity_type', 32)->default('movie')->index(); // movie, episode, masala, ad, slider, language, season, series, actor
            $table->unsignedBigInteger('entity_id')->nullable()->index();
            $table->string('title', 255)->default('');
            $table->text('source_url');
            $table->string('relative_path', 500)->index();
            $table->string('status', 24)->default('pending')->index(); // pending, downloading, completed, failed, missing_404, paused
            $table->unsignedTinyInteger('priority')->default(30)->index();
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('max_attempts')->default(5);
            $table->unsignedBigInteger('bytes_downloaded')->default(0);
            $table->unsignedBigInteger('total_bytes')->default(0);
            $table->unsignedBigInteger('speed_bps')->default(0);
            $table->unsignedTinyInteger('progress_pct')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['entity_type', 'entity_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_sync_tasks');
    }
};
