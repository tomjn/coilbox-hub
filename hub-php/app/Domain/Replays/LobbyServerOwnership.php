<?php

namespace App\Domain\Replays;

use App\Domain\Games\Stored;
use App\Domain\Moderation\ListingOwnership;
use Carbon\CarbonImmutable;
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

    public const MAX_NOTE = ListingOwnership::MAX_NOTE;

    /** Answers which of {@see MESSAGES} to show. */
    public static function request(string $userId, int $serverId, string $note): string
    {
        return self::shared()->request($userId, $serverId, $note);
    }

    /** Whether this person has an open request for the server. */
    public static function asked(string $userId, int $serverId): bool
    {
        return self::shared()->asked($userId, $serverId);
    }

    /** Whether this person owns the server. Moderators are checked by the caller. */
    public static function owns(?string $userId, object $server): bool
    {
        return $userId !== null && $server->owner_user_id === $userId;
    }

    /**
     * The requests in one state, or in any of several states, oldest first, for the ownership page.
     *
     * @return list<array{id: int, label: string, slug: ?string, server_id: int, owner_user_id: ?string, requested_by: string, requested_by_name: string, note: ?string, state: string, created_at: CarbonImmutable, decided_by: ?string, decided_at: ?CarbonImmutable}>
     */
    public static function requests(string|array $state, ?int $latest = null): array
    {
        $query = DB::table('lobby_server_ownership_request as r')->join('lobby_server as s', 's.id', '=', 'r.lobby_server_id')
            ->whereIn('r.state', (array) $state);
        $latest === null
            ? $query->orderBy('r.created_at')->orderBy('r.id')
            : $query->whereNotNull('r.decided_at')->orderByDesc('r.decided_at')->orderByDesc('r.id')->limit($latest);

        return $query
            ->get(['r.id', 'r.lobby_server_id as server_id', 's.label', 's.slug', 's.owner_user_id', 'r.requested_by', 'r.requested_by_name', 'r.note', 'r.state', 'r.created_at', 'r.decided_by', 'r.decided_at'])
            ->map(fn (object $row) => Stored::row($row, times: ['created_at', 'decided_at']))->all();
    }

    /**
     * A moderator's answer. The caller has checked they are one. False when
     * there was no open request with that id.
     */
    public static function decide(string $moderatorId, int $id, bool $approve): bool
    {
        return self::shared()->decide($moderatorId, $id, $approve) !== null;
    }

    private static function shared(): ListingOwnership
    {
        return new ListingOwnership('lobby_server', listing: false);
    }
}
