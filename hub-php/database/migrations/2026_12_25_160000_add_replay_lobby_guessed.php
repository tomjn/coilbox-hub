<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a replay's lobby server was worked out from its game rather than
 * named by a sender (#847). Replays shared before #789 have no sender who named
 * one, so `php artisan replays:guess-lobby-servers` gives them one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('replay', function (Blueprint $table) {
            $table->boolean('lobby_guessed')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('replay', function (Blueprint $table) {
            $table->dropColumn('lobby_guessed');
        });
    }
};
