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
        Schema::create('ad_logs', function (Blueprint $table) {
            $table->id();

            $table->unsignedBigInteger('campaign_id');
            $table->unsignedBigInteger('creative_id')->nullable();

            $table->string('device_id')->default('BUS_001');

            // 🔥 PASSENGER TRACKING
            $table->string('session_id');
            $table->string('ip_address')->nullable();
            $table->string('mobile')->nullable();

            $table->string('event');

            $table->timestamp('played_at');

            $table->boolean('is_synced')->default(false);

            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ad_logs');
    }
};
