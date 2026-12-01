<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a lobby server's public page shows (#808). Moderators set every field.
 * The picture columns match a widget listing's: a path in the staging store
 * and the hash of its bytes.
 */
return new class extends Migration
{
    private const COLUMNS = ['description', 'website', 'discord', 'protocol', 'tls', 'listed', 'icon_path', 'icon_hash', 'banner_path', 'banner_hash'];

    public function up(): void
    {
        Schema::table('lobby_server', function (Blueprint $table) {
            $table->text('description')->nullable();
            $table->string('website', 512)->nullable();
            $table->string('discord', 512)->nullable();
            // Keys of LobbyServerPages::PROTOCOLS and ::TLS. Null until somebody says.
            $table->string('protocol', 16)->nullable();
            $table->string('tls', 8)->nullable();
            // Off hides the server from `/servers`. Its page still opens.
            $table->boolean('listed')->default(true);
            $table->string('icon_path', 255)->nullable();
            $table->char('icon_hash', 64)->nullable();
            $table->string('banner_path', 255)->nullable();
            $table->char('banner_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lobby_server', function (Blueprint $table) {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
