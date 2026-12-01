<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Protocol, TLS and the self-signed setting belong to each address (#835). One
 * server can have a plain Uberserver address and a Tachyon address with TLS, as
 * Beyond All Reason does. Each address starts with its server's values.
 *
 * The columns on `lobby_server` stay, so the release still live while this
 * migration runs keeps working. Nothing reads them once this release is live,
 * and a later migration drops them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lobby_server_address', function (Blueprint $table) {
            // Keys of LobbyServerPages::PROTOCOLS and ::TLS. Null until somebody says.
            $table->string('protocol', 16)->nullable();
            $table->string('tls', 8)->nullable();
            $table->boolean('self_signed')->default(false);
        });

        $this->copyFromServers();
    }

    /** Gives every address its server's values. A test runs it alone, because MariaDB cannot roll back a column change. */
    public function copyFromServers(): void
    {
        foreach (['protocol', 'tls', 'self_signed'] as $column) {
            DB::table('lobby_server_address')->update([
                $column => DB::raw('(select s.'.$column.' from lobby_server as s where s.id = lobby_server_address.lobby_server_id)'),
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('lobby_server_address', function (Blueprint $table) {
            $table->dropColumn(['protocol', 'tls', 'self_signed']);
        });
    }
};
