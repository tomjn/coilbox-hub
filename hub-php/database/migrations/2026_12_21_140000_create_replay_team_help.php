<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When a team in a listed, analysed replay was first given units or resources
 * by another team (#807). A milestone record reached after that was not
 * reached alone. Kept by `MilestoneTimes::refresh` beside `replay_unit_first`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('replay_team_help', function (Blueprint $table) {
            self::binary($table);
            $table->char('game_id', 32);
            $table->unsignedSmallInteger('team');
            // Game seconds from the start of the match.
            $table->unsignedInteger('seconds');
            $table->primary(['game_id', 'team']);
            $table->foreign('game_id')->references('game_id')->on('replay')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('replay_team_help');
    }

    private static function binary(Blueprint $table): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_bin';
        }
    }
};
