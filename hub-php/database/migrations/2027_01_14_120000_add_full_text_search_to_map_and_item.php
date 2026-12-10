<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Full text search for `/maps`, `/api/v1/maps` and the gallery (#989).
 *
 * `map` and `item` are `utf8mb4_bin`, which would make a full text index case
 * sensitive. So each table gets a stored column of the text it is searched by,
 * in a collation that ignores case and accents, and the index is on that.
 * Underscores become spaces, because the index keeps `Comet_Catcher` as one word.
 *
 * `map.author_names` holds the names of the people a map credits, written by
 * `AuthorNames::store`. `php artisan maps:author-names` fills it for maps
 * stored before.
 *
 * SQLite, which the tests run on locally, has no full text index. It gets the
 * columns and searches them with `like`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            DB::statement('alter table map add column author_names text');
            // SQLite cannot add a stored column to a table that exists.
            DB::statement("alter table map add column search_text text generated always as (replace(map_name || ' ' || coalesce(display_name, '') || ' ' || coalesce(description, ''), '_', ' ')) virtual");
            DB::statement("alter table item add column search_text text generated always as (replace(title || ' ' || description, '_', ' ')) virtual");

            return;
        }

        $collation = 'character set utf8mb4 collate utf8mb4_uca1400_ai_ci';
        DB::statement("alter table map add column author_names text {$collation} null,"
            ." add column search_text text {$collation} as (replace(concat_ws(' ', map_name, display_name, description), '_', ' ')) stored");
        DB::statement('alter table map add fulltext index map_search_idx (search_text, author_names)');
        DB::statement("alter table item add column search_text text {$collation} as (replace(concat_ws(' ', title, description), '_', ' ')) stored");
        DB::statement('alter table item add fulltext index item_search_idx (search_text)');
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            DB::statement('alter table map drop index map_search_idx');
            DB::statement('alter table item drop index item_search_idx');
        }
        Schema::table('map', fn ($table) => $table->dropColumn(['search_text', 'author_names']));
        Schema::table('item', fn ($table) => $table->dropColumn('search_text'));
    }
};
