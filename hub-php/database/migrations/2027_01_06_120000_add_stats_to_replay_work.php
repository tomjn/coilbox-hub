<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Runners make match stats files (#903). A claim and a failure keep the runner's
 * stats version, and the track a stats claim was handed, so a track the runner
 * could not use is not handed out for stats again.
 *
 * Nullable columns only, so the live release keeps inserting rows without them.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['replay_work_claim', 'replay_work_failure'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                // Null for a runner that sent none.
                $table->unsignedInteger('stats_version')->nullable()->after('recorder_version');
                // The listed track's sha256 when the need is stats or newer_stats.
                $table->char('track_sha256', 64)->nullable()->after('stats_version');
            });
        }
    }

    public function down(): void
    {
        foreach (['replay_work_claim', 'replay_work_failure'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn(['stats_version', 'track_sha256']);
            });
        }
    }
};
