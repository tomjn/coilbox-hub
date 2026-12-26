<?php

namespace App\Console\Commands;

use App\Domain\Replays\ReplayChecks;
use App\Domain\Replays\ReplayException;
use App\Domain\Replays\ReplayPageFacts;
use App\Domain\Replays\ReplayReader;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Reads listed replays' files again for what the replay page draws (#667):
 * replays checked before the page's facts were kept, and replays with no order
 * heat because the catalogue did not have their map then. `--server` reads
 * the replays that may be a server's, whose teams have no samples, for the
 * first game over report the analysis check needs (#960), the ones with
 * that report whose length still runs past it (#962), and the ones with one
 * sample per team, which may be a Beyond All Reason autohost's (#964).
 */
class ReplaysPageFacts extends Command
{
    private const FRAMES_PER_SECOND = 30;

    protected $signature = 'replays:page-facts {game_id? : One replay, else every one that needs it} {--server : Replays whose teams have no samples or one each, which may be a server\'s or an autohost\'s, and those whose length runs past the game over} {--dry-run : List the replays and write nothing}';

    protected $description = 'Fill in the replay page facts of listed replays from their files';

    public function handle(ReplayReader $reader): int
    {
        $dry = (bool) $this->option('dry-run');
        $server = (bool) $this->option('server');
        $query = DB::table('replay')->where('state', 'listed')->orderBy('game_id');
        if ($this->argument('game_id') !== null) {
            $query->where('game_id', (string) $this->argument('game_id'));
        } elseif ($server) {
            $query->where(fn ($q) => $q
                ->where(fn ($q) => $q->whereNull('server_game_over')
                    ->whereExists(fn ($q) => $q->from('replay_team')->whereColumn('replay_team.game_id', 'replay.game_id'))
                    ->whereNotExists(fn ($q) => $q->from('replay_team')->whereColumn('replay_team.game_id', 'replay.game_id')->where('replay_team.samples', '>', 0)))
                // An autohost's, listed with one sample per team as the trailer counts them (#964).
                ->orWhere(fn ($q) => $q->whereNull('server_game_over')
                    ->whereExists(fn ($q) => $q->from('replay_team')->whereColumn('replay_team.game_id', 'replay.game_id'))
                    ->whereNotExists(fn ($q) => $q->from('replay_team')->whereColumn('replay_team.game_id', 'replay.game_id')->where('replay_team.samples', '<>', 1)))
                // Listed with the header's length, which is more than a second past the report.
                ->orWhereRaw('duration * ? > server_game_over', [self::FRAMES_PER_SECOND]));
        } else {
            $query->where(fn ($q) => $q->whereNull('page_facts_at')->orWhereNull('order_heat'));
        }

        $written = $failed = 0;
        foreach ($query->get() as $row) {
            $mapSize = ReplayPageFacts::mapSize((string) $row->map);
            // Read again only for something new: heat needs the map's size.
            if ($row->page_facts_at !== null && $row->order_heat === null && $mapSize === null && $this->argument('game_id') === null && ! $server) {
                continue;
            }
            if ($dry) {
                $this->line("{$row->game_id} {$row->map}".($mapSize === null ? ' (no map size, so no heat)' : ''));
                $written++;

                continue;
            }
            try {
                $bytes = ReplayChecks::fetch($row);
                if (hash('sha256', $bytes) !== $row->sha256) {
                    throw new RuntimeException('The mirror gave a different file.');
                }
                ReplayPageFacts::write($row->game_id, $reader->readBytes($bytes), $mapSize);
                $this->line("{$row->game_id}: written".($mapSize === null ? ', no heat without the map size' : ''));
                $written++;
            } catch (RuntimeException|ReplayException|ConnectionException $e) {
                $this->error("{$row->game_id}: {$e->getMessage()}");
                $failed++;
            }
        }
        $this->line(($dry ? 'Would write ' : 'Wrote ').$written.($written === 1 ? ' replay' : ' replays').($failed > 0 ? ", {$failed} failed" : '').'.');
        if ($dry) {
            $this->line('Dry run: nothing was written.');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
