<?php

namespace App\Console\Commands;

use App\Data\Values;
use App\Domain\Replays\RunnerQueue;
use App\Domain\Replays\RunnerWork;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Shows the replay runner queue: how many replays each need has, the claims
 * that have not run out and the failures by reason. Can also delete every
 * failure so the replays are offered again.
 */
class ReplaysRunnerWork extends Command
{
    protected $signature = 'replays:runner-work {--clear-failures : Delete every failure so the replays are offered again} {--dry-run : With --clear-failures, say how many would go and delete nothing}';

    protected $description = 'Show the replay runner queue, its claims and its failures';

    public function handle(): int
    {
        if ($this->option('clear-failures')) {
            return $this->clearFailures((bool) $this->option('dry-run'));
        }

        $this->line('Needs:');
        foreach (RunnerQueue::counts() as $need => $count) {
            $this->line("{$need} {$count}");
        }

        $this->line('Claims:');
        $claims = DB::table('replay_work_claim')->where('expires_at', '>', Values::now())->orderBy('claimed_at')->get();
        if ($claims->isEmpty()) {
            $this->line('No live claims.');
        }
        foreach ($claims as $claim) {
            $this->line("{$claim->game_id} {$claim->runner} {$claim->need} {$claim->expires_at}");
        }

        $this->line('Failures:');
        $failures = DB::table('replay_work_failure')->selectRaw('reason, count(*) as total')->groupBy('reason')->pluck('total', 'reason');
        foreach (RunnerWork::REASONS as $reason) {
            $this->line($reason.' '.(int) ($failures[$reason] ?? 0));
        }

        return self::SUCCESS;
    }

    private function clearFailures(bool $dry): int
    {
        $count = DB::table('replay_work_failure')->count();
        $noun = $count === 1 ? 'failure' : 'failures';
        if ($dry) {
            $this->line("Would delete {$count} {$noun}.");
            $this->line('Dry run: nothing was deleted.');

            return self::SUCCESS;
        }
        DB::table('replay_work_failure')->delete();
        $this->line("Deleted {$count} {$noun}.");

        return self::SUCCESS;
    }
}
