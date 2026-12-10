<?php

namespace App\Domain\Replays;

use App\Domain\Games\Factions;
use App\Domain\Maps\MapPage;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What a player's page shows (#793), added up on each view from the player's
 * `player_replay` rows and the replays they point at. A replay counts once,
 * under the player's first seat in it. {@see Players::workedOut} says when
 * those rows last changed.
 */
final class PlayerPage
{
    /** Weeks in the games per week chart, the current one included. About a quarter of a year. */
    public const WEEKS = 12;

    /** Maps shown. Each reads every start on its map, as the map's own page does. */
    public const MAPS = 5;

    /** Replays on one page of the list. Fills whole rows of two, three or four cards. */
    public const REPLAYS = 12;

    /** Players in each of the played with and played against lists (#794). */
    public const COMPANY = 10;

    /** @return array<string, mixed> */
    public static function figures(object $player): array
    {
        $matches = self::matches((int) $player->id);

        $games = $sizes = $factions = [];
        $unknown = 0;
        $seats = self::sideSizes((int) $player->id);
        // A start unit counts under the faction it starts (#867), read once for every game.
        $known = RecordedFactions::of($matches->pluck('game')->map(strval(...))->all());
        foreach ($matches as $m) {
            self::tally($games, (string) $m->game, ['name' => (string) $m->game], $m);
            $size = ReplayList::formatLabel($seats[$m->game_id]);
            self::tally($sizes, $size, ['name' => $size], $m);
            // The start script's side when a player left the choice to the game does not say what it chose.
            if ($m->faction === null || Factions::isRandomFaction(['key' => $m->faction, 'name' => $m->faction])) {
                $unknown++;
            } else {
                $placed = RecordedFactions::place($known, (string) $m->game, $m->faction);
                // Two factions of one name stay apart, and a value that is not placed keeps its own row.
                self::tally($factions, json_encode([$m->game, $placed === null ? 'r:'.$m->faction : 'f:'.$placed['key']]), ['name' => $placed['name'] ?? (string) $m->faction, 'game' => (string) $m->game, 'recorded' => $placed === null], $m);
            }
        }
        // A faction that is a unit name reads better by the name the game shows for it.
        $units = ReplayList::unitNames($matches->all(), array_values(array_unique(array_column(array_filter($factions, fn (array $f) => $f['recorded']), 'name'))));
        $factions = array_map(fn (array $f) => ['name' => $f['recorded'] ? $units[$f['game']][$f['name']] ?? $f['name'] : $f['name']] + $f, $factions);

        $maps = $matches->filter(fn ($m) => (string) $m->map !== '')->groupBy('map')
            ->sortBy(fn (Collection $on, $name) => [-$on->count(), (string) $name]);

        return [
            'replays' => $matches->count(),
            'time' => (int) $matches->sum('duration'),
            'first' => self::iso((string) $matches->min('played_at')),
            'last' => self::iso((string) $matches->max('played_at')),
            'weeks' => self::weeks($matches),
            'names' => array_values(array_filter(Players::names((int) $player->id), fn (array $n) => $n['name'] !== $player->name)),
            'games' => self::ordered($games),
            'sizes' => self::ordered($sizes),
            'factions' => self::ordered($factions),
            'unknown_factions' => $unknown,
            'map_count' => $maps->count(),
            'maps' => self::maps($maps->take(self::MAPS)),
            'milestones' => PlayerMilestones::of($matches),
        ] + self::company($player, $matches);
    }

    /**
     * One page of the player's replays, newest first, as cards. A replay that
     * does not say when it was played is dated when it was sent.
     *
     * @return list<array<string, mixed>>
     */
    public static function replays(int $playerId, int $page): array
    {
        $dates = DB::table('player_replay')->where('player_id', $playerId)->select('game_id', 'played_at')->distinct()
            ->orderByDesc('played_at')->orderBy('game_id')->forPage($page, self::REPLAYS)->get()->pluck('played_at', 'game_id');

        return array_map(
            fn (array $card) => ['started_at' => self::iso((string) $dates[$card['game_id']])] + $card,
            ReplayList::cardsFor($dates->keys()->map(strval(...))->all()),
        );
    }

