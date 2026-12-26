<?php

namespace App\Console\Commands;

use App\Domain\Skins\SkinRefetch;

/**
 * Reads every listed skin's `skin.json` again (#976). The scheduler runs it
 * every day, one listing after another, as `widgets:fetch` does.
 */
class SkinsFetch extends ListingsFetch
{
    protected $signature = 'skins:fetch {--dry-run : Say how many skins would be fetched and fetch nothing}';

    protected $description = 'Fetch every listed skin\'s skin.json again';

    public function handle(SkinRefetch $refetch): int
    {
        return $this->fetchListed('skin', $refetch->fetch(...));
    }
}
