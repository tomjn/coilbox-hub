<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Sets `map.start_positions` from the start points each map holds (#987). Storing
 * a map's facts keeps it, so this is for maps stored before the column existed
 * or by a release that did not write it.
 */
class MapsStartPositions extends Command
{
    protected $signature = 'maps:start-positions {--dry-run : List the maps that would change and write nothing}';

    protected $description = 'Set each map\'s start position count from its stored start points';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $counts = DB::table('map_point')->where('kind', 'start')->groupBy('map_id')
            ->selectRaw('map_id, count(*) as n')->pluck('n', 'map_id')->all();

        $changed = 0;
        foreach (DB::table('map')->orderBy('id')->get(['id', 'map_name', 'start_positions']) as $map) {
            $count = (int) ($counts[$map->id] ?? 0);
            if ($count === (int) $map->start_positions) {
                continue;
            }
            $changed++;
            $this->line(sprintf('%s: %d to %d', $map->map_name, $map->start_positions, $count));
            if (! $dry) {
                DB::table('map')->where('id', $map->id)->update(['start_positions' => $count]);
            }
        }

        $this->line(($dry ? 'Would change ' : 'Changed ').$changed.' '.($changed === 1 ? 'map' : 'maps').'.');
        if ($dry) {
            $this->line('Dry run: nothing was written.');
        }

        return 0;
    }
}
