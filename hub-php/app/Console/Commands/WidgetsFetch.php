<?php

namespace App\Console\Commands;

use App\Domain\Widgets\WidgetRefetch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Fetches every listed widget's address again (#712). The scheduler runs it
 * every day. It fetches them one after another here rather than as queued
 * jobs, so it needs only the scheduler's cron entry.
 */
class WidgetsFetch extends Command
{
    protected $signature = 'widgets:fetch {--dry-run : Say how many widgets would be fetched and fetch nothing}';

    protected $description = 'Fetch every listed widget from its source address again';

    public function handle(WidgetRefetch $refetch): int
    {
        $ids = DB::table('widget')->where('state', 'listed')->orderBy('id')->pluck('id');
        if ($this->option('dry-run')) {
            $this->line(sprintf('Would fetch %d listed widgets.', $ids->count()));
            $this->line('Dry run: nothing was fetched or written.');

            return self::SUCCESS;
        }
        $fetched = 0;
        $failed = 0;
        $errors = 0;
        foreach ($ids as $id) {
            try {
                $answer = $refetch->fetch((string) $id);
            } catch (Throwable $e) {
                // One listing must not leave the rest unfetched.
                report($e);
                $this->error($id.': '.$e->getMessage());
                $errors++;

                continue;
            }
            // Taken down since the list was read.
            if ($answer === null) {
                continue;
            }
            if ($answer['ok']) {
                $fetched++;
            } else {
                $failed++;
                $this->line($id.': '.$answer['message']);
            }
        }
        $this->line(sprintf('Fetched: %d. Could not be read: %d. Errors: %d.', $fetched, $failed, $errors));

        return $errors === 0 ? self::SUCCESS : self::FAILURE;
    }
}
