<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The SHA-256 of the file a `url` source serves, when the hub knows it. Null
 * for sources an owner types in. `maps:zklib-downloads` fills it for ZK
 * Library copies, whose hash matches the archive the map's facts came from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('map_download_source', function (Blueprint $table) {
            $table->char('sha256', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('map_download_source', function (Blueprint $table) {
            $table->dropColumn('sha256');
        });
    }
};
