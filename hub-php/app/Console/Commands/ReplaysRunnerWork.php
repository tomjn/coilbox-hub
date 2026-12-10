<?php

namespace App\Console\Commands;

use App\Domain\Replays\RunnerQueue;
use App\Domain\Replays\RunnerWork;
use App\Support\Values;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * Shows the replay runner queue: how many replays each need has, the claims
 * that have not run out and the failures by reason. Can also delete every
 * failure so the replays are offered again.
 */
class ReplaysRunnerWork extends Command
{
    protected $signature = 'replays:runner-work {--failures : List every failure with its detail} {--clear-failures : Delete every failure so the replays are offered again} {--dry-run : With --clear-failures, say how many would go and delete nothing}';

    protected $description = 'Show the replay runner queue, its claims and its failures';

    public function handle(): int
    {
        if ($this->option('clear-failures')) {
            return $this->clearFailures((bool) $this->option('dry-run'));
        }

        if ($this->option('failures')) {
            return $this->listFailures();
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
            $this->line("{$claim->game_id} {$claim->user_id} ".self::shown($claim->runner)." {$claim->need} {$claim->claimed_at} {$claim->expires_at}");
        }

        $this->line('Failures:');
        $failures = DB::table('replay_work_failure')->selectRaw('reason, count(*) as total')->groupBy('reason')->pluck('total', 'reason');
        foreach (RunnerWork::REASONS as $reason) {
            $this->line($reason.' '.(int) ($failures[$reason] ?? 0));
        }

        return self::SUCCESS;
    }

    /** One line for each failure, newest first, with its detail on the line after. */
    private function listFailures(): int
    {
        foreach (DB::table('replay_work_failure')->orderByDesc('failed_at')->orderByDesc('id')->cursor() as $failure) {
            $this->line("{$failure->failed_at} {$failure->game_id} {$failure->user_id} ".self::shown($failure->runner)." {$failure->platform} {$failure->logger_version} {$failure->recorder_version} {$failure->reason}");
            if ($failure->detail !== null && $failure->detail !== '') {
                $this->line('  '.self::shown($failure->detail));
            }
        }

        return self::SUCCESS;
    }

    /**
     * Text a runner sent, made safe to print. A runner picks its own name and
     * detail, so control characters become spaces and console tags are printed
     * as they were typed.
     */
    private static function shown(string $text): string
    {
        // Null means the text is not valid UTF-8, so keep only printable ASCII.
        $plain = preg_replace('/\p{C}/u', ' ', $text) ?? preg_replace('/[^\x20-\x7E]/', '?', $text);

        return OutputFormatter::escape((string) $plain);
    }

    private function clearFailures(bool $dry): int
    {
        if ($dry) {
            $count = DB::table('replay_work_failure')->count();
            $this->line("Would delete {$count} ".($count === 1 ? 'failure' : 'failures').'.');
            $this->line('Dry run: nothing was deleted.');

            return self::SUCCESS;
        }
        // The number deleted, not a count taken before, since runners keep reporting.
        $count = DB::table('replay_work_failure')->delete();
        $this->line("Deleted {$count} ".($count === 1 ? 'failure' : 'failures').'.');

        return self::SUCCESS;
    }
}
