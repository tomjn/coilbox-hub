<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Tables for the replay runner queue. A runner key lets a program on a spare
 * computer ask for replays that need an analysis or a track. A claim holds a
 * replay for one runner, and a failure records a run that did not finish.
 * None of them has a foreign key to `replay`. A removed replay keeps its `replay`
 * row in state `removed`, so nothing deletes its claim and failure rows for us.
 * `RunnerWork::forgetReplay` deletes them by hand.
 */
return new class extends Migration
{
    public function up(): void
    {
        $charset = function (Blueprint $table) {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_bin';
            }
        };

        Schema::create('runner_key', function (Blueprint $table) use ($charset) {
            $charset($table);
            $table->char('id', 36)->primary();
            $table->char('user_id', 36);
            $table->string('label', 100);
            $table->char('key_hash', 64)->unique('runner_key_hash_idx');
            $table->dateTime('created_at', 6);
            $table->dateTime('last_used_at', 6)->nullable();
            $table->index('user_id');
        });

        Schema::create('replay_work_claim', function (Blueprint $table) use ($charset) {
            $charset($table);
            $table->char('game_id', 32)->primary();
            $table->char('id', 36)->unique('replay_work_claim_id_idx');
            $table->char('user_id', 36);
            $table->string('runner', 100);
            $table->string('platform', 16);
            $table->unsignedInteger('logger_version');
            $table->unsignedInteger('recorder_version');
            $table->string('need', 16);
            $table->dateTime('claimed_at', 6);
            $table->dateTime('expires_at', 6);
            $table->index(['user_id', 'expires_at']);
        });

        Schema::create('replay_work_failure', function (Blueprint $table) use ($charset) {
            $charset($table);
            $table->id();
            $table->char('game_id', 32);
            $table->char('user_id', 36);
            $table->string('runner', 100);
            $table->string('platform', 16);
            $table->unsignedInteger('logger_version');
            $table->unsignedInteger('recorder_version');
            $table->string('reason', 16);
            $table->text('detail')->nullable();
            $table->dateTime('failed_at', 6);
            $table->index('game_id');
            $table->index(['user_id', 'runner']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('replay_work_failure');
        Schema::dropIfExists('replay_work_claim');
        Schema::dropIfExists('runner_key');
    }
};
