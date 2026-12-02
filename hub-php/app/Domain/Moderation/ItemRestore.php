<?php

namespace App\Domain\Moderation;

use App\Domain\Points\CommunityPoints;
use App\Supabase\Client;
use App\Supabase\Local\ItemStore;
use App\Supabase\Query;
use App\Supabase\SupabaseException;
use App\Support\HubCache;
use Illuminate\Support\Facades\DB;

/**
 * Putting back an item a moderator withdrew from the report queue (#782).
 *
 * The item has no record of who withdrew it. A moderator's withdrawal does
 * leave one: `ReportsController::act` writes the item's `deleted_at` and the
 * `handled_at` of every report it upholds from the same instant. An author's
 * own withdrawal stamps `deleted_at` at a different instant and upholds
 * nothing, so it matches no report. Those reports are also the only ones to
 * reopen, so reports decided earlier are left alone.
 *
 * A withdrawal that upheld no report matches nothing, whoever made it, so it
 * cannot be put back here. That covers an author's withdrawal and a
 * moderator's from a queue page that was out of date.
 *
 * `report.outcome` exists only in MariaDB, as the queue's own actions already
 * need. Reading it from a Supabase copy of the table fails, which is a
 * `SupabaseException`, so it is reported as `unknown` and nothing is written.
 */
final class ItemRestore
{
    /** The most rows a read returns, as `Rest::MAX_ROWS` and PostgREST's default. */
    private const PAGE = 1000;

    /**
     * Whether the withdrawal at `$deletedAt` upheld any report: `restorable`
     * when it did, `no_report` when it did not, `unknown` when the reports
     * could not be read.
     *
     * @return 'restorable'|'no_report'|'unknown'
     */
    public static function check(Client $supabase, string $itemId, string $deletedAt): string
    {
        try {
            return self::upheldBy($supabase, $itemId, $deletedAt)->limit(1)->get() === [] ? 'no_report' : 'restorable';
        } catch (SupabaseException) {
            return 'unknown';
        }
    }

    /**
     * Put the item back. Returns `restored`, `no_report` (nothing says a
     * moderator's report-queue withdrawal made it), `live` (not withdrawn) or
     * `gone`. A write failure throws.
     *
     * With the items in MariaDB the item, its reports and the points change in
     * one transaction, so a failure changes none of them. Reads come first, so
     * with the reports in Supabase, whose copy has no `outcome`, the read
     * fails before anything is written.
     *
     * @return 'restored'|'no_report'|'live'|'gone'
     */
    public static function restore(Client $supabase, string $itemId): string
    {
        $item = $supabase->from('item')->select('id,author_id,deleted_at')->eq('id', $itemId)->maybeSingle();
        if ($item === null) {
            return 'gone';
        }
        if ($item['deleted_at'] === null) {
            return 'live';
        }
        $deletedAt = (string) $item['deleted_at'];
        if (self::check($supabase, $itemId, $deletedAt) === 'no_report') {
            return 'no_report';
        }

        $apply = fn () => self::apply($supabase, $item, $deletedAt);
        $result = ItemStore::state() === 'mariadb' ? DB::transaction($apply) : $apply();
        if ($result === 'restored') {
            HubCache::invalidate([HubCache::item($itemId), HubCache::ITEMS]);
            Waiting::forget();
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return 'restored'|'live'
     */
    private static function apply(Client $supabase, array $item, string $deletedAt): string
    {
        $itemId = (string) $item['id'];
        // Only while it is still withdrawn at that instant, so two moderators cannot both act.
        $changed = $supabase->from('item')->update(['deleted_at' => null])
            ->eq('id', $itemId)->eq('deleted_at', $deletedAt)->select('id')->get();
        if ($changed === []) {
            return 'live';
        }
        $ids = [];
        for ($from = 0; ; $from += self::PAGE) {
            $page = self::upheldBy($supabase, $itemId, $deletedAt)->order('id')->range($from, $from + self::PAGE - 1)->get();
            array_push($ids, ...array_column($page, 'id'));
            if (count($page) < self::PAGE) {
                break;
            }
        }
        // One update for every matching report, however many there are.
        $supabase->from('report')->update(['handled_at' => null, 'handled_by' => null, 'outcome' => null])
            ->eq('item_id', $itemId)->eq('outcome', 'upheld')->eq('handled_at', $deletedAt)->execute();
        CommunityPoints::award($item['author_id'] ?? null, CommunityPoints::ITEM, $itemId);
        foreach ($ids as $id) {
            CommunityPoints::revoke(CommunityPoints::REPORT, (string) $id);
        }

        return 'restored';
    }

    private static function upheldBy(Client $supabase, string $itemId, string $deletedAt): Query
    {
        return $supabase->from('report')->select('id')
            ->eq('item_id', $itemId)->eq('outcome', 'upheld')->eq('handled_at', $deletedAt);
    }
}
