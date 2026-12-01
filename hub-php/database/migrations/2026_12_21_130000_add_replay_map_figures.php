<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Team sizes and factions for each map's page (#800). Shares kept before this
 * hold none until `php artisan replays:map-totals` counts them again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('replay_map_share', function (Blueprint $table) {
            $table->string('game', 255)->nullable();
            // How many sides played, and the seats on the largest one, AIs too. Null when nobody was on a side.
            $table->unsignedSmallInteger('sides')->nullable();
            $table->unsignedSmallInteger('largest_side')->nullable();
            // GameTotals::sideCounts as JSON. Null until the replay is counted.
            $table->longText('figures')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('replay_map_share', function (Blueprint $table) {
            $table->dropColumn(['game', 'sides', 'largest_side', 'figures']);
        });
    }
};
