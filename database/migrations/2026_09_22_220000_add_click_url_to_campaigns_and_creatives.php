<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('campaigns') && !Schema::hasColumn('campaigns', 'click_url')) {
            Schema::table('campaigns', function (Blueprint $table) {
                $table->string('click_url', 500)->nullable()->after('description');
            });
        }

        if (Schema::hasTable('creatives') && !Schema::hasColumn('creatives', 'click_url')) {
            Schema::table('creatives', function (Blueprint $table) {
                $table->string('click_url', 500)->nullable()->after('file_url');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('campaigns') && Schema::hasColumn('campaigns', 'click_url')) {
            Schema::table('campaigns', function (Blueprint $table) {
                $table->dropColumn('click_url');
            });
        }

        if (Schema::hasTable('creatives') && Schema::hasColumn('creatives', 'click_url')) {
            Schema::table('creatives', function (Blueprint $table) {
                $table->dropColumn('click_url');
            });
        }
    }
};
