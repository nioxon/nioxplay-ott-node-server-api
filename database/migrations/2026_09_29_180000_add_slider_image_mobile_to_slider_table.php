<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('slider') && !Schema::hasColumn('slider', 'slider_image_mobile')) {
            Schema::table('slider', function (Blueprint $table) {
                $table->string('slider_image_mobile', 500)->nullable()->after('slider_image');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('slider') && Schema::hasColumn('slider', 'slider_image_mobile')) {
            Schema::table('slider', function (Blueprint $table) {
                $table->dropColumn('slider_image_mobile');
            });
        }
    }
};
