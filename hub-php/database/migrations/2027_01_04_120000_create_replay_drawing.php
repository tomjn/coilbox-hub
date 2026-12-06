<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What players drew on the map during a replay (#899). One row per point or
 * line, with the frame an erase took it off the map. Erases are not kept.
 * `replay.drawings_at` says the check or `replays:map-drawings` has read the
 * file for them.
 *
 * Only a new table and a new nullable column, so the live release keeps
 * working while this runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('replay_drawing', function (Blueprint $table) {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_bin';
            }
            $table->char('game_id', 32);
            // The drawing's place in the match, from 0.
            $table->unsignedInteger('seq');
            $table->integer('frame');
            $table->unsignedSmallInteger('player');
            // The team the player was on then, whose colour the drawing is.
            $table->unsignedSmallInteger('team')->nullable();
            // Whether the player was spectating then. An erase only reaches drawings made by the same kind of player.
            $table->boolean('spectator');
            // point or line.
            $table->string('kind', 5);
            // Elmos. A point uses only x1 and z1.
            $table->unsignedInteger('x1');
            $table->unsignedInteger('z1');
            $table->unsignedInteger('x2')->nullable();
            $table->unsignedInteger('z2')->nullable();
            // A point's label, which can be empty. Null for a line.
            $table->string('label', 255)->nullable();
            // The frame an erase took it off the map, or null.
            $table->integer('erased_frame')->nullable();
            // For moderators hiding a label, as for chat.
            $table->dateTime('hidden_at', 6)->nullable();
            $table->char('hidden_by', 36)->nullable();
            $table->primary(['game_id', 'seq']);
            $table->foreign('game_id')->references('game_id')->on('replay')->cascadeOnDelete();
        });

        Schema::table('replay', function (Blueprint $table) {
            $table->dateTime('drawings_at', 6)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('replay', function (Blueprint $table) {
            $table->dropColumn('drawings_at');
        });
        Schema::dropIfExists('replay_drawing');
    }
};
