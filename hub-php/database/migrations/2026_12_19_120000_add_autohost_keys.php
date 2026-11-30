<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An autohost key lets a server, such as a SPADS autohost, send replays for a
 * seeder's account without signing in (#751). Only the key's hash is kept.
 *
 * A replay an autohost sends without a summary has a null `summary` until the
 * check builds one from the file.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('autohost_key', function (Blueprint $table) {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_bin';
            }
            $table->char('id', 36)->primary();
            $table->char('user_id', 36);
            $table->string('label', 100);
            $table->char('key_hash', 64)->unique('autohost_key_hash_idx');
            $table->char('created_by', 36);
            $table->dateTime('created_at', 6);
            $table->dateTime('last_used_at', 6)->nullable();
            $table->index('user_id');
        });

        Schema::table('replay', function (Blueprint $table) {
            $table->longText('summary')->nullable()->change();
        });
        Schema::table('replay_refusal', function (Blueprint $table) {
            $table->longText('summary')->nullable()->change();
        });
    }

    public function down(): void
    {
        DB::table('replay')->whereNull('summary')->update(['summary' => '{}']);
        DB::table('replay_refusal')->whereNull('summary')->update(['summary' => '{}']);
        Schema::table('replay_refusal', function (Blueprint $table) {
            $table->longText('summary')->nullable(false)->change();
        });
        Schema::table('replay', function (Blueprint $table) {
            $table->longText('summary')->nullable(false)->change();
        });

        Schema::dropIfExists('autohost_key');
    }
};
