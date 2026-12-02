<?php

namespace App\Domain\Moderation;

use App\Domain\Points\CommunityPoints;
use App\Supabase\Client;
use App\Supabase\SupabaseException;
use App\Support\HubCache;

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
 * A moderator withdrawal with no open report left to uphold has nothing to
 * match and cannot be put back here.
 */
final class ItemRestore
{
    /**
     * The reports this withdrawal upheld, empty when a moderator did not
     * withdraw the item.
     *
     * @return list<array{id: mixed, reporter_id: ?string}>
     */
    public static function upheldBy(Client $supabase, string $itemId, string $deletedAt): array
    {
        return $supabase->from('report')->select('id,reporter_id')
            ->eq('item_id', $itemId)->eq('outcome', 'upheld')->eq('handled_at', $deletedAt)->get();
    }

    /**
     * Whether a moderator can put this item back: it is withdrawn, and a
     * moderator withdrew it. A read failure is a no.
     *
     * @param  array<string, mixed>  $item  Needs `deleted_at`.
     */
    public static function possible(Client $supabase, string $itemId, array $item): bool
    {
        if (($item['deleted_at'] ?? null) === null) {
            return false;
        }
        try {
            return self::upheldBy($supabase, $itemId, (string) $item['deleted_at']) !== [];
        } catch (SupabaseException) {
            return false;
        }
    }

    /**
     * Put the item back. Returns `restored`, `author` (the author withdrew it,
     * or nothing says a moderator did), `live` (not withdrawn) or `gone`.
     * A write failure throws.
     *
     * @return 'restored'|'author'|'live'|'gone'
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
        $reports = self::upheldBy($supabase, $itemId, $deletedAt);
        if ($reports === []) {
            return 'author';
        }

        // Only while it is still withdrawn at that instant, so two moderators cannot both act.
        $changed = $supabase->from('item')->update(['deleted_at' => null])
            ->eq('id', $itemId)->eq('deleted_at', $deletedAt)->select('id')->get();
        if ($changed === []) {
            return 'live';
        }
        CommunityPoints::award($item['author_id'] ?? null, CommunityPoints::ITEM, $itemId);
        HubCache::invalidate([HubCache::item($itemId), HubCache::ITEMS]);

        $reopened = $supabase->from('report')->update(['handled_at' => null, 'handled_by' => null, 'outcome' => null])
            ->in('id', array_column($reports, 'id'))->eq('outcome', 'upheld')->eq('handled_at', $deletedAt)->select('id')->get();
        foreach ($reopened as $row) {
            CommunityPoints::revoke(CommunityPoints::REPORT, (string) $row['id']);
        }
        Waiting::forget();

        return 'restored';
    }
}
