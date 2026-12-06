<?php

namespace App\Console\Commands;

use App\Domain\Replays\MapDrawings;
use App\Domain\Replays\ReplayChecks;
use App\Domain\Replays\ReplayException;
use App\Domain\Replays\ReplayPageFacts;
use App\Domain\Replays\ReplayReader;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Reads listed replays' files again for what players drew on the map (#899):
 * replays checked before the check kept drawings.
 */
class ReplaysMapDrawings extends Command
{
    protected $signature = 'replays:map-drawings {game_id? : One replay, else every one checked before drawings were kept} {--dry-run : List the replays and write nothing}';

    protected $description = 'Keep what players drew on the map for listed replays, from their files';

    public function handle(ReplayReader $reader): int
    {
        $dry = (bool) $this->option('dry-run');
        $query = DB::table('replay')->where('state', 'listed')->orderBy('game_id');
        if ($this->argument('game_id') !== null) {
            $query->where('game_id', (string) $this->argument('game_id'));
        } else {
            $query->whereNull('drawings_at');
        }

        $written = $failed = 0;
        foreach ($query->get() as $row) {
            if ($dry) {
                $this->line("{$row->game_id} {$row->map}");
                $written++;

                continue;
            }
            try {
                $bytes = ReplayChecks::fetch($row);
                if (hash('sha256', $bytes) !== $row->sha256) {
                    throw new RuntimeException('The mirror gave a different file.');
                }
                $count = MapDrawings::write($row->game_id, $reader->readBytes($bytes), ReplayPageFacts::mapSize((string) $row->map));
                $this->line("{$row->game_id}: {$count}".($count === 1 ? ' drawing' : ' drawings'));
                $written++;
            } catch (RuntimeException|ReplayException $e) {
                $this->error("{$row->game_id}: {$e->getMessage()}");
                $failed++;
            }
        }
        $this->line(($dry ? 'Would read ' : 'Read ').$written.($written === 1 ? ' replay' : ' replays').($failed > 0 ? ", {$failed} failed" : '').'.');
        if ($dry) {
            $this->line('Dry run: nothing was written.');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
