<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A lobby server's map service (#1034): an API that answers
 * `find?category=map&springname=<name>` in the springfiles format. The URL
 * belongs to the server, not to one of its addresses. Null until a moderator
 * sets it. 512 characters matches the website and Discord columns.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lobby_server', function (Blueprint $table) {
            $table->string('map_service_url', 512)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lobby_server', function (Blueprint $table) {
            $table->dropColumn('map_service_url');
        });
    }
};
