<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lobby servers, so a player is a server and an account number on it rather
 * than a name (#789). Moderators keep the list. A server can have several
 * host and port pairs.
 *
 * Each sender says which host and port the match was played on. The replay
 * keeps the one that stands, and its server is the one holding that address,
 * so a host nobody has listed yet links once a moderator adds it.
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

        Schema::create('lobby_server', function (Blueprint $table) use ($bin) {
            $bin($table);
            $table->id();
            $table->string('label', 100);
            $table->char('created_by', 36);
            $table->dateTime('created_at', 6);
        });

        Schema::create('lobby_server_address', function (Blueprint $table) use ($bin) {
            $bin($table);
            $table->id();
            $table->foreignId('lobby_server_id')->constrained('lobby_server')->cascadeOnDelete();
            // Lower case, so matching ignores case.
            $table->string('host', 253);
            $table->unsignedInteger('port');
            $table->unique(['host', 'port']);
        });

        Schema::table('replay_sender', function (Blueprint $table) {
            $table->string('lobby_host', 253)->nullable();
            $table->unsignedInteger('lobby_port')->nullable();
            $table->boolean('autohost')->default(false);
            $table->index(['lobby_host', 'lobby_port']);
        });

        Schema::table('replay', function (Blueprint $table) {
            $table->string('lobby_host', 253)->nullable();
            $table->unsignedInteger('lobby_port')->nullable();
            // Senders of equal standing named different servers, so the server is unknown.
            $table->boolean('lobby_conflict')->default(false);
            $table->index(['lobby_host', 'lobby_port']);
            // The moderation page and bar count and list conflicts, newest first.
            $table->index(['lobby_conflict', 'created_at']);
        });

        Schema::table('replay_player', function (Blueprint $table) {
            // `AccountId` or `LobbyID` from the start script. Null for none, an AI, or a replay checked before this.
            $table->unsignedBigInteger('account_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('replay_player', function (Blueprint $table) {
            $table->dropColumn('account_id');
        });
        Schema::table('replay', function (Blueprint $table) {
            $table->dropIndex(['lobby_conflict', 'created_at']);
            $table->dropIndex(['lobby_host', 'lobby_port']);
            $table->dropColumn(['lobby_host', 'lobby_port', 'lobby_conflict']);
        });
        Schema::table('replay_sender', function (Blueprint $table) {
            $table->dropIndex(['lobby_host', 'lobby_port']);
            $table->dropColumn(['lobby_host', 'lobby_port', 'autohost']);
        });
        Schema::dropIfExists('lobby_server_address');
        Schema::dropIfExists('lobby_server');
    }
};
