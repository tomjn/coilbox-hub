<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The units a game's owner picks as milestones, each with a short label such
 * as "Fusion" (#803). The general milestones are worked out from the
 * catalogue and are not stored. `App\Domain\Games\Milestones` reads both.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('game_milestone_unit', function (Blueprint $table) {
            // Unit names compare case sensitively, as they do in game_unit.
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_bin';
            }
            $table->id();
            $table->char('game_id', 36);
            $table->string('unit_name', 255);
            $table->string('label', 64);
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->unique(['game_id', 'unit_name'], 'game_milestone_unit_identity_idx');
            $table->foreign('game_id')->references('id')->on('game')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('game_milestone_unit');
    }
};
