<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A replay runner's sign in from its terminal (#892). The runner holds the
 * device code, the hub keeps its hash. The owner types the user code on
 * `/add-runner` and approves or refuses. `user_id` is set when the owner answers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('runner_login', function (Blueprint $table) {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_bin';
            }
            $table->char('id', 36)->primary();
            $table->char('device_hash', 64)->unique('runner_login_device_idx');
            $table->char('user_code', 8)->unique('runner_login_user_code_idx');
            $table->string('runner', 100);
            $table->string('platform', 16);
            $table->unsignedInteger('logger_version');
            $table->unsignedInteger('recorder_version');
            // pending, approved, denied, or handed while the key is being made.
            $table->string('state', 16);
            $table->char('user_id', 36)->nullable();
            $table->dateTime('created_at', 6);
            $table->dateTime('expires_at', 6);
            $table->index('expires_at');
            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('runner_login');
    }
};
