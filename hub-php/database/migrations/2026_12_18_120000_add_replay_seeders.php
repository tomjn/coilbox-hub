<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * People in `replay_seeder` may send replays of matches they were not in, to
 * give the hub data for common maps. `replay_sender.seeded` marks a sender
 * whose name was not checked against the match because they held the grant.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('replay_seeder', function (Blueprint $table) {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_bin';
            }
            $table->char('user_id', 36)->primary();
            $table->char('granted_by', 36);
            $table->dateTime('granted_at', 6);
        });

        Schema::table('replay_sender', function (Blueprint $table) {
            $table->boolean('seeded')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('replay_sender', function (Blueprint $table) {
            $table->dropColumn('seeded');
        });

        Schema::dropIfExists('replay_seeder');
    }
};
