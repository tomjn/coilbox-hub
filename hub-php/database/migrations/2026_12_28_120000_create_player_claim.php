<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Claims on player pages from Coilbox, and what the claimant chose to hide
 * (#797). A claim names a lobby server and an account number rather than a
 * `player` row, because `Players::refresh` removes a player left with no
 * listed replay, and a claim made before any replay must still stand.
 *
 * `state` is `open` (waiting for a moderator), `approved`, `declined` or
 * `removed`. At most one claim per account is approved at a time. That is
 * checked in PHP under a lock on the server's row, because MariaDB has no
 * partial indexes. The settings only count on the approved claim.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('player_claim', function (Blueprint $table) {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_bin';
            }
            $table->id();
            $table->foreignId('lobby_server_id')->constrained('lobby_server')->cascadeOnDelete();
            $table->unsignedBigInteger('account_id');
            $table->char('user_id', 36);
            $table->text('requested_by_name');
            $table->string('state', 16);
            $table->boolean('hide_page')->default(false);
            $table->boolean('hide_names')->default(false);
            $table->boolean('show_owner')->default(true);
            $table->char('decided_by', 36)->nullable();
            $table->dateTime('decided_at', 6)->nullable();
            $table->dateTime('created_at', 6);
            $table->index(['lobby_server_id', 'account_id', 'state'], 'player_claim_account_idx');
            $table->index(['state', 'created_at'], 'player_claim_queue_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('player_claim');
    }
};
