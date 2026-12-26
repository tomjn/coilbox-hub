<?php

namespace App\Console\Commands;

use App\Domain\Widgets\WidgetRefetch;

/**
 * Fetches every listed widget's address again (#712). The scheduler runs it
 * every day. It fetches them one after another here rather than as queued
 * jobs, so it needs only the scheduler's cron entry.
 */
class WidgetsFetch extends ListingsFetch
{
    protected $signature = 'widgets:fetch {--dry-run : Say how many widgets would be fetched and fetch nothing}';

    protected $description = 'Fetch every listed widget from its source address again';

    public function handle(WidgetRefetch $refetch): int
    {
        return $this->fetchListed('widget', $refetch->fetch(...));
    }
}
