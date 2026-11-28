<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Adding a widget listing made the person who added it its owner (#711). A
 * listing should have no owner until a moderator approves a request (#710,
 * #713), so this clears every owner no approved request put there. Going down
 * changes nothing, because who added a listing was never recorded apart from
 * the owner.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('widget')->whereNotNull('owner_user_id')
            ->whereNotExists(fn (Builder $approved) => $approved->from('widget_ownership_request as r')
                ->whereColumn('r.widget_id', 'widget.id')
                ->whereColumn('r.requested_by', 'widget.owner_user_id')
                ->where('r.state', 'approved'))
            ->update(['owner_user_id' => null]);
    }

    public function down(): void {}
};
