<?php

namespace App\Domain\Skins;

use App\Domain\Widgets\WidgetOwnership;
use App\Support\HubCache;
use App\Support\Text;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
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

    /** The longest note, the same as a widget request's. */
    public const MAX_NOTE = 2000;

    /** Answers which of {@see MESSAGES} to show. */
    public static function request(string $userId, string $skinId, string $note): string
    {
        $note = mb_substr(trim(Text::unixLines($note)), 0, self::MAX_NOTE);
        $name = DB::table('profile')->where('user_id', $userId)->value('display_name');

        return DB::transaction(function () use ($userId, $skinId, $note, $name) {
            // Locked, so two requests sent at once cannot both pass the open check.
            $skin = DB::table('skin')->where('id', $skinId)->where('state', 'listed')->lockForUpdate()->first(['owner_user_id']);
            if ($skin === null) {
                return 'notSent';
            }
            if ($skin->owner_user_id === $userId) {
                return 'owner';
            }
            if (self::asked($userId, $skinId)) {
                return 'already';
            }
            DB::table('skin_ownership_request')->insert([
                'skin_id' => $skinId,
                'requested_by' => $userId,
                'requested_by_name' => is_string($name) && $name !== '' ? $name : 'Unknown',
                'note' => $note !== '' ? $note : null,
                'state' => 'open',
                'created_at' => self::now(),
            ]);

            return 'sent';
        });
    }

    /** Whether this person has an open request for the skin. */
    public static function asked(string $userId, string $skinId): bool
    {
        return self::open()->where('skin_id', $skinId)->where('requested_by', $userId)->exists();
    }

    /**
     * The requests in one state, or in any of several states, for listed skins,
     * oldest first, for the ownership page. With `$latest` it gives the newest
     * `$latest` decided requests instead, for any skin.
     *
     * @return list<array{id: int, skin_id: string, title: string, listed: bool, owner_user_id: ?string, requested_by: string, requested_by_name: string, note: ?string, state: string, created_at: string, decided_by: ?string, decided_at: ?string}>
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
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'skin_id' => (string) $r->skin_id,
                'title' => (string) $r->title,
                'listed' => $r->skin_state === 'listed',
                'owner_user_id' => $r->owner_user_id === null ? null : (string) $r->owner_user_id,
                'requested_by' => (string) $r->requested_by,
                'requested_by_name' => (string) $r->requested_by_name,
                'note' => $r->note,
                'state' => (string) $r->state,
                'created_at' => CarbonImmutable::parse((string) $r->created_at, 'UTC')->utc()->format('Y-m-d\TH:i:s\Z'),
                'decided_by' => $r->decided_by === null ? null : (string) $r->decided_by,
                'decided_at' => $r->decided_at === null ? null : CarbonImmutable::parse((string) $r->decided_at, 'UTC')->utc()->format('Y-m-d\TH:i:s.u\Z'),
            ])->all();
    }

    /**
     * A moderator's answer. The caller has checked they are one. Approving
     * moves ownership in the same transaction as the state, so a request never
     * leaves the queue approved without its owner set. False when there was no
     * open request with that id.
     */
    public static function decide(string $moderatorId, int $id, bool $approve): bool
    {
        $skinId = DB::transaction(function () use ($moderatorId, $id, $approve) {
            $request = self::open()->where('id', $id)->lockForUpdate()->first(['skin_id', 'requested_by']);
            if ($request === null) {
                return null;
            }
            DB::table('skin_ownership_request')->where('id', $id)->update([
                'state' => $approve ? 'approved' : 'declined',
                'decided_by' => $moderatorId,
                'decided_at' => self::now(),
            ]);
            if ($approve) {
                DB::table('skin')->where('id', $request->skin_id)
                    ->update(['owner_user_id' => $request->requested_by, 'updated_at' => self::now()]);
            }

            return (string) $request->skin_id;
        });
        if ($skinId !== null && $approve) {
            HubCache::invalidate([HubCache::skin($skinId)]);
        }

        return $skinId !== null;
    }

    private static function open(): Builder
    {
        return DB::table('skin_ownership_request')->where('state', 'open');
    }

    private static function now(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
    }
}