    /** One row for each replay, with the player's seat and where their team started. */
    private static function matches(int $playerId): Collection
    {
        $rows = DB::table('player_replay as p')
            ->join('replay as r', 'r.game_id', '=', 'p.game_id')
            ->join('replay_player as s', fn ($j) => $j->on('s.game_id', '=', 'p.game_id')->on('s.number', '=', 'p.number')->where('s.kind', 'player'))
            ->leftJoin('replay_team as t', fn ($j) => $j->on('t.game_id', '=', 's.game_id')->on('t.team', '=', 's.team'))
            ->where('p.player_id', $playerId)->orderBy('p.game_id')->orderBy('p.number')
            ->get(['p.game_id', 'p.played_at', 'r.game', 'r.map', 'r.duration', 'r.winners', 's.faction', 's.team', 's.ally_team', 's.won', 't.start_x', 't.start_z', 't.won as team_won'])
            ->unique('game_id')->values();

        return $rows->map(function (object $m) {
            $m->decided = (json_decode((string) $m->winners, true) ?: []) !== [];

            return $m;
        });
    }

    /**
     * The players who shared the most replays with this one, on the same ally
     * team (`with`) and on another (`against`), with this player's record in
     * those replays. A hidden player is left out. Another player counts once
     * in a replay, by their first seat, and a replay that does not say which
     * ally team a seat was on counts for neither list. `with_count` and
     * `against_count` are how many players each list would have with no limit,
     * and `with_games` and `against_games` how many replays are behind each.
     *
     * @param  Collection<int, object>  $matches  {@see matches}
     * @return array<string, mixed>
     */
    private static function company(object $player, Collection $matches): array
    {
        $id = (int) $player->id;
        $mine = $matches->keyBy('game_id');
        $seats = PlayerClaims::leaveOutHidden(DB::table('player_replay as q')->join('player as p', 'p.id', '=', 'q.player_id')
            ->join('replay_player as s', fn ($j) => $j->on('s.game_id', '=', 'q.game_id')->on('s.number', '=', 'q.number')->where('s.kind', 'player'))
            ->whereIn('q.game_id', DB::table('player_replay')->where('player_id', $id)->select('game_id'))
            ->where('q.player_id', '!=', $id)->orderBy('q.game_id')->orderBy('q.number'), 'p')
            ->get(['q.game_id', 'q.player_id', 's.ally_team']);

        $rows = ['with' => [], 'against' => []];
        $games = ['with' => [], 'against' => []];
        $counted = [];
        foreach ($seats as $seat) {
            $once = $seat->player_id.':'.$seat->game_id;
            if (isset($counted[$once])) {
                continue;
            }
            // Marked before the ally team is checked, so a later seat never stands in for a first seat that has none.
            $counted[$once] = true;
            $match = $mine[$seat->game_id] ?? null;
            if ($match === null || $match->ally_team === null || $seat->ally_team === null) {
                continue;
            }
            $side = (int) $seat->ally_team === (int) $match->ally_team ? 'with' : 'against';
            self::tally($rows[$side], (string) $seat->player_id, ['id' => (int) $seat->player_id], $match);
            $games[$side][$seat->game_id] = true;
        }

        // Most replays together first. The id keeps the order the same on every view.
        $top = array_map(function (array $list) {
            usort($list, fn ($a, $b) => [$b['replays'], $a['id']] <=> [$a['replays'], $b['id']]);

            return array_slice($list, 0, self::COMPANY);
        }, $rows);
        $names = DB::table('player')->whereIn('id', array_merge(array_column($top['with'], 'id'), array_column($top['against'], 'id')))
            ->get(['id', 'name', 'account_id'])->keyBy('id');
        $named = fn (array $list) => array_map(fn (array $r) => [
            'name' => (string) $names[$r['id']]->name,
            'href' => Players::href((string) $player->slug, (int) $names[$r['id']]->account_id),
        ] + $r, $list);

        return [
            'with' => $named($top['with']), 'with_count' => count($rows['with']), 'with_games' => count($games['with']),
            'against' => $named($top['against']), 'against_count' => count($rows['against']), 'against_games' => count($games['against']),
        ];
    }

    /**
     * The seats on each side of each of the player's replays, largest side
     * first. AIs count as seats.
     *
     * @return array<string, list<int>>
     */
    private static function sideSizes(int $playerId): array
    {
        return DB::table('replay_player')->whereIn('game_id', DB::table('player_replay')->where('player_id', $playerId)->select('game_id'))
            ->whereIn('kind', ['player', 'ai'])->groupBy('game_id', 'ally_team')->selectRaw('game_id, count(*) as seats')->get()
            ->groupBy('game_id')->map(fn (Collection $sides) => $sides->map(fn ($s) => (int) $s->seats)->sortDesc()->values()->all())->all();
    }

