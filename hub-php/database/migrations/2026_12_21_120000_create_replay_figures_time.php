<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When each game's and map's replay figures were last worked out (#796). The
 * shares cannot say, because removing a replay deletes its share. Figures
 * counted before this table start at their newest share.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('replay_figures_time', function (Blueprint $table) {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_bin';
            }
            // 'game' or 'map'.
            $table->string('kind', 8);
            $table->string('name', 255);
            // Empty for a map, and for replays whose game type names no release.
            $table->string('version', 255);
            $table->dateTime('worked_out_at', 6);
            $table->primary(['kind', 'name', 'version']);
        });

        $columns = ['kind', 'name', 'version', 'worked_out_at'];
        DB::table('replay_figures_time')->insertUsing($columns, DB::table('replay_game_share')
            ->selectRaw("'game', game, game_version, max(counted_at)")->groupBy('game', 'game_version'));
        DB::table('replay_figures_time')->insertUsing($columns, DB::table('replay_map_share')
            ->selectRaw("'map', map, '', max(counted_at)")->groupBy('map'));
    }

    public function down(): void
    {
        Schema::dropIfExists('replay_figures_time');
    }
};
