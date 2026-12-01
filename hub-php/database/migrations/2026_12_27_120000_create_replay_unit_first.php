<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When each team in a listed, analysed replay first finished each kind of
 * unit (#805). Milestone times are read from it through `MilestoneTimes`, so
 * a change to a game's milestones needs nothing worked out again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('replay_unit_first', function (Blueprint $table) {
            self::binary($table);
            $table->char('game_id', 32);
            $table->unsignedSmallInteger('team');
            $table->string('unit_name', 255);
            // Game seconds from the start of the match.
            $table->unsignedInteger('seconds');
            $table->primary(['game_id', 'team', 'unit_name']);
            $table->foreign('game_id')->references('game_id')->on('replay')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('replay_unit_first');
    }

    private static function binary(Blueprint $table): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_bin';
        }
    }
};
