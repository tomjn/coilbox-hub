<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A removed engine build gives up its filename and its version, so a new build
 * of the same engine version can replace it (#1026). It keeps its hash, so the
 * removed bytes cannot come back. Other kinds keep holding their names when
 * removed, so a map taken down for rights reasons cannot be uploaded again.
 */
return new class extends Migration
{
    private const NAME_LIVE = "case when state <> 'failed' and not (kind = 'engine' and state = 'removed') then 1 end";

    public function up(): void
    {
        Schema::table('archive', function (Blueprint $table) {
            $table->dropUnique('archive_filename_idx');
            $table->dropUnique('archive_name_version_idx');
        });
        Schema::table('archive', function (Blueprint $table) {
            // SQLite cannot add a stored column to a table that exists.
            $column = $table->tinyInteger('name_live')->nullable();
            DB::connection()->getDriverName() === 'sqlite' ? $column->virtualAs(self::NAME_LIVE) : $column->storedAs(self::NAME_LIVE);
        });
        Schema::table('archive', function (Blueprint $table) {
            $table->unique(['filename_lower', 'name_live'], 'archive_filename_idx');
            $table->unique(['internal_name', 'version', 'platform', 'name_live'], 'archive_name_version_idx');
        });
    }

    public function down(): void
    {
        Schema::table('archive', function (Blueprint $table) {
            $table->dropUnique('archive_filename_idx');
            $table->dropUnique('archive_name_version_idx');
        });
        Schema::table('archive', function (Blueprint $table) {
            $table->dropColumn('name_live');
        });
        Schema::table('archive', function (Blueprint $table) {
            $table->unique(['filename_lower', 'live'], 'archive_filename_idx');
            $table->unique(['internal_name', 'version', 'platform', 'live'], 'archive_name_version_idx');
        });
    }
};
