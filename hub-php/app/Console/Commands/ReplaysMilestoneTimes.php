<?php

namespace App\Console\Commands;

use App\Domain\Replays\MilestoneTimes;
use App\Domain\Replays\ReplayAnalyses;
use App\Domain\Replays\ReplayPage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Keeps milestone times (#805) for analyses kept before they were, working out
 * the analysis facts again where they lack each team's first finishes or the
 * units allies gave it (#807). Also drops the times of replays no longer
 * listed.
 */
class ReplaysMilestoneTimes extends Command
{
    protected $signature = 'replays:milestone-times {game_id? : One replay to do again, else every one with an analysis} {--dry-run : List the replays and write nothing}';

    protected $description = 'Keep the milestone times of analysed replays for the map pages';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        if ($this->argument('game_id') !== null) {
            $ids = collect([(string) $this->argument('game_id')]);
        } else {
            $analysed = DB::table('replay_analysis as a')->join('replay as r', 'r.game_id', '=', 'a.game_id')->where('r.state', 'listed')->pluck('a.game_id');
            $stale = DB::table('replay_unit_first as f')->distinct()
                ->whereNotExists(fn ($q) => $q->from('replay as r')->whereColumn('r.game_id', 'f.game_id')->where('r.state', 'listed'))->pluck('f.game_id');
            $ids = $analysed->merge($stale)->unique()->sort()->values();
        }

        $failed = 0;
        foreach ($ids as $id) {
            $facts = ReplayPage::facts($id);
            $old = DB::table('replay_analysis')->where('game_id', $id)->exists() && ! isset($facts['firsts'], $facts['given']);
            if ($dry) {
                $this->line($id.($old ? ' (facts to work out again)' : ''));

                continue;
            }
            // Working the facts out again keeps the times too.
            if ($old && ReplayAnalyses::writeFacts($id)) {
                $this->line($id.' (facts worked out again)');

                continue;
            }
            if ($old) {
                $this->error("{$id}: the analysis log does not read, so it has no milestone times");
                $failed++;
            }
            MilestoneTimes::refresh($id);
            $this->line($id);
        }
        $this->line(($dry ? 'Would do ' : 'Did ').$ids->count().($ids->count() === 1 ? ' replay.' : ' replays.'));
        if ($dry) {
            $this->line('Dry run: nothing was written.');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
