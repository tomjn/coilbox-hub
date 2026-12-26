<?php

namespace App\Domain\Replays;

use App\Support\Text;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Asking to own a lobby server's page and a moderator's answer (#809), the
 * lobby server version of widget ownership. Requests sit in
 * `lobby_server_ownership_request` and show on `/moderation/ownership` with
 * every other kind.
 *
 * Approving makes the requester the only owner, replacing any owner before,
 * as a widget's does. The owner may change only what
 * {@see LobbyServerEdit::saveBranding()} writes, and the pictures.
 */
final class LobbyServerOwnership
{
    public const MESSAGES = [
        'sent' => 'Request sent. A moderator will look at it.',
        'already' => 'You have already asked for this server. A moderator will look at it.',
        'owner' => 'You already own this server.',
        'notSent' => 'The form did not reach the hub. Reload the page and try again.',
    ];

    /** The longest note, the same as a widget request's. */
    public const MAX_NOTE = 2000;

    /** Answers which of {@see MESSAGES} to show. */
    public static function request(string $userId, int $serverId, string $note): string
    {
        $note = mb_substr(trim(Text::unixLines($note)), 0, self::MAX_NOTE);
        $name = DB::table('profile')->where('user_id', $userId)->value('display_name');

        return DB::transaction(function () use ($userId, $serverId, $note, $name) {
            // Locked, so two requests sent at once cannot both pass the open check.
            $server = DB::table('lobby_server')->where('id', $serverId)->lockForUpdate()->first(['owner_user_id']);
            if ($server === null) {
                return 'notSent';
            }
            if ($server->owner_user_id === $userId) {
                return 'owner';
            }
            if (self::asked($userId, $serverId)) {
                return 'already';
            }
            DB::table('lobby_server_ownership_request')->insert([
                'lobby_server_id' => $serverId,
                'requested_by' => $userId,
                'requested_by_name' => is_string($name) && $name !== '' ? $name : 'Unknown',
                'note' => $note !== '' ? $note : null,
                'state' => 'open',
                'created_at' => self::now(),
            ]);

            return 'sent';
        });
    }

    /** Whether this person has an open request for the server. */
    public static function asked(string $userId, int $serverId): bool
    {
        return self::open()->where('lobby_server_id', $serverId)->where('requested_by', $userId)->exists();
    }

    /** Whether this person owns the server. Moderators are checked by the caller. */
    public static function owns(?string $userId, object $server): bool
    {
        return $userId !== null && $server->owner_user_id === $userId;
    }

    /**
     * The requests in one state, or in any of several states, oldest first, for the ownership page.
     *
     * @return list<array{id: int, label: string, slug: ?string, server_id: int, owner_user_id: ?string, requested_by: string, requested_by_name: string, note: ?string, state: string, created_at: string, decided_by: ?string, decided_at: ?string}>
     */
    public static function requests(string|array $state, ?int $latest = null): array
    {
        $query = DB::table('lobby_server_ownership_request as r')->join('lobby_server as s', 's.id', '=', 'r.lobby_server_id')
            ->whereIn('r.state', (array) $state);
        $latest === null
            ? $query->orderBy('r.created_at')->orderBy('r.id')
            : $query->whereNotNull('r.decided_at')->orderByDesc('r.decided_at')->orderByDesc('r.id')->limit($latest);

        return $query
            ->get(['r.id', 'r.lobby_server_id', 's.label', 's.slug', 's.owner_user_id', 'r.requested_by', 'r.requested_by_name', 'r.note', 'r.state', 'r.created_at', 'r.decided_by', 'r.decided_at'])
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'server_id' => (int) $r->lobby_server_id,
                'label' => (string) $r->label,
                'slug' => $r->slug === null ? null : (string) $r->slug,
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
     * leaves the queue approved without its owner set. Declining changes
     * nothing but the request. False when there was no open request with that id.
     */
    public static function decide(string $moderatorId, int $id, bool $approve): bool
    {
        return DB::transaction(function () use ($moderatorId, $id, $approve) {
            $request = self::open()->where('id', $id)->lockForUpdate()->first(['lobby_server_id', 'requested_by']);
            if ($request === null) {
                return false;
            }
            DB::table('lobby_server_ownership_request')->where('id', $id)->update([
                'state' => $approve ? 'approved' : 'declined',
                'decided_by' => $moderatorId,
                'decided_at' => self::now(),
            ]);
            if ($approve) {
                DB::table('lobby_server')->where('id', $request->lobby_server_id)->update(['owner_user_id' => $request->requested_by]);
            }

            return true;
        });
    }

    private static function open(): Builder
    {
        return DB::table('lobby_server_ownership_request')->where('state', 'open');
    }

    private static function now(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
    }
}
