<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Whether a map has a page, a card and an API entry (#986). It replaces the
 * `asset_licence` row that a takedown used to be, which every listing had to
 * read and work out a rule from. A map a per map licence row permits nothing
 * for starts out unlisted, so visitors see no change. The row and its notes stay
 * as the record of the August 2026 decision.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('map', function (Blueprint $table) {
            $table->boolean('listed')->default(true);
            $table->index('listed', 'map_listed_idx');
        });

        DB::table('map')
            ->whereIn('map_name', DB::table('asset_licence')
                ->select('map_name')
                ->whereNotNull('map_name')
                ->where('redistribute_extracted', '<>', 'allowed')
                ->where('redistribute_rendered', '<>', 'allowed'))
            ->update(['listed' => false]);
    }

    public function down(): void
    {
        Schema::table('map', function (Blueprint $table) {
            $table->dropIndex('map_listed_idx');
            $table->dropColumn('listed');
        });
    }
};
