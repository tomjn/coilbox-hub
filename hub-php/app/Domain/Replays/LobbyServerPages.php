<?php

namespace App\Domain\Replays;

use App\Supabase\Local\StagedObjects;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * What `/servers` and `/servers/{slug}` show (#808). A server has a page once
 * it has a slug. An unlisted server keeps its page but is left out of the list.
 *
 * The figures are counted on each view from listed replays, so they follow a
 * change to the replays or the server's addresses at once, and "last worked
 * out" is the time of the view (the rule in {@see Figures}).
 */
final class LobbyServerPages
{
    /** The wire protocols Coilbox speaks, by the names its server list uses. The stored `tasserver` is shown as Uberserver. */
    public const PROTOCOLS = ['tasserver' => 'Uberserver', 'tachyon' => 'Tachyon', 'zerok' => 'Zero-K'];

    /** How a connection is encrypted. Uberserver servers start TLS in two ways that do not work with each other. */
    public const TLS = ['none' => 'No TLS', 'stls' => 'TLS, started with STLS on a plain connection', 'direct' => 'TLS from the start of the connection'];

    public const PICTURES = ['icon', 'banner'];

    /** As many as the game page's unit lists show. */
    private const MAPS_SHOWN = 10;

    /**
     * The servers `/servers` lists, by name, each with its games and counts.
     *
     * @return list<array<string, mixed>>
     */
    public static function listed(): array
    {
        $servers = DB::table('lobby_server')->where('listed', true)->whereNotNull('slug')->orderBy('label')->orderBy('id')->get()->all();

        return self::withFigures($servers);
    }

    /**
     * One server's page, listed or not, or null when no server has the slug.
     *
     * @return array<string, mixed>|null
     */
    public static function find(string $slug): ?array
    {
        $row = DB::table('lobby_server')->where('slug', $slug)->first();
        if ($row === null) {
            return null;
        }
        $maps = self::replays([$row->id])->whereNotNull('r.map')->groupBy('r.map')
            ->selectRaw('r.map as map, count(*) as replays')->orderByDesc('replays')->orderBy('r.map')->limit(self::MAPS_SHOWN)->get();
        $catalogue = ReplayList::maps($maps->pluck('map')->map(fn ($m) => (string) $m)->all());

        return self::withFigures([$row])[0] + [
            // For the page's edit and ownership controls (#809).
            'owner_user_id' => $row->owner_user_id,
            'addresses' => DB::table('lobby_server_address')->where('lobby_server_id', $row->id)->orderBy('host')->orderBy('port')->get()
                ->map(fn ($a) => [
                    'host' => (string) $a->host, 'port' => (int) $a->port,
                    'protocol' => self::PROTOCOLS[$a->protocol] ?? null, 'tls' => self::TLS[$a->tls] ?? null, 'self_signed' => (bool) $a->self_signed,
                ])->all(),
            // Not the rows below, which stop at the most played.
            'map_replays' => self::replays([$row->id])->whereNotNull('r.map')->count(),
            'maps' => $maps->map(fn ($m) => [
                'name' => $catalogue[$m->map]['title'] ?? (string) $m->map,
                'slug' => $catalogue[$m->map]['slug'] ?? null,
                'replays' => (int) $m->replays,
            ])->all(),
        ];
    }

    /**
     * The slugs of the listed servers, for the sitemap.
     *
     * @return list<string>
     */
    public static function listedSlugs(): array
    {
        return DB::table('lobby_server')->where('listed', true)->whereNotNull('slug')->orderBy('slug')->pluck('slug')
            ->map(fn ($s) => (string) $s)->all();
    }

    /** Where a server's picture is served, under the hash of its bytes so it can be cached for good, or null when it has none. */
    public static function pictureUrl(object $row, string $kind): ?string
    {
        $hash = $row->{$kind.'_hash'};

        return $hash === null ? null : '/assets/lobby-servers/'.$row->id.'/'.$kind.'/'.$hash;
    }

    /**
     * A server picture's bytes when its row names this hash, or null.
     *
     * @return array{bytes: string, mime: string}|null
     */
    public static function picture(int $id, string $kind, string $hash): ?array
    {
        if (! in_array($kind, self::PICTURES, true)) {
            return null;
        }
        try {
            $path = DB::table('lobby_server')->where('id', $id)->where($kind.'_hash', $hash)->value($kind.'_path');
        } catch (QueryException) {
            return null;
        }
        $bytes = $path === null ? null : StagedObjects::download((string) $path);
        // The bytes are written before the row, so a replacement mid upload is not served under the old hash.
        if ($bytes === null || hash('sha256', $bytes) !== $hash) {
            return null;
        }

        return ['bytes' => $bytes, 'mime' => str_ends_with((string) $path, '.png') ? 'image/png' : 'image/webp'];
    }

    /**
     * What is played on each of these servers, from listed replays: its games,
     * most played first, and its number of replays. A server with none has no
     * entry.
     *
     * @param  list<int>  $serverIds
     * @return array<int, array{games: list<array{name: string, shortname: ?string, replays: int}>, replays: int}>
     */
    public static function held(array $serverIds): array
    {
        $held = self::replays($serverIds)->groupBy('a.lobby_server_id', 'r.game')
            ->selectRaw('a.lobby_server_id as server, r.game as game, count(*) as replays')->get();
        $names = $held->pluck('game')->filter()->unique()->values()->all();
        // A replay names its game as the catalogue does. A hidden game has no page to link to.
        $pages = $names === [] ? [] : DB::table('game')->whereNull('hidden_at')->whereIn('display_name', $names)->pluck('shortname', 'display_name')->all();

        return $held->groupBy('server')->map(function ($rows) use ($pages) {
            $games = $rows->whereNotNull('game')
                ->map(fn ($g) => ['name' => (string) $g->game, 'shortname' => $pages[$g->game] ?? null, 'replays' => (int) $g->replays])
                ->values()->all();
            usort($games, fn ($a, $b) => [$b['replays'], $a['name']] <=> [$a['replays'], $b['name']]);

            return ['games' => $games, 'replays' => (int) $rows->sum('replays')];
        })->all();
    }

    /** Listed replays on these servers' addresses, as `r` joined to the address `a`. */
    private static function replays(array $serverIds): Builder
    {
        return DB::table('lobby_server_address as a')
            ->join('replay as r', fn ($j) => $j->on('r.lobby_host', '=', 'a.host')->on('r.lobby_port', '=', 'a.port'))
            ->whereIn('a.lobby_server_id', $serverIds)->where('r.state', 'listed');
    }

    /**
     * @param  list<object>  $servers
     * @return list<array<string, mixed>>
     */
    private static function withFigures(array $servers): array
    {
        if ($servers === []) {
            return [];
        }
        $ids = array_map(fn ($s) => $s->id, $servers);
        $held = self::held($ids);
        $players = DB::table('player as p')->join('player_replay as r', 'r.player_id', '=', 'p.id')
            ->whereIn('p.lobby_server_id', $ids)->groupBy('p.lobby_server_id')
            ->selectRaw('p.lobby_server_id as server, count(distinct p.id) as players, count(distinct r.game_id) as replays')
            ->get()->keyBy('server');

        return array_map(function (object $s) use ($held, $players) {
            return [
                'id' => (int) $s->id,
                'slug' => (string) $s->slug,
                'name' => (string) $s->label,
                'description' => $s->description,
                'website' => $s->website,
                'discord' => $s->discord,
                'listed' => (bool) $s->listed,
                'icon' => self::pictureUrl($s, 'icon'),
                'banner' => self::pictureUrl($s, 'banner'),
                'games' => $held[$s->id]['games'] ?? [],
                'replays' => $held[$s->id]['replays'] ?? 0,
                'players' => (int) ($players[$s->id]->players ?? 0),
                'player_replays' => (int) ($players[$s->id]->replays ?? 0),
            ];
        }, $servers);
    }
}
