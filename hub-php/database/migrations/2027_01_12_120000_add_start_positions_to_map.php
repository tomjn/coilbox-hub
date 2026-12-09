<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How many start positions each map has, kept on the map so `/maps` can filter
 * and sort by it without counting `map_point` on every view (#987). Storing a
 * map's facts writes it. A map the live release stores before the new one is up
 * keeps 0, so `php artisan maps:start-positions` sets those after the deploy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('map', function (Blueprint $table) {
            $table->integer('start_positions')->default(0);
        });

        DB::table('map')->update(['start_positions' => DB::raw(
            "(select count(*) from map_point where map_point.map_id = map.id and map_point.kind = 'start')"
        )]);
    }

    public function down(): void
    {
        Schema::table('map', function (Blueprint $table) {
            $table->dropColumn('start_positions');
        });
    }
};
