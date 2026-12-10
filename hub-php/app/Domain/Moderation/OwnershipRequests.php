<?php

namespace App\Domain\Moderation;

use App\Data\Client;
use App\Data\DataException;
use App\Domain\Games\Stored;
use App\Domain\Replays\LobbyServerOwnership;
use App\Domain\Replays\PlayerClaims;
use App\Domain\Replays\Players;
use App\Domain\Skins\SkinOwnership;
use App\Domain\Skins\Skins;
use App\Domain\Widgets\WidgetOwnership;
use App\Domain\Widgets\Widgets;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Every request to own something, for `/moderation/ownership` (#732). The
 * page, its filters, its decide route and its tests all read {@see KINDS},
 * so a new kind of ownable thing is added here and nowhere else.
 *
 * Each kind keeps its own table and its own decision: games in
 * `game_ownership_request` through {@see GameDecisions::decideRequest()},
 * maps and authors in `map_ownership_request` through
 * {@see MapOwnership::decideRequest()}, widgets in
 * `widget_ownership_request` through {@see WidgetOwnership::decide()}, skins in
 * `skin_ownership_request` through {@see SkinOwnership::decide()}, and
 * lobby servers in `lobby_server_ownership_request` through
 * {@see LobbyServerOwnership::decide()}, and claims on player pages in
 * `player_claim` through {@see PlayerClaims::decide()}.
 */
final class OwnershipRequests
{
    public const PAGE = '/moderation/ownership';

    /** The kinds, in the order the filters show them, with the filter's label. */
    public const KINDS = [
        'game' => 'Games',
        'map' => 'Maps',
        'author' => 'Authors',
        'widget' => 'Widgets',
        'skin' => 'Skins',
        'server' => 'Lobby servers',
        'player' => 'Player pages',
    ];

    /** The states, with open first because it is the default. */
    public const STATES = [
        'open' => 'Open',
        'approved' => 'Approved',
        'declined' => 'Declined',
    ];

    public const NOT_MOVED = 'The request is approved, but the ownership change was not saved. The request has left the queue, so ask the requester to send it again.';

    public const NOT_SAVED = 'The hub could not save that decision. Try again in a few minutes.';

    public const NOT_DECIDED = 'That request was not decided. Another moderator may have decided it first, so check the list below.';

    public const NOT_CHECKED = 'The decision was sent, but the hub could not check whether it saved. Reload the page to see where the request stands.';

    /** A kind from the address, or null for every kind. */
    public static function kind(mixed $value): ?string
    {
        return is_string($value) && array_key_exists($value, self::KINDS) ? $value : null;
    }

    /** A state from the address, open when it is missing or unknown. */
    public static function state(mixed $value): string
    {
        return is_string($value) && array_key_exists($value, self::STATES) ? $value : 'open';
    }

    /** The page's address with these filters, leaving out the defaults. */
    public static function href(?string $kind, string $state): string
    {
        $query = http_build_query(array_filter(['kind' => $kind, 'state' => $state === 'open' ? null : $state]));

        return self::PAGE.($query !== '' ? '?'.$query : '');
    }

    /**
     * The requests in one state, newest first, for one kind or all of them.
     * `$client` is the moderator's own client. `$admin` reads author owners,
     * which no signed in account may read. A kind whose read failed is named
     * in `failed` rather than showing as having no requests.
     *
     * `$state` may be a list of states, for the trail's decisions. With
     * `$latest`, each kind reads only its newest `$latest` decided requests,
     * ordered in the database, and the page's queue reads stay unbounded.
     *
     * @return array{rows: list<array{kind: string, id: string, what: string, href: ?string, state: string, requested_by: string, requested_by_name: string, created_at: string, note: ?string, decided_by: ?string, decided_by_name: ?string, decided_at: ?string, owner: ?string, replaces: bool}>, failed: list<string>}
     */
    public static function list(Client $client, Client $admin, ?string $kind, string|array $state, ?int $latest = null): array
    {
        $rows = [];
        $failed = [];
        foreach (array_keys(self::KINDS) as $each) {
            if ($kind !== null && $kind !== $each) {
                continue;
            }
            try {
                array_push($rows, ...match ($each) {
                    'game' => self::games($state, $latest),
                    'map' => self::maps($client, $state, $latest),
                    'author' => self::authors($client, $admin, $state, $latest),
                    'widget' => self::widgets($state, $latest),
                    'skin' => self::skins($state, $latest),
                    'server' => self::servers($state, $latest),
                    'player' => self::players($state, $latest),
                });
            } catch (DataException|QueryException) {
                $failed[] = $each;
            }
        }
        usort($rows, fn (array $a, array $b) => strtotime($b['created_at']) <=> strtotime($a['created_at']));

        return ['rows' => self::named($client, $rows), 'failed' => $failed];
    }

    /**
     * The newest decisions on any kind, approved or declined, for the trail.
     * A request approved on arrival, such as the first claim on a player
     * page, was decided by nobody and has no `decided_at`, so it is left out.
     *
     * @return array{rows: list<array<string, mixed>>, failed: list<string>}
     */
    public static function decided(Client $client, Client $admin, int $limit): array
    {
        // Each kind's newest `$limit` are enough, because the newest `$limit` overall come from them.
        $all = self::list($client, $admin, null, ['approved', 'declined'], $limit);
        $rows = array_values(array_filter($all['rows'], fn (array $row) => $row['decided_at'] !== null));
        usort($rows, fn (array $a, array $b) => self::micros($b['decided_at']) <=> self::micros($a['decided_at']));

        return ['rows' => array_slice($rows, 0, $limit), 'failed' => $all['failed']];
    }

    /**
     * A moderator's answer, through the kind's own decision, which checks the
     * caller is a moderator. False only when an approval left the queue but
     * ownership did not move.
     */
    public static function decide(Client $session, Client $admin, string $userId, string $kind, string $id, bool $approve): bool
    {
        // Every kind's ids are whole numbers, and a cast would read "5abc" as request 5.
        if (! array_key_exists($kind, self::KINDS) || ! ctype_digit($id)) {
            return true;
        }

        return match ($kind) {
            'game' => GameDecisions::decideRequest($session, $userId, $id, $approve),
            'map', 'author' => MapOwnership::decideRequest($session, $admin, $userId, $id, $approve),
            'widget' => self::always(fn () => Access::isModerator($session) && WidgetOwnership::decide($userId, (int) $id, $approve)),
            'skin' => self::always(fn () => Access::isModerator($session) && SkinOwnership::decide($userId, (int) $id, $approve)),
            'server' => self::always(fn () => Access::isModerator($session) && LobbyServerOwnership::decide($userId, (int) $id, $approve)),
            'player' => self::always(fn () => Access::isModerator($session) && PlayerClaims::decide($userId, (int) $id, $approve)),
        };
    }

    /**
     * The state one request is in now, read after a decision because a
     * decision that changed nothing, such as one on a request another
     * moderator decided first, is silent. `missing` when there
     * is no such request, and null only when it could not be read.
     */
    public static function stateOf(Client $admin, string $kind, string $id): ?string
    {
        if (! ctype_digit($id)) {
            return 'missing';
        }
        try {
            $state = match ($kind) {
                'game' => DB::table('game_ownership_request')->where('id', (int) $id)->value('state'),
                'map', 'author' => $admin->from('map_ownership_request')->select('state')->eq('id', (int) $id)->maybeSingle()['state'] ?? null,
                'widget' => DB::table('widget_ownership_request')->where('id', (int) $id)->value('state'),
                'skin' => DB::table('skin_ownership_request')->where('id', (int) $id)->value('state'),
                'server' => DB::table('lobby_server_ownership_request')->where('id', (int) $id)->value('state'),
                'player' => DB::table('player_claim')->where('id', (int) $id)->value('state'),
                default => 'missing',
            };
        } catch (DataException|QueryException) {
            return null;
        }

        return is_string($state) ? $state : 'missing';
    }

    /** For the decisions that answer nothing the moderator needs told. */
    private static function always(callable $decide): bool
    {
        $decide();

        return true;
    }

    /** A time as whole microseconds, because `strtotime` drops the fraction and two decisions can share a second. */
    public static function micros(string $at): int
    {
        return CarbonImmutable::parse($at, 'UTC')->getPreciseTimestamp(6);
    }

    /**
     * One state is the `eq` the page has always sent. Several are an `in`.
     * `$latest` keeps only decided requests, newest first, up to that many.
     */
    private static function inState(mixed $query, string|array $state, ?int $latest): mixed
    {
        $query = is_array($state) ? $query->in('state', $state) : $query->eq('state', $state);

        return $latest === null ? $query : $query->not('decided_at', 'is', 'null')->order('decided_at', ascending: false)->order('id', ascending: false)->limit($latest);
    }

    /** @return list<array<string, mixed>> */
    private static function games(string|array $state, ?int $latest): array
    {
        $query = DB::table('game_ownership_request as r')->leftJoin('game as g', 'g.id', '=', 'r.game_id');
        is_array($state) ? $query->whereIn('r.state', $state) : $query->where('r.state', $state);
        if ($latest !== null) {
            $query->whereNotNull('r.decided_at')->orderByDesc('r.decided_at')->orderByDesc('r.id')->limit($latest);
        } else {
            $query->orderBy('r.id');
        }
        $found = $query->get([
            'r.id', 'r.note', 'r.state', 'r.created_at', 'r.decided_by', 'r.decided_at', 'r.requested_by', 'r.requested_by_name',
            'g.shortname', 'g.owner_user_id',
        ])->map(fn (object $row) => Stored::row($row, times: ['created_at', 'decided_at']))->all();

        return array_map(fn (array $r) => self::row('game', $r, 'Game: '.($r['shortname'] ?? 'unknown'),
            '/games/'.rawurlencode((string) ($r['shortname'] ?? '')), $r['owner_user_id'] ?? null), $found);
    }

    /** @return list<array<string, mixed>> */
    private static function maps(Client $client, string|array $state, ?int $latest): array
    {
        $found = self::inState($client->from('map_ownership_request')
            ->select('id,note,state,created_at,decided_by,decided_at,requested_by,requested_by_name,map_id'), $state, $latest)->not('map_id', 'is', 'null')->get();
        $maps = DB::table('map')->whereIn('id', array_values(array_unique(array_column($found, 'map_id'))))->get(['id', 'slug', 'map_name', 'owner_user_id'])
            ->keyBy('id')->map(fn (object $map) => (array) $map)->all();

        return array_map(function (array $r) use ($maps) {
            $map = $maps[$r['map_id']] ?? null;

            return self::row('map', $r, 'Map: '.($map['map_name'] ?? 'unknown'), '/map/'.rawurlencode((string) ($map['slug'] ?? '')), $map['owner_user_id'] ?? null);
        }, $found);
    }

    /** @return list<array<string, mixed>> */
    private static function authors(Client $client, Client $admin, string|array $state, ?int $latest): array
    {
        $found = self::inState($client->from('map_ownership_request')
            ->select('id,note,state,created_at,decided_by,decided_at,requested_by,requested_by_name,author_key'), $state, $latest)->not('author_key', 'is', 'null')->get();
        $keys = array_values(array_unique(array_column($found, 'author_key')));
        $owners = $keys === [] ? [] : array_column($admin->from('author_owner')->select('key,user_id')->in('key', $keys)->get(), 'user_id', 'key');

        return array_map(fn (array $r) => self::row('author', $r, 'Every map by '.$r['author_key'],
            '/maps?author='.rawurlencode((string) $r['author_key']), $owners[$r['author_key']] ?? null), $found);
    }

    /** @return list<array<string, mixed>> */
    private static function widgets(string|array $state, ?int $latest): array
    {
        // A widget taken down has no page, so a decision on it still shows but links nowhere.
        return array_map(fn (array $r) => self::row('widget', $r, 'Widget: '.$r['title'].($r['listed'] ? '' : ' (no longer listed)'), $r['listed'] ? Widgets::pagePath($r['widget_id']) : null, $r['owner_user_id']),
            WidgetOwnership::requests($state, $latest));
    }

    /** @return list<array<string, mixed>> */
    private static function skins(string|array $state, ?int $latest): array
    {
        // A skin taken down has no page, as with a widget.
        return array_map(fn (array $r) => self::row('skin', $r, 'Skin: '.$r['title'].($r['listed'] ? '' : ' (no longer listed)'), $r['listed'] ? Skins::pagePath($r['skin_id']) : null, $r['owner_user_id']),
            SkinOwnership::requests($state, $latest));
    }

    /**
     * A server with no address name has no public page, so its request links
     * to the moderators' form instead.
     *
     * @return list<array<string, mixed>>
     */
    private static function servers(string|array $state, ?int $latest): array
    {
        return array_map(fn (array $r) => self::row('server', $r, 'Lobby server: '.$r['label'],
            $r['slug'] !== null ? '/servers/'.rawurlencode($r['slug']) : '/moderation/lobby-servers/'.$r['server_id'], $r['owner_user_id']),
            LobbyServerOwnership::requests($state, $latest));
    }

    /**
     * Claims on player pages from Coilbox (#797). The first claim on an
     * account is approved at once, so `approved` lists every claim that
     * stands.
     *
     * @return list<array<string, mixed>>
     */
    private static function players(string|array $state, ?int $latest): array
    {
        return array_map(function (array $r) {
            $who = ($r['name'] ?? 'account '.$r['account_id']).' on '.$r['label'];
            $href = $r['slug'] !== null ? Players::href($r['slug'], $r['account_id']) : '/moderation/lobby-servers/'.$r['server_id'];

            return self::row('player', ['requested_by' => $r['user_id']] + $r, 'Player page: '.$who, $href, $r['holder_user_id']);
        }, PlayerClaims::requests($state, $latest));
    }

    /** @param array<string, mixed> $r */
    private static function row(string $kind, array $r, string $what, ?string $href, ?string $ownerId): array
    {
        return [
            'kind' => $kind,
            'id' => (string) $r['id'],
            'what' => $what,
            'href' => $href,
            'requested_by' => (string) $r['requested_by'],
            'requested_by_name' => (string) $r['requested_by_name'],
            'state' => (string) $r['state'],
            'created_at' => (string) $r['created_at'],
            'decided_by' => isset($r['decided_by']) ? (string) $r['decided_by'] : null,
            'decided_at' => isset($r['decided_at']) ? (string) $r['decided_at'] : null,
            'note' => isset($r['note']) && $r['note'] !== '' ? (string) $r['note'] : null,
            'owner_id' => $ownerId,
        ];
    }

    /**
     * Swaps each owner's and decider's id for their display name, in one read. An owner with no profile
     * shows as "Unknown", as a request from one does. Whether approving takes
     * the thing from someone is decided here, on account ids, because display
     * names are not unique across a request's snapshot and the profile.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private static function named(Client $client, array $rows): array
    {
        $ids = array_values(array_unique(array_filter([...array_column($rows, 'owner_id'), ...array_column($rows, 'decided_by')])));
        try {
            $names = $ids === [] ? [] : array_column($client->from('profile')->select('user_id,display_name')->in('user_id', $ids)->get(), 'display_name', 'user_id');
        } catch (DataException) {
            $names = [];
        }

        return array_map(function (array $row) use ($names) {
            $id = $row['owner_id'];
            unset($row['owner_id']);

            return $row + [
                'decided_by_name' => $row['decided_by'] === null ? null : ($names[$row['decided_by']] ?? 'Unknown'),
                'owner' => $id === null ? null : ($names[$id] ?? 'Unknown'),
                'replaces' => $id !== null && $id !== $row['requested_by'],
            ];
        }, $rows);
    }
}
