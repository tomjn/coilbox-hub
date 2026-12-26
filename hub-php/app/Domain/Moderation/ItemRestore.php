<?php

namespace App\Domain\Moderation;

use App\Domain\Gallery\ItemWrites;
use App\Domain\Points\CommunityPoints;
use App\Support\HubCache;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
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
 * A failed read of the reports is reported as `unknown` and nothing is
 * written. The caller has checked the visitor is a moderator.
 */
final class ItemRestore
{
    /**
     * Whether the withdrawal at `$deletedAt` upheld any report: `restorable`
     * when it did, `no_report` when it did not, `unknown` when the reports
     * could not be read.
     *
     * @return 'restorable'|'no_report'|'unknown'
     */
    public static function check(string $itemId, string $deletedAt): string
    {
        try {
            return DB::table('report')->where(self::upheldBy($itemId, $deletedAt))->exists() ? 'restorable' : 'no_report';
        } catch (QueryException $e) {
            report($e);

            return 'unknown';
        }
    }

    /**
     * Put the item back. Returns `restored`, `no_report` (nothing says a
     * moderator's report-queue withdrawal made it), `unknown` (the reports could
     * not be read), `live` (not withdrawn) or `gone`. A write failure throws.
     *
     * The item, its reports and the points change in one transaction, so a
     * failure changes none of them. Reads come first, so a failed read stops
     * before anything is written.
     *
     * @return 'restored'|'no_report'|'unknown'|'live'|'gone'
     */
    public static function restore(string $itemId, string $moderatorId): string
    {
        $item = DB::table('item')->where('id', $itemId)->first(['id', 'author_id', 'deleted_at']);
        if ($item === null) {
            return 'gone';
        }
        if ($item->deleted_at === null) {
            return 'live';
        }
        $deletedAt = (string) $item->deleted_at;
        $check = self::check($itemId, $deletedAt);
        if ($check !== 'restorable') {
            return $check;
        }

        $result = DB::transaction(fn () => self::apply($itemId, $moderatorId, $item->author_id, $deletedAt));
        if ($result === 'restored') {
            HubCache::invalidate([HubCache::item($itemId), HubCache::ITEMS]);
            Waiting::forget();
        }

        return $result;
    }

    /** @return 'restored'|'live' */
    private static function apply(string $itemId, string $moderatorId, ?string $authorId, string $deletedAt): string
    {
        // Only while it is still withdrawn at that instant, so two moderators cannot both act.
        if (ItemWrites::update($itemId, $moderatorId, true, ['deleted_at' => null], ['deleted_at' => $deletedAt]) === null) {
            return 'live';
        }
        $ids = Reports::reopen(self::upheldBy($itemId, $deletedAt));
        CommunityPoints::award($authorId, CommunityPoints::ITEM, $itemId);
        foreach ($ids as $id) {
            CommunityPoints::revoke(CommunityPoints::REPORT, $id);
        }

        return 'restored';
    }

    /** The reports a withdrawal at `$deletedAt` upheld. */
    private static function upheldBy(string $itemId, string $deletedAt): Closure
    {
        return fn (Builder $report) => $report->where('item_id', $itemId)->where('outcome', 'upheld')
            ->where('handled_at', Carbon::parse($deletedAt)->utc()->format('Y-m-d H:i:s.u'));
    }
}
