<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every area moved off Supabase, and the hub no longer asks which database
 * holds one (#603).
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
