<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A firehose post about one new map that went out before its minimap did.
 * Coilbox sends a map's facts first and its pictures after, so the post is
 * edited to add the minimap once it is approved, and the row is then deleted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('firehose_map_post', function (Blueprint $table) {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_bin';
            }
            $table->char('map_id', 36)->primary();
            $table->string('message_id', 32);
            // The embed as sent, because an edit replaces the whole embed.
            $table->json('embed');
            $table->dateTime('created_at', 6);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('firehose_map_post');
    }
};
