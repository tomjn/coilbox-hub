<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Drops the protocol, TLS and self-signed columns from `lobby_server` (#841).
 * Each address holds them since #835, and nothing reads the server's copy.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['protocol', 'tls', 'self_signed'] as $column) {
            if (Schema::hasColumn('lobby_server', $column)) {
                Schema::table('lobby_server', function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }

    public function down(): void
    {
        Schema::table('lobby_server', function (Blueprint $table) {
            if (! Schema::hasColumn('lobby_server', 'protocol')) {
                $table->string('protocol', 16)->nullable();
            }
            if (! Schema::hasColumn('lobby_server', 'tls')) {
                $table->string('tls', 8)->nullable();
            }
            if (! Schema::hasColumn('lobby_server', 'self_signed')) {
                $table->boolean('self_signed')->default(false);
            }
        });
    }
};
