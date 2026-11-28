<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One listing per source address (#711). `source_url` is text, which MariaDB
 * cannot index whole, so `source_key` holds its SHA-256 under a unique index.
 * A removed listing keeps its key, so its address stays taken.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('widget', function (Blueprint $table) {
            $table->char('source_key', 64)->nullable()->after('source_url');
        });
        foreach (DB::table('widget')->get(['id', 'source_url']) as $row) {
            DB::table('widget')->where('id', $row->id)->update(['source_key' => hash('sha256', (string) $row->source_url)]);
        }
        Schema::table('widget', function (Blueprint $table) {
            $table->unique('source_key', 'widget_source_key_idx');
        });
    }

    public function down(): void
    {
        Schema::table('widget', function (Blueprint $table) {
            $table->dropUnique('widget_source_key_idx');
            $table->dropColumn('source_key');
        });
    }
};
