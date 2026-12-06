<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The icons the engine draws for units on a zoomed out map (#896). Each unit
 * names its icon type, `game_icon_type` holds the game's icon types with their
 * sizes, and an icon type's picture is an `asset` row keyed on `icon_type`.
 *
 * Only new nullable columns, a new table and a new index, so the live release
 * keeps working while this runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('game_unit', function (Blueprint $table) {
            $table->string('icon_type', 255)->nullable();
        });

        Schema::create('game_icon_type', function (Blueprint $table) {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_bin';
            }
            $table->id();
            $table->char('game_id', 36);
            $table->string('name', 255);
            $table->double('size');
            $table->unique(['game_id', 'name'], 'game_icon_type_identity_idx');
            $table->foreign('game_id')->references('id')->on('game')->cascadeOnDelete();
        });

        // A null in any column skips a MariaDB unique index, so this covers
        // only icon rows, as the unit, faction and map indexes do.
        Schema::table('asset', function (Blueprint $table) {
            $table->string('icon_type', 255)->nullable();
            $table->unique(['game', 'icon_type', 'variant'], 'asset_icon_identity_idx');
        });
    }

    public function down(): void
    {
        Schema::table('asset', function (Blueprint $table) {
            $table->dropUnique('asset_icon_identity_idx');
            $table->dropColumn('icon_type');
        });
        Schema::dropIfExists('game_icon_type');
        Schema::table('game_unit', function (Blueprint $table) {
            $table->dropColumn('icon_type');
        });
    }
};
