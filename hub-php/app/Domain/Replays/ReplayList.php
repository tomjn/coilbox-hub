<?php

namespace App\Domain\Replays;

use App\Data\Data;
use App\Data\DataException;
use App\Domain\Assets\AssetResolver;
use App\Domain\Gallery\GalleryQuery;
use App\Domain\Games\Factions;
use App\Domain\Maps\Labels;
use App\Domain\Maps\Listing;
use App\Support\HubCache;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The replays page (#666): every listed replay, newest match first, narrowed
 * by the query string. A replay in any other state appears nowhere here.
 *
 * Filters are an array with `game`, `map`, `player`, `min_players`,
 * `max_players`, `min_length` and `max_length` (minutes), `from` and `to`
 * (days in UTC, both included), `analysis`, `track`, `stats` and `bots` (`yes`
 * or `no`), `format` (one of FORMATS) and `page`. `server` is a lobby server's
 * slug (#799). With `account`, a number on that server, it names one player
 * (#798). `faction` is what a player played, as `replay_player.faction` holds
 * it, and `version` is a game version, so a replay matches when any player
 * played that faction or it was played on that version.
 */
final class ReplayList
{
    public const PAGE_SIZE = GalleryQuery::PAGE_SIZE;

    /** What the `analysis`, `track`, `stats` and `bots` filters may say. */
    public const HAS = ['yes', 'no'];

    /**
     * The quick length choices (#757), as the minutes `min_length` and
     * `max_length` they set.
     */
    public const LENGTHS = ['short' => [null, 15], 'medium' => [15, 30], 'long' => [30, null]];

    /** What the `format` filter may say. AIs count as seats. */
    public const FORMATS = ['1v1', 'teams', 'ffa'];

    /** The `replay` columns {@see cards} reads. */
    private const CARD_COLUMNS = ['r.game_id', 'r.game', 'r.game_version', 'r.map', 'r.started_at', 'r.duration', 'r.winners', 'r.player_count'];

    private const COUNTS = ['min_players', 'max_players', 'min_length', 'max_length'];

    private const KEYS = ['game', 'map', 'player', 'server', 'account', 'faction', 'version', 'min_players', 'max_players', 'min_length', 'max_length', 'from', 'to', 'analysis', 'track', 'stats', 'format', 'bots', 'page'];

    /**
     * Reads filters out of the query string. A value this cannot make sense of
     * is not applied, so a shared link never breaks.
     *
     * @param  array<string, string|list<string>>  $params
     * @return array<string, string|int|null>
     */
    public static function parseFilters(array $params): array
    {
        $one = function (string $key) use ($params): ?string {
            $value = $params[$key] ?? null;
            $value = trim((string) (is_array($value) ? ($value[0] ?? '') : $value));

            return $value === '' ? null : $value;
        };
        $filters = ['game' => $one('game'), 'map' => $one('map'), 'player' => $one('player'), 'server' => $one('server')];
        $account = $one('account') === null ? null : Players::number($one('account'));
        // A player is a server and an account number on it, so an account filters only with its server.
        $filters['account'] = $filters['server'] === null ? null : $account;
        $filters['faction'] = $one('faction');
        $filters['version'] = $one('version');
        foreach (self::COUNTS as $key) {
            $value = $one($key);
            $filters[$key] = $value !== null && ctype_digit($value) ? (int) $value : null;
        }
        foreach (['from', 'to'] as $key) {
            $value = $one($key);
            $day = $value === null ? false : DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            $filters[$key] = $day !== false && $day->format('Y-m-d') === $value ? $value : null;
        }
        foreach (['analysis', 'track', 'stats', 'bots'] as $key) {
            $value = $one($key);
            $filters[$key] = in_array($value, self::HAS, true) ? $value : null;
        }
        $filters['format'] = in_array($one('format'), self::FORMATS, true) ? $one('format') : null;
        $filters['page'] = GalleryQuery::parsePage($one('page'), self::PAGE_SIZE) ?? 1;

        return $filters;
    }

    /**
     * A link that keeps the current filters and changes some. A filter change
     * goes back to the first page.
     *
     * @param  array<string, string|int|null>  $current
     * @param  array<string, string|int|null>  $change
     */
    public static function href(array $current, array $change = []): string
    {
        $next = array_merge($current, ['page' => 1], $change);
        $pairs = [];
        foreach (self::KEYS as $key) {
            $value = $next[$key] ?? null;
            if ($value !== null && ! ($key === 'page' && $value === 1)) {
                $pairs[] = [$key, (string) $value];
            }
        }

        return $pairs === [] ? '/replays' : '/replays?'.GalleryQuery::queryString($pairs);
    }

    /**
     * Where a player's name leads: their page when {@see Players::links} has
     * one for the seat, else the replays of the name they played under.
     */
    public static function playerHref(string $name, ?string $page = null): string
    {
        return $page ?? self::href([], ['player' => $name]);
    }

    /**
     * The quick length choice the length filters match, or null when they
     * match none, as a length from "More filters" may not.
     *
     * @param  array<string, string|int|null>  $filters
     */
    public static function lengthChoice(array $filters): ?string
    {
        $chosen = array_search([$filters['min_length'], $filters['max_length']], self::LENGTHS, true);

        return $chosen === false ? null : $chosen;
    }

    /** @param array<string, string|int|null> $filters */
    public static function isFiltered(array $filters): bool
    {
        unset($filters['page']);

        return array_filter($filters, fn ($value) => $value !== null) !== [];
    }

    /**
     * One page of replays, each with its sides, and how many match in all.
     *
     * @param  array<string, string|int|null>  $filters
     * @param  array<string, array<string, array{key: string, name: string, game: string}>>|null  $known  the chosen game's {@see RecordedFactions::of()}, when the caller has read it
     * @return array{replays: list<array<string, mixed>>, count: int}
     */
    public static function page(array $filters, ?array $known = null): array
    {
        $query = self::query($filters, $known);
        $count = $query->count();
        // The game id makes the order total, so paging never shows one replay twice or skips one.
        $rows = $query->orderByDesc('r.started_at')->orderBy('r.game_id')->forPage($filters['page'], self::PAGE_SIZE)
            ->get(self::CARD_COLUMNS)->all();

        return ['count' => $count, 'replays' => self::cards($rows)];
    }

    /**
     * These replays as their cards show them, in the order given. One that is
     * not listed is left out.
     *
     * @param  list<string>  $ids
     * @return list<array<string, mixed>>
     */
    public static function cardsFor(array $ids): array
    {
        $rows = DB::table('replay as r')->where('r.state', 'listed')->whereIn('r.game_id', $ids)->get(self::CARD_COLUMNS)->keyBy('game_id');

        return self::cards(array_values(array_filter(array_map(fn (string $id) => $rows[$id] ?? null, $ids))));
    }

    /**
     * @param  list<object>  $rows  `replay` rows with CARD_COLUMNS
     * @return list<array<string, mixed>>
     */
    private static function cards(array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $ids = array_column($rows, 'game_id');
        $seats = DB::table('replay_player')->whereIn('game_id', $ids)->whereIn('kind', ['player', 'ai'])
            ->orderBy('ally_team')->orderBy('team')->orderByDesc('kind')->orderBy('number')
            ->get(['game_id', 'kind', 'number', 'name', 'ally_team', 'faction'])->groupBy('game_id');
        $links = Players::links($ids);
        $units = self::unitNames($rows, $seats->flatten(1)->pluck('faction')->filter()->unique()->values()->all());
        $logos = RecordedFactions::logos(collect($rows)->flatMap(fn ($row) => collect($seats[$row->game_id] ?? [])->pluck('faction')->filter()->map(fn ($f) => [(string) $row->game, (string) $f]))->unique()->values()->all());
        $analysed = DB::table('replay_analysis')->whereIn('game_id', $ids)->pluck('game_id')->flip();
        $tracked = DB::table('replay_track')->where('state', 'listed')->whereIn('game_id', $ids)->pluck('game_id')->flip();
        $statted = DB::table('replay_stats')->whereIn('game_id', $ids)->pluck('game_id')->flip();

        return array_map(function (object $row) use ($seats, $links, $units, $logos, $analysed, $tracked, $statted) {
            $winners = json_decode((string) $row->winners, true) ?: [];
            $sides = [];
            foreach ($seats[$row->game_id] ?? [] as $seat) {
                $ally = $seat->ally_team === null ? null : (int) $seat->ally_team;
                $sides[$ally ?? ''] ??= ['number' => $ally === null ? null : $ally + 1, 'won' => in_array($ally, $winners, true), 'players' => []];
                $sides[$ally ?? '']['players'][] = [
                    'name' => $seat->name,
                    'ai' => $seat->kind === 'ai',
                    'href' => $seat->kind === 'ai' ? null : self::playerHref($seat->name, $links[$row->game_id][(int) $seat->number] ?? null),
                    // A start unit the catalogue gives no faction reads better by the name the game shows for it.
                    'faction' => $units[$row->game][$seat->faction ?? ''] ?? ($seat->faction ?: null),
                    'logo' => RecordedFactions::logo($logos, (string) $row->game, $seat->faction),
                ];
            }

            $sizes = array_map(fn (array $side) => count($side['players']), array_values($sides));

            return [
                'game_id' => $row->game_id,
                'format' => self::formatLabel($sizes),
                'bots' => count(array_filter(array_merge(...array_column(array_values($sides), 'players')), fn (array $player) => $player['ai'])),
                'game' => $row->game,
                'game_version' => $row->game_version,
                'map' => $row->map,
                'started_at' => str_replace(' ', 'T', substr((string) $row->started_at, 0, 19)).'Z',
                'duration' => (int) $row->duration,
                'player_count' => (int) $row->player_count,
                'decided' => $winners !== [],
                'analysis' => isset($analysed[$row->game_id]),
                'track' => isset($tracked[$row->game_id]),
                'stats' => isset($statted[$row->game_id]),
                'sides' => array_values($sides),
            ];
        }, $rows);
    }

    /**
     * What the filter lists offer. `games` and `maps` are those with a listed
     * replay, and `servers` the listed lobby servers with one, by slug. A
     * chosen server stays in the list, listed or not. `factions` and
     * `versions` are those of the chosen game's listed replays, and empty
     * until a game is chosen. A faction is a side name or a unit name, as
     * `replay_player.faction` holds it, and is shown by the game's name for it.
     * Versions are newest first as release numbers say, as the game's page
     * lists them.
     *
     * @param  array<string, string|int|null>  $filters
     * @param  array<string, array<string, array{key: string, name: string, game: string}>>|null  $known  the chosen game's {@see RecordedFactions::of()}, when the caller has read it
     * @return array{games: list<string>, maps: list<string>, servers: array<string, string>, factions: array<string, string>, versions: list<string>}
     */
    public static function options(array $filters = [], ?array $known = null): array
    {
        $held = function (string $column): array {
            $values = DB::table('replay')->where('state', 'listed')->distinct()->pluck($column)->filter()->all();
            natcasesort($values);

            return array_values($values);
        };
        $game = $filters['game'] ?? null;

        return [
            'games' => $held('game'),
            'maps' => $held('map'),
            'servers' => self::servers($filters['server'] ?? null),
            'factions' => $game === null ? [] : self::factions($game, $known ?? RecordedFactions::of([$game])),
            'versions' => $game === null ? [] : self::versions($game),
        ];
    }

    /**
     * The names of the listed servers that have listed replays, by slug, and
     * the chosen one. A server with no slug cannot be named in an address, so
     * it is not offered.
     *
     * @return array<string, string>
     */
    private static function servers(?string $chosen): array
    {
        $rows = DB::table('lobby_server')->whereNotNull('slug')->where(fn (Builder $q) => $q->where('listed', true)->when($chosen !== null, fn (Builder $w) => $w->orWhere('slug', $chosen)))
            ->orderBy('label')->orderBy('id')->get(['id', 'slug', 'label', 'listed']);
        $held = LobbyServerPages::held($rows->pluck('id')->map(fn ($id) => (int) $id)->all());
        $servers = [];
        foreach ($rows as $row) {
            if ($row->slug === $chosen || (bool) $row->listed && isset($held[$row->id])) {
                $servers[(string) $row->slug] = (string) $row->label;
            }
        }

        return $servers;
    }

    /**
     * What players of the game's listed replays played, as the faction a
     * filter takes and the name to show for it, by name. A value the hub
     * places in a catalogue faction is offered as that faction's key, shown by
     * its name, and one it cannot place as recorded. A random side is no faction.
     *
     * @param  array<string, array<string, array{key: string, name: string, game: string}>>  $known  from {@see RecordedFactions::of()}
     * @return array<string, string>
     */
    private static function factions(string $game, array $known): array
    {
        $keys = DB::table('replay_player as p')->join('replay as r', 'r.game_id', '=', 'p.game_id')
            ->where('r.state', 'listed')->where('r.game', $game)->where('p.kind', 'player')->whereNotNull('p.faction')
            ->distinct()->pluck('p.faction')->filter(fn ($key) => ! Factions::isRandomFaction(['key' => $key, 'name' => $key]))
            ->map(fn ($key) => (string) $key)->values()->all();
        // A start unit is offered as the faction it starts (#867), so Legion and `legcom` are one choice.
        $names = self::unitNames([(object) ['game' => $game]], $keys)[$game] ?? [];
        $factions = [];
        foreach ($keys as $key) {
            $placed = RecordedFactions::place($known, $game, $key);
            $factions[$placed['key'] ?? $key] = $placed['name'] ?? $names[$key] ?? $key;
        }
        uasort($factions, strnatcasecmp(...));

        return $factions;
    }

    /**
     * The faction filter's choice as {@see Factions()} offers it: the faction's
     * key when the hub places the value, else the value. Null when the game
     * has no replay of it, which is how a faction left over from another game
     * is dropped.
     *
     * @param  array<string, string>  $offered  from {@see options()}
     * @param  array<string, array<string, array{key: string, name: string, game: string}>>  $known  from {@see RecordedFactions::of()}
     */
    public static function offeredFaction(string $game, ?string $faction, array $offered, array $known): ?string
    {
        if ($faction === null) {
            return null;
        }
        $faction = RecordedFactions::place($known, $game, $faction)['key'] ?? $faction;

        return isset($offered[$faction]) ? $faction : null;
    }

    /**
     * The recorded values, in lower case, that count as the filter's faction
     * in the chosen game.
     *
     * @param  array<string, array<string, array{key: string, name: string, game: string}>>  $of  from {@see RecordedFactions::of()}
     * @return non-empty-list<string>
     */
    private static function spellings(string $game, string $faction, array $of): array
    {
        $value = mb_strtolower(trim($faction));
        $known = $of[$game] ?? [];
        $placed = $known[$value] ?? null;
        if ($placed === null) {
            return [$value];
        }

        return array_keys(array_filter($known, fn (array $f) => $f['key'] === $placed['key']));
    }

    /** @return list<string> */
    private static function versions(string $game): array
    {
        $versions = DB::table('replay')->where('state', 'listed')->where('game', $game)->whereNotNull('game_version')->where('game_version', '!=', '')
            ->distinct()->pluck('game_version')->map(fn ($version) => (string) $version)->all();
        usort($versions, fn (string $a, string $b) => strnatcasecmp($b, $a));

        return $versions;
    }

    /**
     * How many listed replays a game or map has, for the link on its page.
     * None when they cannot be counted, so that page still renders.
     *
     * @param  'game'|'map'  $column
     */
    public static function countOf(string $column, string $value): int
    {
        try {
            return DB::table('replay')->where('state', 'listed')->where($column, $value)->count();
        } catch (QueryException) {
            return 0;
        }
    }

    /**
     * The slug, title, size and minimap of each listed map, by map name. A map
     * that is not listed is left out, so it shows no picture here either.
     *
     * @param  list<string>  $names
     * @return array<string, array{slug: string, title: string, width: int|float, height: int|float, picture: array<string, mixed>}>
     */
    public static function maps(array $names): array
    {
        $names = array_values(array_unique($names));
        if ($names === []) {
            return [];
        }
        sort($names);
        try {
            // A failed read throws out of the loader, so an error answer is never cached.
            // The key's version changes when the shape does, so entries cached in an older shape are not read.
            return HubCache::remember('replays:maps:v2:'.md5(json_encode($names)), [HubCache::MAPS, HubCache::ASSETS], HubCache::WEEKS, function () use ($names) {
                $rows = array_map(fn (object $row) => [
                    'map_name' => (string) $row->map_name, 'slug' => (string) $row->slug, 'display_name' => $row->display_name,
                    'map_version' => $row->map_version, 'width_elmos' => (int) $row->width_elmos, 'height_elmos' => (int) $row->height_elmos,
                ], DB::table('map')->where('listed', true)->whereIn('map_name', $names)
                    ->get(['map_name', 'slug', 'display_name', 'map_version', 'width_elmos', 'height_elmos'])->all());
                $pictures = Listing::pictures(Data::anon(), $rows);
                $maps = [];
                foreach ($rows as $row) {
                    $maps[$row['map_name']] = [
                        'slug' => $row['slug'],
                        'title' => Labels::title($row['display_name'], $row['map_name'], $row['map_version'] ?? null),
                        'width' => $row['width_elmos'],
                        'height' => $row['height_elmos'],
                        'picture' => $pictures[$row['map_name']],
                    ];
                }

                return $maps;
            });
        } catch (DataException|QueryException) {
            return [];
        }
    }

    /**
     * How a match was played, from each side's seats: "3 v 3", "6 way FFA",
     * or a player count when everybody was on one side.
     *
     * @param  list<int>  $sizes
     */
    public static function formatLabel(array $sizes): string
    {
        if (count($sizes) <= 1) {
            $seats = array_sum($sizes);

            return $seats === 1 ? '1 player' : $seats.' players';
        }
        if (count($sizes) >= 3 && max($sizes) === 1) {
            return count($sizes).' way FFA';
        }

        return implode(' v ', $sizes);
    }

    /** The drawing that stands in for a map with no picture here. @return array<string, mixed> */
    public static function placeholder(string $mapName): array
    {
        return AssetResolver::resolveAsset(AssetResolver::map($mapName), []);
    }

    /** @param array<string, string|int|null> $filters */
    private static function query(array $filters, ?array $known = null): Builder
    {
        $query = DB::table('replay as r')->where('r.state', 'listed');
        foreach (['game', 'map'] as $column) {
            if ($filters[$column] !== null) {
                $query->where('r.'.$column, $filters[$column]);
            }
        }
        // The whole name in any case. Spectators and AIs are not players.
        if ($filters['player'] !== null) {
            $query->whereExists(fn (Builder $q) => $q->from('replay_player as p')->whereColumn('p.game_id', 'r.game_id')
                ->where('p.kind', 'player')->whereRaw('lower(p.name) = ?', [mb_strtolower($filters['player'])]));
        }
        // Every replay the player is in, whatever name they played under. None for a player who hid their page (#797).
        if ($filters['account'] !== null) {
            $query->whereIn('r.game_id', PlayerClaims::leaveOutHidden(DB::table('player_replay as pr')->join('player as pl', 'pl.id', '=', 'pr.player_id')
                ->join('lobby_server as s', 's.id', '=', 'pl.lobby_server_id')
                ->where('s.slug', $filters['server'])->where('pl.account_id', $filters['account']), 'pl')->select('pr.game_id'));
        }
        if ($filters['server'] !== null) {
            $query->whereExists(fn (Builder $q) => $q->from('lobby_server_address as a')->join('lobby_server as sv', 'sv.id', '=', 'a.lobby_server_id')
                ->whereColumn('a.host', 'r.lobby_host')->whereColumn('a.port', 'r.lobby_port')->where('sv.slug', $filters['server']));
        }
        // Any human player. A seat's AI and spectators are not players.
        if ($filters['faction'] !== null) {
            // Every spelling of the faction the game's players recorded, such as Legion and `legcom` (#867).
            $spellings = $filters['game'] === null ? null : self::spellings($filters['game'], $filters['faction'], $known ?? RecordedFactions::of([$filters['game']]));
            $query->whereExists(fn (Builder $q) => $q->from('replay_player as f')->whereColumn('f.game_id', 'r.game_id')
                ->where('f.kind', 'player')->when(
                    $spellings === null,
                    // Without a game nothing says which catalogue to place a value in, so only that exact value counts.
                    fn (Builder $w) => $w->where('f.faction', $filters['faction']),
                    fn (Builder $w) => $w->whereRaw('lower(f.faction) in ('.implode(', ', array_fill(0, count($spellings), '?')).')', $spellings),
                ));
        }
        if ($filters['version'] !== null) {
            $query->where('r.game_version', $filters['version']);
        }
        if ($filters['min_players'] !== null) {
            $query->where('r.player_count', '>=', $filters['min_players']);
        }
        if ($filters['max_players'] !== null) {
            $query->where('r.player_count', '<=', $filters['max_players']);
        }
        if ($filters['min_length'] !== null) {
            $query->where('r.duration', '>=', $filters['min_length'] * 60);
        }
        if ($filters['max_length'] !== null) {
            $query->where('r.duration', '<=', $filters['max_length'] * 60);
        }
        if ($filters['from'] !== null) {
            $query->where('r.started_at', '>=', $filters['from'].' 00:00:00');
        }
        if ($filters['to'] !== null) {
            $query->where('r.started_at', '<=', $filters['to'].' 23:59:59');
        }
        if ($filters['analysis'] !== null) {
            $query->whereExists(
                fn (Builder $q) => $q->from('replay_analysis as a')->whereColumn('a.game_id', 'r.game_id'),
                'and',
                $filters['analysis'] === 'no',
            );
        }
        if ($filters['bots'] !== null) {
            $query->whereExists(
                fn (Builder $q) => $q->from('replay_player as b')->whereColumn('b.game_id', 'r.game_id')->where('b.kind', 'ai'),
                'and',
                $filters['bots'] === 'no',
            );
        }
        if ($filters['format'] !== null) {
            // Each side's seats, players and AIs alike. A seat with no ally team is a side of its own.
            $sides = DB::table('replay_player')->whereIn('kind', ['player', 'ai'])
                ->groupBy('game_id', DB::raw('coalesce(ally_team, -1)'))->select('game_id', DB::raw('count(*) as seats'));
            [$count, $largest] = match ($filters['format']) {
                '1v1' => ['= 2', '= 1'],
                'teams' => ['>= 2', '>= 2'],
                'ffa' => ['>= 3', '= 1'],
            };
            $query->whereIn('r.game_id', DB::query()->fromSub($sides, 's')->groupBy('s.game_id')
                ->havingRaw('count(*) '.$count)->havingRaw('max(s.seats) '.$largest)->select('s.game_id'));
        }
        // A track that is still on its way or being checked is not there to download.
        if ($filters['track'] !== null) {
            $query->whereExists(
                fn (Builder $q) => $q->from('replay_track as t')->whereColumn('t.game_id', 'r.game_id')->where('t.state', 'listed'),
                'and',
                $filters['track'] === 'no',
            );
        }
        // A stats file still waiting for its check is not kept, so it does not count.
        if ($filters['stats'] !== null) {
            $query->whereExists(
                fn (Builder $q) => $q->from('replay_stats as st')->whereColumn('st.game_id', 'r.game_id'),
                'and',
                $filters['stats'] === 'no',
            );
        }

        return $query;
    }

    /**
     * The catalogue's full names for the factions that are unit names, by game
     * and unit name.
     *
     * @param  list<object>  $rows
     * @param  list<string>  $factions
     * @return array<string, array<string, string>>
     */
    public static function unitNames(array $rows, array $factions): array
    {
        if ($factions === []) {
            return [];
        }
        $found = DB::table('game as g')->join('game_unit as u', 'u.game_id', '=', 'g.id')
            ->whereNull('g.hidden_at')->whereIn('g.display_name', array_values(array_unique(array_column($rows, 'game'))))
            ->whereIn('u.unit_name', $factions)->whereNotNull('u.full_name')
            ->get(['g.display_name', 'u.unit_name', 'u.full_name']);
        $names = [];
        foreach ($found as $unit) {
            $names[$unit->display_name][$unit->unit_name] = $unit->full_name;
        }

        return $names;
    }
}
