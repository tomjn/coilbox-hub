<?php

namespace App\Domain\Moderation;

use App\Domain\Mirrors\MirrorRequests;
use App\Domain\Widgets\WidgetOwnership;
use App\Supabase\Client;
use App\Supabase\Supabase;
use App\Supabase\SupabaseException;
use Illuminate\Database\QueryException;

/**
 * How much is waiting in each queue, for the counts on the moderation bar.
 * Only pages a moderator has already been let into draw the bar, so this
 * reads nothing for anybody else. A count that fails to read is left out
 * rather than shown as nothing waiting.
 */
final class Waiting
{
    /**
     * Keyed by the bar's section ids, see `ModerationController::SECTIONS`.
     *
     * @return array<string, int>
     */
    public static function counts(Client $moderator): array
    {
        $counts = [];
        $count = function (string $section, callable $read) use (&$counts) {
            try {
                $counts[$section] = (int) $read();
            } catch (SupabaseException|QueryException) {
                // Left out, so the bar shows no number rather than a wrong one.
            }
        };

        $count('reports', fn () => $moderator->from('report')->select('id', 'exact', head: true)->is('handled_at', null)->getWithCount()['count']);
        $count('pictures', fn () => Supabase::admin()->from('asset')->select('id', 'exact', head: true)->eq('moderation', 'pending')->getWithCount()['count']);
        $count('ownership', fn () => $moderator->from('game_ownership_request')->select('id', 'exact', head: true)->eq('state', 'open')->getWithCount()['count']
            + $moderator->from('map_ownership_request')->select('id', 'exact', head: true)->eq('state', 'open')->getWithCount()['count']
            + count(WidgetOwnership::requests('open')));
        // One card per map on the maps page, so maps rather than reports.
        $count('maps', fn () => count(array_unique(array_column(
            Supabase::admin()->from('map_source_conflict')->select('map_id')->limit(MapModeration::CONFLICT_PAGE_SIZE)->get(), 'map_id'))));
        $count('mirrors', fn () => count(MirrorRequests::pending()));

        return $counts;
    }
}
