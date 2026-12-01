<?php

namespace App\Console\Commands;

use App\Domain\Replays\Players;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Builds the players from replays (#792): every listed replay sent with a
 * lobby address, and any replay still holding players that is no longer listed.
 * Safe to run again.
 */
class ReplaysPlayers extends Command
{
    protected $signature = 'replays:players {game_id? : One replay to count again, else every one that may hold players} {--dry-run : List the replays and write nothing}';

    protected $description = 'Work out the players in shared replays, by lobby server and account number';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        if ($this->argument('game_id') !== null) {
            $ids = collect([(string) $this->argument('game_id')]);
        } else {
            $listed = DB::table('replay')->where('state', 'listed')->whereNotNull('lobby_host')->pluck('game_id');
            $stale = DB::table('player_replay as p')
                ->whereNotExists(fn ($q) => $q->from('replay as r')->whereColumn('r.game_id', 'p.game_id')->where('r.state', 'listed'))
                ->distinct()->pluck('p.game_id');
            $ids = $listed->merge($stale)->unique()->sort()->values();
        }

        foreach ($ids as $id) {
            if (! $dry) {
                Players::refresh($id);
            }
            $this->line($id);
        }
        $this->line(($dry ? 'Would count ' : 'Counted ').$ids->count().($ids->count() === 1 ? ' replay.' : ' replays.'));
        if ($dry) {
            $this->line('Dry run: nothing was written.');
        } else {
            $this->line('Players: '.DB::table('player')->count().'.');
        }

        return self::SUCCESS;
    }
}
