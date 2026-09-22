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
        if (Schema::hasTable('campaigns')) {
            Schema::table('campaigns', function (Blueprint $table) {
                if (!Schema::hasColumn('campaigns', 'click_url')) {
                    $table->string('click_url', 500)->nullable()->after('description');
                }
                if (!Schema::hasColumn('campaigns', 'placement_types')) {
                    $table->json('placement_types')->nullable()->after('format');
                }
                if (!Schema::hasColumn('campaigns', 'ad_pod_position')) {
                    $table->string('ad_pod_position', 30)->default('any')->after('placement_types');
                }
                if (!Schema::hasColumn('campaigns', 'max_pod_ads')) {
                    $table->tinyInteger('max_pod_ads')->default(1)->after('ad_pod_position');
                }
                if (!Schema::hasColumn('campaigns', 'pod_order')) {
                    $table->tinyInteger('pod_order')->default(1)->after('max_pod_ads');
                }
                if (!Schema::hasColumn('campaigns', 'cta_text')) {
                    $table->string('cta_text', 100)->default('Learn More')->after('click_url');
                }
                if (!Schema::hasColumn('campaigns', 'sponsor_tag')) {
                    $table->string('sponsor_tag', 150)->nullable()->after('cta_text');
                }
                if (!Schema::hasColumn('campaigns', 'is_sponsorship')) {
                    $table->boolean('is_sponsorship')->default(false)->after('sponsor_tag');
                }
                if (!Schema::hasColumn('campaigns', 'active_hours_start')) {
                    $table->string('active_hours_start', 10)->nullable()->after('end_date');
                }
                if (!Schema::hasColumn('campaigns', 'active_hours_end')) {
                    $table->string('active_hours_end', 10)->nullable()->after('active_hours_start');
                }
                if (!Schema::hasColumn('campaigns', 'active_days')) {
                    $table->json('active_days')->nullable()->after('active_hours_end');
                }
                if (!Schema::hasColumn('campaigns', 'midroll_interval_seconds')) {
                    $table->integer('midroll_interval_seconds')->nullable()->after('frequency_cap');
                }
                if (!Schema::hasColumn('campaigns', 'midroll_cue_points')) {
                    $table->json('midroll_cue_points')->nullable()->after('midroll_interval_seconds');
                }
                if (!Schema::hasColumn('campaigns', 'user_daily_frequency_cap')) {
                    $table->integer('user_daily_frequency_cap')->default(5)->after('priority');
                }
                if (!Schema::hasColumn('campaigns', 'session_frequency_cap')) {
                    $table->integer('session_frequency_cap')->default(2)->after('user_daily_frequency_cap');
                }
                if (!Schema::hasColumn('campaigns', 'target_content_types')) {
                    $table->json('target_content_types')->nullable()->after('category');
                }
                if (!Schema::hasColumn('campaigns', 'target_genres')) {
                    $table->json('target_genres')->nullable()->after('target_content_types');
                }
                if (!Schema::hasColumn('campaigns', 'target_languages')) {
                    $table->json('target_languages')->nullable()->after('target_genres');
                }
                if (!Schema::hasColumn('campaigns', 'target_content_ids')) {
                    $table->json('target_content_ids')->nullable()->after('target_languages');
                }
            });
        }

        if (Schema::hasTable('creatives') && !Schema::hasColumn('creatives', 'click_url')) {
            Schema::table('creatives', function (Blueprint $table) {
                $table->string('click_url', 500)->nullable()->after('file_url');
            });
        }

        if (Schema::hasTable('ad_logs')) {
            Schema::table('ad_logs', function (Blueprint $table) {
                if (!Schema::hasColumn('ad_logs', 'placement_type')) {
                    $table->string('placement_type', 50)->nullable()->index()->after('event');
                }
                if (!Schema::hasColumn('ad_logs', 'pod_index')) {
                    $table->tinyInteger('pod_index')->default(1)->after('placement_type');
                }
                if (!Schema::hasColumn('ad_logs', 'total_pod_ads')) {
                    $table->tinyInteger('total_pod_ads')->default(1)->after('pod_index');
                }
                if (!Schema::hasColumn('ad_logs', 'content_title')) {
                    $table->string('content_title', 255)->nullable()->after('content_type');
                }
                if (!Schema::hasColumn('ad_logs', 'bus_id')) {
                    $table->unsignedBigInteger('bus_id')->nullable()->index()->after('device_id');
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('campaigns')) {
            Schema::table('campaigns', function (Blueprint $table) {
                $columns = [
                    'placement_types',
                    'ad_pod_position',
                    'max_pod_ads',
                    'pod_order',
                    'cta_text',
                    'sponsor_tag',
                    'is_sponsorship',
                    'active_hours_start',
                    'active_hours_end',
                    'active_days',
                    'midroll_interval_seconds',
                    'midroll_cue_points',
                    'user_daily_frequency_cap',
                    'session_frequency_cap',
                    'target_content_types',
                    'target_genres',
                    'target_languages',
                    'target_content_ids',
                ];
                foreach ($columns as $column) {
                    if (Schema::hasColumn('campaigns', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }

        if (Schema::hasTable('ad_logs')) {
            Schema::table('ad_logs', function (Blueprint $table) {
                $columns = ['placement_type', 'pod_index', 'total_pod_ads', 'content_title', 'bus_id'];
                foreach ($columns as $col) {
                    if (Schema::hasColumn('ad_logs', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
