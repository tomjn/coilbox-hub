<?php

namespace App\Domain\Skins;

use App\Domain\Games\Stored;
use App\Domain\Moderation\ListingOwnership;
use App\Domain\Widgets\WidgetOwnership;
use App\Support\HubCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Asking to own a skin listing and a moderator's answer (#977), by the same
 * rules as {@see WidgetOwnership}. A listing has no owner
 * until a request is approved, and approving makes the requester the only
 * owner. Requests sit in `skin_ownership_request` and show on
 * `/moderation/ownership` with every other kind.
 */
final class SkinOwnership
{
    public const MESSAGES = [
        'sent' => 'Request sent. A moderator will look at it.',
        'already' => 'You have already asked for this skin. A moderator will look at it.',
        'owner' => 'You already own this skin.',
        'notSent' => 'The form did not reach the hub. Reload the page and try again.',
    ];

    public const MAX_NOTE = ListingOwnership::MAX_NOTE;

    /** Answers which of {@see MESSAGES} to show. */
    public static function request(string $userId, string $skinId, string $note): string
    {
        return self::shared()->request($userId, $skinId, $note);
    }

    /** Whether this person has an open request for the skin. */
    public static function asked(string $userId, string $skinId): bool
    {
        return self::shared()->asked($userId, $skinId);
    }

    /**
     * The requests in one state, or in any of several states, for listed skins,
     * oldest first, for the ownership page. With `$latest` it gives the newest
     * `$latest` decided requests instead, for any skin.
     *
     * @return list<array{id: int, skin_id: string, title: string, skin_state: string, listed: bool, owner_user_id: ?string, requested_by: string, requested_by_name: string, note: ?string, state: string, created_at: CarbonImmutable, decided_by: ?string, decided_at: ?CarbonImmutable}>
     */
    public static function requests(string|array $state, ?int $latest = null): array
    {
        $query = DB::table('skin_ownership_request as r')->join('skin as s', 's.id', '=', 'r.skin_id')
            ->whereIn('r.state', (array) $state);
        // The queue lists only skins still listed. The trail keeps decisions on taken down ones.
        $latest === null
            ? $query->where('s.state', 'listed')->orderBy('r.created_at')->orderBy('r.id')
            : $query->whereNotNull('r.decided_at')->orderByDesc('r.decided_at')->orderByDesc('r.id')->limit($latest);

        return $query
            ->get(['r.id', 'r.skin_id', 's.title', 's.state as skin_state', 's.owner_user_id', 'r.requested_by', 'r.requested_by_name', 'r.note', 'r.state', 'r.created_at', 'r.decided_by', 'r.decided_at'])
            ->map(function (object $row) {
                $request = Stored::row($row, times: ['created_at', 'decided_at']);

                return $request + ['listed' => $request['skin_state'] === 'listed'];
            })->all();
    }

    /**
     * A moderator's answer. The caller has checked they are one. False when
     * there was no open request with that id.
     */
    public static function decide(string $moderatorId, int $id, bool $approve): bool
    {
        $skinId = self::shared()->decide($moderatorId, $id, $approve);
        // After the transaction, so no request can store the old card again.
        if ($skinId !== null && $approve) {
            HubCache::invalidate([HubCache::skin((string) $skinId)]);
        }

        return $skinId !== null;
    }

    private static function shared(): ListingOwnership
    {
        return new ListingOwnership('skin', listing: true);
    }
}
