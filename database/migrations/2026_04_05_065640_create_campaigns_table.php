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
        Schema::create('campaigns', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();

            $table->enum('ad_type', ['digital', 'print']);
            $table->enum('format', ['video', 'banner']);
            $table->string('category');

            $table->decimal('budget', 12, 2)->default(0);
            $table->decimal('spent', 12, 2)->default(0);
            $table->decimal('cpm', 10, 2)->default(50);
            $table->integer('impressions')->default(0);
            $table->integer('clicks')->default(0);

            $table->integer('priority')->default(1);
            $table->decimal('daily_budget', 12, 2)->nullable();
            $table->integer('frequency_cap')->default(500);

            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();

            $table->boolean('skippable')->default(false);
            $table->integer('skip_duration')->nullable();

            $table->string('status')->default('draft');

            $table->boolean('is_deleted')->default(false); // 🔥 for sync
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('campaigns');
    }
};
