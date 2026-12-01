<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a lobby server's TLS certificate is self-signed (#810). Coilbox
 * refuses such a certificate unless it is told to accept it, so a server added
 * from `GET /api/v1/lobby-servers` needs to be told.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lobby_server', function (Blueprint $table) {
            $table->boolean('self_signed')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('lobby_server', function (Blueprint $table) {
            $table->dropColumn('self_signed');
        });
    }
};
