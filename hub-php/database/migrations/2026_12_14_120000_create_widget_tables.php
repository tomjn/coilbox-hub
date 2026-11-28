<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Widget listings (#710). A listing names a single file LuaUI widget that its
 * author hosts, by the address in the file's `@updateURL` header. The hub
 * never stores the file, only what it saw at the last fetch.
 *
 * `state` is `listed` or `removed`. A removed listing keeps its row, so its
 * page and the API answer 404 while the source address stays known.
 *
 * `fetch_error_at` is when fetches began failing, the first failure after the
 * last good fetch. The page says the source could not be reached since then,
 * so a refetch that fails again keeps the time and replaces only the error.
 *
 * The image columns match the game pictures (`logo_path`, `logo_hash` and
 * `logo_staged_tier`), so #713 can store an upload the same way.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('widget', function (Blueprint $table) {
            self::binary($table);
            $table->char('id', 36)->primary();
            $table->text('source_url');
            $table->text('title');
            $table->text('description')->nullable();
            $table->text('author');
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
            $table->index(['state', 'created_at'], 'widget_listed_idx');
            $table->index('owner_user_id');
        });

        Schema::create('widget_game', function (Blueprint $table) {
            self::binary($table);
            $table->char('widget_id', 36);
            $table->char('game_id', 36);
            $table->primary(['widget_id', 'game_id']);
            $table->index('game_id');
            $table->foreign('widget_id')->references('id')->on('widget')->cascadeOnDelete();
            $table->foreign('game_id')->references('id')->on('game')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('widget_game');
        Schema::dropIfExists('widget');
    }

    private static function binary(Blueprint $table): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_bin';
        }
    }
};
