<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Anonymous usage counts. `period` is `day` or `week`, and `period_start` is
 * the UTC date or the Monday of the ISO week.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('app_usage', function (Blueprint $table) {
            $table->string('period', 4);
            $table->date('period_start');
            $table->string('version', 20);
            $table->unsignedInteger('count')->default(0);
            $table->primary(['period', 'period_start', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('app_usage');
    }
};
