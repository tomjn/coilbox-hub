<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every area moved off Supabase, and since #888 nothing asks which database
 * holds one (#603). The table outlived that release so the release before it
 * kept working while #888 deployed.
 *
 * `down()` puts it back with every area in MariaDB, which is what a release
 * from before #888 needs to run.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('data_move');
    }

    public function down(): void
    {
        Schema::create('data_move', function (Blueprint $table) {
            $table->string('area', 32)->primary();
            $table->string('state', 16);
            $table->dateTime('changed_at', 6);
        });
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        foreach (['games', 'items', 'maps', 'mirrors', 'pictures', 'signin', 'tokens'] as $area) {
            DB::table('data_move')->insert(['area' => $area, 'state' => 'mariadb', 'changed_at' => $now]);
        }
    }
};
