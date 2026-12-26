<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/** What `widgets:fetch` and `skins:fetch` share: every listed row of a table, fetched one after another. */
abstract class ListingsFetch extends Command
{
    /** @param  callable(string): ?array{ok: bool, message: string}  $fetch */
    protected function fetchListed(string $table, callable $fetch): int
    {
        $ids = DB::table($table)->where('state', 'listed')->orderBy('id')->pluck('id');
        if ($this->option('dry-run')) {
            $this->line(sprintf('Would fetch %d listed %s.', $ids->count(), $table.'s'));
            $this->line('Dry run: nothing was fetched or written.');

            return self::SUCCESS;
        }
        $fetched = 0;
        $failed = 0;
        $errors = 0;
        foreach ($ids as $id) {
            try {
                $answer = $fetch((string) $id);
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
