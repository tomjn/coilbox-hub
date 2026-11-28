<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Requests to own a widget listing (#713). A sibling of
 * `map_ownership_request` rather than a row in it, because that table is
 * keyed to maps and authors. Moderators see both in the same queue.
 *
 * `state` is `open`, `approved` or `declined`. One open request per person
 * per widget is checked in PHP, because MariaDB has no partial indexes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('widget_ownership_request', function (Blueprint $table) {
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $table->charset = 'utf8mb4';
                $table->collation = 'utf8mb4_bin';
            }
            $table->id();
            $table->char('widget_id', 36);
            $table->char('requested_by', 36);
            $table->text('requested_by_name');
            $table->text('note')->nullable();
            $table->string('state', 16)->default('open');
            $table->char('decided_by', 36)->nullable();
            $table->dateTime('decided_at', 6)->nullable();
            $table->dateTime('created_at', 6);
            $table->index(['state', 'created_at'], 'widget_ownership_request_queue_idx');
            $table->index(['widget_id', 'requested_by']);
            $table->foreign('widget_id')->references('id')->on('widget')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('widget_ownership_request');
    }
};