    /** @param array<string, array<string, mixed>> $rows */
    private static function tally(array &$rows, string $key, array $row, object $match): void
    {
        $rows[$key] ??= $row + ['replays' => 0, 'decided' => 0, 'won' => 0];
        $rows[$key]['replays']++;
        $rows[$key]['decided'] += $match->decided ? 1 : 0;
        $rows[$key]['won'] += $match->decided && $match->won ? 1 : 0;
    }

    /** Most replays first. @return list<array<string, mixed>> */
    private static function ordered(array $rows): array
    {
        $rows = array_values($rows);
        usort($rows, fn ($a, $b) => [$b['replays'], $a['name'], $a['game'] ?? ''] <=> [$a['replays'], $b['name'], $b['game'] ?? '']);

        return $rows;
    }

    /**
     * Replays in each of the last weeks, oldest first. A week starts on Monday
     * in UTC.
     *
     * @return list<array{from: string, replays: int}>
     */
    private static function weeks(Collection $matches): array
    {
        $counts = $matches->countBy(fn ($m) => Carbon::parse($m->played_at, 'UTC')->startOfWeek(Carbon::MONDAY)->toDateString());
        $week = Carbon::now('UTC')->startOfWeek(Carbon::MONDAY)->subWeeks(self::WEEKS - 1);
        $out = [];
        for ($i = 0; $i < self::WEEKS; $i++, $week->addWeek()) {
            $out[] = ['from' => $week->toDateString(), 'replays' => $counts[$week->toDateString()] ?? 0];
        }

        return $out;
    }

    /**
     * Each map with its record and the start areas the player started in, which
     * are numbered as on the map's page. `areas` is null when the hub cannot
     * read the map's size and positions from its catalogue.
     *
     * @param  Collection<string, Collection<int, object>>  $maps
     * @return list<array<string, mixed>>
     */
    private static function maps(Collection $maps): array
    {
        $names = $maps->keys()->map(strval(...))->all();
        $catalogue = ReplayList::maps($names);
        $out = [];
        foreach ($maps as $name => $matches) {
            $name = (string) $name;
            $map = $catalogue[$name] ?? null;
            $facts = $map === null ? null : self::facts($map['slug']);
            $areas = null;
            $from = 0;
            if ($facts !== null) {
                $starts = self::marked(MapTotals::starts($name), $matches->keyBy('game_id'));
                $areas = StartAreas::mine($starts, $facts['points']['start'] ?? [], $map['width'], $map['height']);
                $from = count(array_filter($starts, fn ($s) => $s['mine'] ?? false));
            }
            $out[] = [
                'name' => $name,
                'map' => $map,
                'replays' => $matches->count(),
                'decided' => $matches->where('decided', true)->count(),
                'won' => $matches->where('decided', true)->where('won', true)->count(),
                'areas' => $areas,
                'areas_from' => $from,
            ];
        }

        return $out;
    }

    /** The map catalogue's facts, or null when they cannot be read. @return array<string, mixed>|null */
    private static function facts(string $slug): ?array
    {
        try {
            return MapPage::cached($slug)['facts'] ?? null;
        } catch (QueryException) {
            return null;
        }
    }

    /**
     * Marks the player's own start in each replay among all the map's starts.
     *
     * @param  list<array{game_id: string, x: float, z: float, won: ?bool}>  $starts
     * @param  Collection<string, object>  $matches  the player's matches on the map, by game id
     * @return list<array{game_id: string, x: float, z: float, won: ?bool, mine?: bool}>
     */
    private static function marked(array $starts, Collection $matches): array
    {
        $found = [];
        foreach ($starts as &$start) {
            $m = $matches[$start['game_id']] ?? null;
            if ($m !== null && ! isset($found[$start['game_id']]) && $m->start_x !== null && $m->start_z !== null
                && $start['x'] === (float) $m->start_x && $start['z'] === (float) $m->start_z
                && $start['won'] === ($m->decided ? (bool) $m->team_won : null)) {
                $start['mine'] = $found[$start['game_id']] = true;
            }
        }
        unset($start);

        return $starts;
    }

    private static function iso(string $time): string
    {
        return str_replace(' ', 'T', substr($time, 0, 19)).'Z';
    }
}
