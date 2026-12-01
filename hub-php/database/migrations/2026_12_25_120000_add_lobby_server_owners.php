<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A lobby server's owner, who may brand its page, and requests to become it
 * (#809). The request table matches `widget_ownership_request`, and
 * moderators see both in the same queue. A server has at most one owner.
 *
 * `state` is `open`, `approved` or `declined`. One open request per person
 * per server is checked in PHP, because MariaDB has no partial indexes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lobby_server', function (Blueprint $table) {
            $table->char('owner_user_id', 36)->nullable();
        });

        Schema::create('lobby_server_ownership_request', function (Blueprint $table) {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_bin';
            }
            $table->id();
            $table->foreignId('lobby_server_id')->constrained('lobby_server')->cascadeOnDelete();
            $table->char('requested_by', 36);
            $table->text('requested_by_name');
            $table->text('note')->nullable();
            $table->string('state', 16)->default('open');
            $table->char('decided_by', 36)->nullable();
            $table->dateTime('decided_at', 6)->nullable();
            $table->dateTime('created_at', 6);
            $table->index(['state', 'created_at'], 'lobby_server_ownership_request_queue_idx');
            $table->index(['lobby_server_id', 'requested_by'], 'lobby_server_ownership_request_asker_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lobby_server_ownership_request');
        Schema::table('lobby_server', function (Blueprint $table) {
            $table->dropColumn('owner_user_id');
        });
    }
};
