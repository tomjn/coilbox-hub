<?php

namespace App\Domain\Moderation;

use App\Data\Client;
use App\Data\Data;
use App\Data\DataException;
use App\Domain\Mirrors\MirrorRequests;
use App\Domain\Replays\LobbyServerOwnership;
use App\Domain\Replays\PlayerClaims;
use App\Domain\Skins\SkinOwnership;
use App\Domain\Widgets\WidgetOwnership;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * How much is waiting in each queue, for the counts on the moderation bar.
 * Only pages a moderator has already been let into draw the bar, so this
 * reads nothing for anybody else. A count that fails to read is left out
 * rather than shown as nothing waiting.
 *
 * Every moderator sees the same queues, so the counts are shared and kept for
 * a minute, rather than read again on every moderation page. A decision in
 * any queue calls {@see forget()}, so the moderator who made it sees the new
 * count at once. New reports and uploads show within the minute.
 */
final class Waiting
{
    private const KEY = 'moderation:waiting';

    public const SECONDS = 60;

    /**
     * Keyed by the bar's section ids, see `ModerationController::SECTIONS`.
     *
     * @return array<string, int>
     */
    public static function counts(Client $moderator): array
    {
        $kept = Cache::get(self::KEY);
        if (is_array($kept)) {
            return $kept;
        }
        ['counts' => $counts, 'complete' => $complete] = self::read($moderator);
        // Only a full set is kept, so one failed read does not hide that queue's number for a minute.
        if ($complete) {
            Cache::put(self::KEY, $counts, self::SECONDS);
        }

        return $counts;
    }

    /** After any decision that changes what is waiting. */
    public static function forget(): void
    {
        Cache::forget(self::KEY);
    }

    /**
     * Each queue's count, and whether every one of them could be read.
     *
     * @return array{counts: array<string, int>, complete: bool}
     */
    private static function read(Client $moderator): array
    {
        $head = fn (Client $client, string $table, callable $filter): ?int => $filter($client->from($table)->select('id', 'exact', head: true))->getWithCount()['count'];
        $reads = [
            'reports' => fn () => $head($moderator, 'report', fn ($q) => $q->is('handled_at', null)),
            'pictures' => fn () => $head(Data::admin(), 'asset', fn ($q) => $q->eq('moderation', 'pending')),
            'ownership' => fn () => self::sum([
                $head($moderator, 'game_ownership_request', fn ($q) => $q->eq('state', 'open')),
                $head($moderator, 'map_ownership_request', fn ($q) => $q->eq('state', 'open')),
                count(WidgetOwnership::requests('open')),
                count(SkinOwnership::requests('open')),
                count(LobbyServerOwnership::requests('open')),
                PlayerClaims::waiting(),
            ]),
            // One card per map on the maps page, read as that page reads them.
            'maps' => fn () => count(array_unique(array_column(
                Data::admin()->from('map_source_conflict')->select('map_id')
                    ->order('at', ascending: false)->limit(MapModeration::CONFLICT_PAGE_SIZE)->get(), 'map_id'))),
            'mirrors' => fn () => count(MirrorRequests::pending()),
            // Replays whose senders named different lobby servers (#789).
            'lobbyServers' => fn () => DB::table('replay')->where('lobby_conflict', true)->count(),
        ];

        $counts = [];
        foreach ($reads as $section => $read) {
            try {
                $count = $read();
            } catch (DataException|QueryException) {
                $count = null;
            }
            // Left out when unknown, so the bar shows no number rather than a wrong one.
            if ($count !== null) {
                $counts[$section] = $count;
            }
        }

        return ['counts' => $counts, 'complete' => count($counts) === count($reads)];
    }

    /**
     * A total, or null when any part of it is unknown.
     *
     * @param  list<int|null>  $parts
     */
    private static function sum(array $parts): ?int
    {
        return in_array(null, $parts, true) ? null : array_sum($parts);
    }
}
