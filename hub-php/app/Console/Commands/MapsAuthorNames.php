<?php

namespace App\Console\Commands;

use App\Domain\Maps\AuthorNames;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Sets `map.author_names`, the credited people's names search reads (#989).
 * Storing a map's facts and merging authors keep it, so this is for maps
 * stored before the column existed or by a release that did not write it.
 */
class MapsAuthorNames extends Command
{
    protected $signature = 'maps:author-names {--dry-run : List the maps that would change and write nothing}';

    protected $description = 'Set the names of the people each map credits, which search reads';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $ids = array_map('strval', DB::table('map')->orderBy('id')->pluck('id')->all());
        $changed = AuthorNames::store($ids, $dry);
        $names = DB::table('map')->whereIn('id', array_keys($changed))->pluck('map_name', 'id')->all();
        foreach ($changed as $id => [$old, $new]) {
            $this->line(sprintf('%s: %s to %s', $names[$id] ?? $id, $old ?? 'nothing', $new ?? 'nothing'));
        }

        $count = count($changed);
        $this->line(($dry ? 'Would change ' : 'Changed ').$count.' '.($count === 1 ? 'map' : 'maps').'.');
        if ($dry) {
            $this->line('Dry run: nothing was written.');
        }

        return 0;
    }
}
