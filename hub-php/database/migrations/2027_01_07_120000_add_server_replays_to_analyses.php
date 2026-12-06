<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Analyses of replays a dedicated server recorded (#960). Such a replay keeps
 * the frame of its first game over report, and an analysis checked against it
 * is marked as only partly checked.
 *
 * A nullable column and one with a default, so the live release keeps inserting rows without them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('replay', function (Blueprint $table) {
            // Null for a replay a player's game recorded.
            $table->unsignedInteger('server_game_over')->nullable();
        });
        Schema::table('replay_analysis', function (Blueprint $table) {
            $table->boolean('partly_checked')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('replay', function (Blueprint $table) {
            $table->dropColumn('server_game_over');
        });
        Schema::table('replay_analysis', function (Blueprint $table) {
            $table->dropColumn('partly_checked');
        });
    }
};
