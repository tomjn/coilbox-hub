<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Reports on skin listings, and what moderators did to a listing (#978). A
 * report names an item, a map, a replay or a skin, and one on a skin has `kind`
 * `skin`. `skin_decision` keeps every removal and restore for the trail, because
 * the listing itself only holds the state it is in now.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('report', function (Blueprint $table) {
            $table->char('skin_id', 36)->nullable();
            $table->index('skin_id', 'report_skin_idx');
            $table->foreign('skin_id')->references('id')->on('skin')->cascadeOnDelete();
        });
        Schema::create('skin_decision', function (Blueprint $table) {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_bin';
            }
            $table->id();
            $table->char('skin_id', 36);
            $table->string('action', 16);
            $table->char('actor', 36)->nullable();
            $table->dateTime('at', 6)->index();
            $table->foreign('skin_id')->references('id')->on('skin')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('skin_decision');
        Schema::table('report', function (Blueprint $table) {
            $table->dropForeign(['skin_id']);
            $table->dropIndex('report_skin_idx');
            $table->dropColumn('skin_id');
        });
    }
};
