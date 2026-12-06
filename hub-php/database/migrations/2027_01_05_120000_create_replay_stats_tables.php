<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Match stats files from Coilbox and the replay runners (#900). Every one sent
 * is a row in `replay_stats_submission` until its check decides it. The one a
 * replay keeps is in `replay_stats`. Both hold the file as sent, gzip and all.
 *
 * Only new tables, so the live release keeps working while this runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('replay_stats_submission', function (Blueprint $table) {
            self::binary($table);
            $table->id();
            $table->char('game_id', 32);
            $table->char('user_id', 36);
            // The stats_version the sender gave. The file must say the same.
            $table->unsignedInteger('stats_version');
            // Of the gzip bytes as sent.
            $table->char('sha256', 64);
            $table->unsignedInteger('size');
            // The file while it waits for its check. Cleared once checked, as the kept one is copied to replay_stats.
            $table->binary('file')->nullable();
            // checking, kept, older (passed, but the replay keeps a newer file) or refused.
            $table->string('state', 8);
            // A short code for a refusal, such as count_mismatch.
            $table->string('reason', 32)->nullable();
            $table->text('detail')->nullable();
            $table->dateTime('sent_at', 6);
            $table->dateTime('checked_at', 6)->nullable();
            $table->index(['game_id', 'state']);
            $table->foreign('game_id')->references('game_id')->on('replay')->cascadeOnDelete();
        });

        Schema::create('replay_stats', function (Blueprint $table) {
            self::binary($table);
            $table->char('game_id', 32)->primary();
            $table->unsignedInteger('stats_version');
            $table->unsignedBigInteger('submission_id');
            $table->char('sha256', 64);
            $table->unsignedInteger('size');
            // The gzip file as Coilbox wrote it.
            $table->binary('file');
            $table->dateTime('kept_at', 6);
            $table->foreign('game_id')->references('game_id')->on('replay')->cascadeOnDelete();
            $table->foreign('submission_id')->references('id')->on('replay_stats_submission')->cascadeOnDelete();
        });

        // Laravel makes a binary column a BLOB, which holds 64 KB. A measured file is 54 KB already.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE replay_stats_submission MODIFY file LONGBLOB NULL');
            DB::statement('ALTER TABLE replay_stats MODIFY file LONGBLOB NOT NULL');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('replay_stats');
        Schema::dropIfExists('replay_stats_submission');
    }

    private static function binary(Blueprint $table): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $table->charset = 'utf8mb4';
            $table->collation = 'utf8mb4_bin';
        }
    }
};
