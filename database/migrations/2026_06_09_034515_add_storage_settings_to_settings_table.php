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
        Schema::table('settings', function (Blueprint $table) {
            $table->string('storage_disk')->default('local');
            $table->string('aws_access_key_id')->nullable();
            $table->string('aws_secret_access_key')->nullable();
            $table->string('aws_default_region')->nullable();
            $table->string('aws_bucket')->nullable();
            $table->string('aws_endpoint')->nullable();
            $table->boolean('aws_use_path_style_endpoint')->default(true);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->dropColumn([
                'storage_disk',
                'aws_access_key_id',
                'aws_secret_access_key',
                'aws_default_region',
                'aws_bucket',
                'aws_endpoint',
                'aws_use_path_style_endpoint'
            ]);
        });
    }
};
