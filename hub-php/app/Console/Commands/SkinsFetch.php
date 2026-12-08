<?php

namespace App\Console\Commands;

use App\Domain\Skins\SkinRefetch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reads every listed skin's `skin.json` again (#976). The scheduler runs it
 * every day, one listing after another, as `widgets:fetch` does.
 */
class SkinsFetch extends Command
{
    protected $signature = 'skins:fetch {--dry-run : Say how many skins would be fetched and fetch nothing}';

    protected $description = 'Fetch every listed skin\'s skin.json again';

    public function handle(SkinRefetch $refetch): int
    {
        $ids = DB::table('skin')->where('state', 'listed')->orderBy('id')->pluck('id');
        if ($this->option('dry-run')) {
            $this->line(sprintf('Would fetch %d listed skins.', $ids->count()));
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
