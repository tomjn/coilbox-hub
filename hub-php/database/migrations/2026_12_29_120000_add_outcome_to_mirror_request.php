<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps a request after a moderator decides it, so the person who asked can see
 * the outcome (#761). Rows that exist now are all waiting, which the default
 * covers, and a release still running without this change inserts rows that
 * land as waiting too.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mirror_request', function (Blueprint $table) {
            $table->string('state', 16)->default('waiting');
            $table->dateTime('decided_at', 6)->nullable();
            $table->char('decided_by', 36)->nullable();
            $table->text('rejection_reason')->nullable();
            $table->index('requested_by');
            // The moderation queue and its count read the waiting rows, newest first.
            $table->index(['state', 'requested_at']);
        });
    }

    public function down(): void
    {
        Schema::table('mirror_request', function (Blueprint $table) {
            $table->dropIndex(['state', 'requested_at']);
            $table->dropIndex(['requested_by']);
            $table->dropColumn(['state', 'decided_at', 'decided_by', 'rejection_reason']);
        });
    }
};
