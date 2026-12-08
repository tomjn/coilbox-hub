<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Skin listings (#974), in the shape of `widget`. A listing names a Coilbox
 * skin by its GitHub repo. The hub never stores the skin's files, only what it
 * read from `skin.json` at the last fetch.
 *
 * `source_key` is the SHA-256 of the repo in lower case under a unique index,
 * because GitHub repo names ignore case. `state` is `listed` or `removed`, and
 * a removed listing keeps its row, so its repo stays taken.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('skin', function (Blueprint $table) {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_bin';
            }
            $table->char('id', 36)->primary();
            $table->text('source_repo');
            $table->char('source_key', 64)->unique('skin_source_key_idx');
            $table->text('title');
            $table->text('description')->nullable();
            $table->text('author')->nullable();
            $table->text('licence')->nullable();
            $table->text('image_path')->nullable();
            $table->text('image_hash')->nullable();
            $table->string('image_staged_tier', 8)->nullable();
            $table->char('owner_user_id', 36)->nullable();
            $table->string('state', 16)->default('listed');
            $table->char('sha256', 64)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->text('etag')->nullable();
            $table->dateTime('fetched_at', 6)->nullable();
            $table->text('fetch_error')->nullable();
            $table->dateTime('fetch_error_at', 6)->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('updated_at', 6);
            $table->index(['state', 'created_at'], 'skin_listed_idx');
            $table->index('owner_user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('skin');
    }
};
