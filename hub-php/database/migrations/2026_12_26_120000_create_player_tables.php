<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Players worked out from listed replays (#792). A player is a lobby server
 * and an account number on it. `player_replay` holds each listed replay's
 * seat for that player, and `player` and `player_name` are added up from it,
 * so removing a replay or moving it to another server can be undone exactly.
 * `Players::refresh` is the only writer.
 */
return new class extends Migration
{
    public function up(): void
    {
        $bin = function (Blueprint $table) {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_bin';
            }
        };

        Schema::table('lobby_server', function (Blueprint $table) {
            // The server's part of a page address, set by moderators. Null until one is set.
            $table->string('slug', 40)->nullable()->unique();
        });

        Schema::create('player', function (Blueprint $table) use ($bin) {
            $bin($table);
            $table->id();
            $table->foreignId('lobby_server_id')->constrained('lobby_server')->cascadeOnDelete();
            $table->unsignedBigInteger('account_id');
            // The name in the latest listed replay.
            $table->string('name', 255);
            $table->dateTime('first_seen');
            $table->dateTime('last_seen');
            $table->unsignedInteger('replays');
            $table->unique(['lobby_server_id', 'account_id']);
        });

        Schema::create('player_name', function (Blueprint $table) use ($bin) {
            $bin($table);
            $table->foreignId('player_id')->constrained('player')->cascadeOnDelete();
            $table->string('name', 255);
            $table->dateTime('first_seen');
            $table->dateTime('last_seen');
            $table->unsignedInteger('replays');
            $table->primary(['player_id', 'name']);
            $table->index('name');
        });

        Schema::create('player_replay', function (Blueprint $table) use ($bin) {
            $bin($table);
            $table->char('game_id', 32);
            // The seat's `replay_player.number`.
            $table->unsignedSmallInteger('number');
            $table->foreignId('player_id')->constrained('player')->cascadeOnDelete();
            $table->string('name', 255);
            // When the match started, or when the replay was sent if it does not say.
            $table->dateTime('played_at');
            $table->primary(['game_id', 'number']);
            $table->index(['player_id', 'played_at']);
            $table->foreign('game_id')->references('game_id')->on('replay')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('player_replay');
        Schema::dropIfExists('player_name');
        Schema::dropIfExists('player');
        Schema::table('lobby_server', function (Blueprint $table) {
            $table->dropUnique(['slug']);
            $table->dropColumn('slug');
        });
    }
};
