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
        Schema::table('ad_logs', function (Blueprint $table) {
            if (!Schema::hasColumn('ad_logs', 'user_id')) {
                $table->string('user_id')->nullable()->after('mobile');
            }
            if (!Schema::hasColumn('ad_logs', 'user_phone')) {
                $table->string('user_phone', 30)->nullable()->after('user_id');
            }
            if (!Schema::hasColumn('ad_logs', 'seat_number')) {
                $table->string('seat_number', 20)->nullable()->after('device_id');
            }
            if (!Schema::hasColumn('ad_logs', 'watch_duration')) {
                $table->integer('watch_duration')->default(0)->after('event');
            }
            if (!Schema::hasColumn('ad_logs', 'completed')) {
                $table->boolean('completed')->default(false)->after('watch_duration');
            }
            if (!Schema::hasColumn('ad_logs', 'device_model')) {
                $table->string('device_model', 100)->nullable()->after('device_id');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('ad_logs', function (Blueprint $table) {
            $table->dropColumn([
                'user_id',
                'user_phone',
                'seat_number',
                'watch_duration',
                'completed',
                'device_model',
            ]);
        });
    }
};
