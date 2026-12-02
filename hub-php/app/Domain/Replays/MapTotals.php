<?php

namespace App\Domain\Replays;

use App\Supabase\Local\Values;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * What listed replays say about each map version (#669), for the map's page.
 * Each listed replay has one share in `replay_map_share`: its length, where
 * each team started and whether it won, its heat grids, its sides and its
 * factions. The grids are also added up in `replay_map_total`, so a page view
 * does not add them again. {@see refresh} is the only writer of both.
 */
final class MapTotals
{
    /** The heat layers, in the map card's order. */
    private const LAYERS = ['orders', 'deaths', 'damage'];

    /** The team size bands the maps list filters by. */
    public const BANDS = ['1v1', 'small', 'large', 'ffa'];

    /** The most seats on the largest side of a small team match, where BAR's autohosts draw the line. */
    private const SMALL_TEAM_SEATS = 5;

    /**
     * Makes the totals hold what this replay says now: adds a newly listed
     * one, swaps its share when its facts change, and takes it out once it is
     * no longer listed. Safe to call again. Call it after any change to a
     * replay's state, order heat or kept analysis.
     */
    public static function refresh(string $gameId): void
    {
        DB::transaction(function () use ($gameId) {
            // Locked first, so two changes to one replay cannot both add it.
            $replay = DB::table('replay')->where('game_id', $gameId)->lockForUpdate()->first();
            $old = DB::table('replay_map_share')->where('game_id', $gameId)->lockForUpdate()->first();
            $new = $replay === null || $replay->state !== 'listed' || $replay->map === null ? null : self::share($replay);

            $changes = [];
            if ($old !== null) {
                self::gather($changes, $old->map, json_decode($old->layers, true) ?: [], -1);
                DB::table('replay_map_share')->where('game_id', $gameId)->delete();
            }
            if ($new !== null) {
                self::gather($changes, $replay->map, $new['layers'], 1);
                DB::table('replay_map_share')->insert([
                    'game_id' => $gameId, 'map' => $replay->map, 'duration' => (int) $replay->duration,
                    'starts' => json_encode($new['starts']), 'layers' => json_encode((object) $new['layers']), 'counted_at' => Values::now(),
                    'game' => $replay->game, 'sides' => $new['sides'], 'largest_side' => $new['largest_side'],
                    'figures' => json_encode((object) $new['figures']),
                ]);
            }
            // One order for every writer, so two replays on one map cannot deadlock.
            ksort($changes);
            foreach ($changes as $change) {
                self::apply($change);
            }
            $maps = array_unique(array_filter([$old?->map, $new === null ? null : $replay->map], fn ($map) => $map !== null));
            sort($maps, SORT_STRING);
            foreach ($maps as $map) {
                Figures::stamp('map', $map);
            }
        });
    }

    /**
     * What the map's page shows, or null when no listed replay was played on
     * the map. Each figure comes with the number of replays behind it.
     *
     * @param  array<string, mixed>  $facts  the map catalogue's facts
     * @param  array<string, mixed>  $picture  its minimap
     * @return array<string, mixed>|null
     */
    public static function page(string $slug, string $mapName, array $facts, array $picture): ?array
    {
        try {
            $shares = self::shares($mapName);
        } catch (QueryException) {
            return null;
        }
        if ($shares->isEmpty()) {
            return null;
        }

        $starts = self::startsIn($shares);
        $withStarts = count(array_unique(array_column($starts, 'game_id')));
        [$width, $height] = [$facts['width_elmos'], $facts['height_elmos']];
        $areas = StartAreas::of($starts, $facts['points']['start'] ?? [], $width, $height);

        $analysed = DB::table('replay_map_share as s')->join('replay_analysis as a', 'a.game_id', '=', 's.game_id')
            ->where('s.map', $mapName)->where('a.facts->v', AnalysisFacts::VERSION)->count();

        $layers = [];
        foreach (self::grids($mapName, $facts) as $key => $grid) {
            $layer = ReplayPage::cardLayer($key, $grid['heat'], '/map/'.rawurlencode($slug).'/heat.png');
            // Orders come from the replay file. Deaths and damage come from analyses.
            [$games, $listed] = $key === 'orders' ? [$grid['replays'], null] : [$analysed, $shares->count()];
            $layer['label'] .= ' ('.Figures::replays($games).')';
            $layer['legend'] .= ', '.Figures::behind($games, $listed);
            $layers[$key] = $layer;
        }

        $lengths = $shares->pluck('duration')->map(fn ($d) => (int) $d)->sort()->values();

        [$sizes, $factions] = self::sidesAndFactions($shares);

        return [
            'matches' => $shares->count(),
            // The two middle lengths of an even number, halved, as `lengthSummary` does.
            'median' => (int) round($lengths->median()),
            'shortest' => $lengths->first(),
            'longest' => $lengths->last(),
            'areas' => $areas,
            'areas_from' => $withStarts,
            'sizes' => $sizes,
            'factions' => $factions,
            'worked_out_at' => Figures::workedOut('map', $mapName),
            'card' => [
                'map' => ['width' => $width, 'height' => $height],
                'picture' => $picture,
                'boxes' => [],
                // Most taken last, so its marker is the one on top.
                'starts' => array_map(fn ($a) => [
                    'left' => $a['x'] / $width * 100, 'top' => $a['z'] / $height * 100, 'colour' => '#ffffff', 'number' => $a['number'],
                    'name' => 'Start area '.$a['number'].', '.self::record($a),
                    'caption' => 'Start area '.$a['number'].' is '.round($a['x'] / $width * 100).'% across and '.round($a['z'] / $height * 100).'% down, '.self::record($a).'.',
                ], array_reverse($areas)),
                'starts_label' => 'Start areas ('.Figures::replays($withStarts).')',
                'layers' => $layers,
                'no_heat' => Figures::NONE,
                'no_boxes' => null,
            ],
        ];
    }

    /**
     * The headline over the team sizes, naming the one played most, or null
     * when none is ahead of the rest.
     *
     * @param  list<array{size: string, replays: int}>  $sizes  the most played first
     */
    public static function mostPlayed(array $sizes): ?string
    {
        $leader = self::leader($sizes);
        if ($leader === null) {
            return null;
        }
        $of = array_sum(array_column($sizes, 'replays'));
        $top = $sizes[0]['replays'];

        return ($top * 2 > $of ? 'Mostly ' : 'Most often ').GameTotals::sizeLabel($leader)
            .': '.(int) round($top * 100 / $of).'% of '.Figures::replays($of);
    }

    /**
     * The size played more than any other, or null when none is ahead.
     *
     * @param  list<array{size: string, replays: int}>  $sizes  the most played first
     */
    private static function leader(array $sizes): ?string
    {
        return $sizes === [] || $sizes[0]['replays'] === ($sizes[1]['replays'] ?? 0) ? null : $sizes[0]['size'];
    }

    /**
     * How each map with listed replays is played, for the maps list: its
     * matches that started in the last `$days` days, and the team size band
     * played most over all of them, null when none is ahead.
     *
     * @return array<string, array{recent: int, band: ?string}> by map name
     *
     * @throws QueryException when MariaDB cannot be read
     */
    public static function played(int $days): array
    {
        $rows = DB::table('replay_map_share as s')->join('replay as r', 'r.game_id', '=', 's.game_id')
            ->where('r.state', 'listed')
            ->groupBy('s.map', 's.sides', 's.largest_side')
            ->select('s.map', 's.sides', 's.largest_side')
            ->selectRaw('count(*) as matches, sum(case when r.started_at >= ? then 1 else 0 end) as recent', [now('UTC')->subDays($days)->format('Y-m-d H:i:s')])
            ->get();

        $maps = [];
        foreach ($rows as $row) {
            $maps[$row->map] ??= ['recent' => 0, 'sum' => []];
            $maps[$row->map]['recent'] += (int) $row->recent;
            // A match with nobody on a side says nothing about team sizes.
            if ($row->sides !== null) {
                $band = self::band((int) $row->sides, (int) $row->largest_side);
                GameTotals::add($maps[$row->map]['sum'], ['sizes' => [$band => [(int) $row->matches]]], 1);
            }
        }

        return array_map(fn (array $map) => ['recent' => $map['recent'], 'band' => self::leader(GameTotals::sizes($map['sum']))], $maps);
    }

    /**
     * The band of a match, by the formats the replay list filters on. A match
     * with one side is in none, but still counts against the others.
     */
    private static function band(int $sides, int $largest): string
    {
        return match (true) {
            $sides < 2 => 'one side',
            $largest === 1 => $sides === 2 ? '1v1' : 'ffa',
            $largest <= self::SMALL_TEAM_SEATS => 'small',
            default => 'large',
        };
    }

    /**
     * The team sizes on the map, and each game's factions on it. Factions are
     * kept apart by game, the one with the most replays first.
     *
     * @return array{0: list<array{size: string, replays: int}>, 1: list<array{game: string, from: int, rows: list<array<string, mixed>>, unknown: array{players: int, replays: int}}>}
     */
    private static function sidesAndFactions(Collection $shares): array
    {
        $all = [];
        $games = [];
        $each = [];
        foreach ($shares as $share) {
            $figures = json_decode((string) $share->figures, true) ?: [];
            GameTotals::add($all, $figures, 1);
            if (isset($figures['from']['factions'])) {
                $games[$share->game] ??= [];
                GameTotals::add($games[$share->game], $figures, 1);
                $each[$share->game][] = ['factions' => $figures['factions'] ?? []];
            }
        }
        // A start unit counts under the faction it starts (#867), read once for every game on the map.
        $known = RecordedFactions::of(array_map(strval(...), array_keys($games)));
        $named = [];
        foreach ($games as $game => &$sum) {
            $named[$game] = GameTotals::placeFactions($sum, $known, (string) $game, fn () => $each[$game]);
        }
        unset($sum);
        uksort($games, fn ($a, $b) => [$games[$b]['from']['factions'][0], (string) $a] <=> [$games[$a]['from']['factions'][0], (string) $b]);

        // What a replay recorded, for a faction the catalogue could not place.
        $recorded = fn (string $id) => str_starts_with($id, 'r:') ? substr($id, 2) : '';
        $keys = [];
        foreach ($games as $sum) {
            $keys = [...$keys, ...array_map(fn ($id) => $recorded((string) $id), array_keys($sum['factions'] ?? []))];
        }
        // A faction that is a unit name reads better by the name its game shows for it.
        $names = ReplayList::unitNames(array_map(fn ($game) => (object) ['game' => (string) $game], array_keys($games)), array_values(array_unique($keys)));

        $factions = [];
        foreach ($games as $game => $sum) {
            $factions[] = [
                'game' => (string) $game,
                'from' => $sum['from']['factions'][0],
                'rows' => GameTotals::factions($sum, fn (string $id) => $named[$game][$id] ?? $names[$game][$recorded($id)] ?? $recorded($id)),
                'unknown' => GameTotals::unknown($sum),
            ];
        }

        return [GameTotals::sizes($all), $factions];
    }

    /**
     * Every start the listed replays on this map recorded, which its start
     * areas are made from.
     *
     * @return list<array{game_id: string, x: float, z: float, won: ?bool}>
     */
    public static function starts(string $mapName): array
    {
        return self::startsIn(self::shares($mapName));
    }

    private static function shares(string $mapName): Collection
    {
        return DB::table('replay_map_share')->where('map', $mapName)->orderBy('game_id')->get(['game_id', 'duration', 'starts', 'game', 'figures']);
    }

    /** @return list<array{game_id: string, x: float, z: float, won: ?bool}> */
    private static function startsIn(Collection $shares): array
    {
        $starts = [];
        foreach ($shares as $share) {
            foreach (json_decode($share->starts, true) ?: [] as [$x, $z, $won]) {
                $starts[] = ['game_id' => (string) $share->game_id, 'x' => (float) $x, 'z' => (float) $z, 'won' => $won];
            }
        }

        return $starts;
    }

    /**
     * One layer's total for the picture route, with the ramp to draw it in, or
     * null when the map has none.
     *
     * @param  array<string, mixed>  $facts
     * @return array{heat: array<string, mixed>, ramp: list<string>}|null
     */
    public static function heat(string $mapName, array $facts, string $layer): ?array
    {
        $grid = self::grids($mapName, $facts)[$layer] ?? null;

        return $grid === null ? null : ['heat' => $grid['heat'], 'ramp' => ReplayPage::HEAT_LAYERS[$layer]['ramp']];
    }

    /** How a start area did, by {@see Figures::record}. @param array{taken: int, known: int, won: int} $area */
    public static function record(array $area): string
    {
        return Figures::record($area['won'], $area['known'], $area['taken'] - $area['known']);
    }

    /**
     * Whether the start areas table starts folded: when the replays that
     * recorded starts are fewer than its areas, so most areas were played less
     * than once on average and their records say little. @param array{areas_from: int, areas: list<array<string, mixed>>} $totals
     */
    public static function areasFolded(array $totals): bool
    {
        return $totals['areas_from'] < count($totals['areas']);
    }

    /** The replay count every start area shares, so it is said once, or null when they differ. @param list<array{replays: int}> $areas */
    public static function sharedAreaReplays(array $areas): ?int
    {
        $counts = array_unique(array_column($areas, 'replays'));

        return count($counts) === 1 ? (int) reset($counts) : null;
    }

    /**
     * The totals on the grid of the map's catalogued size, by layer, in the
     * card's order.
     *
     * @param  array<string, mixed>  $facts
     * @return array<string, array{replays: int, heat: array<string, mixed>}>
     */
    private static function grids(string $mapName, array $facts): array
    {
        $grid = OrderHeat::grid((int) $facts['width_elmos'], (int) $facts['height_elmos']);
        if ($grid === null) {
            return [];
        }
        $rows = DB::table('replay_map_total')->where('map', $mapName)
            ->where('world_width', $grid['world_width'])->where('world_height', $grid['world_height'])->get()->keyBy('layer');
        $out = [];
        foreach (self::LAYERS as $layer) {
            if (isset($rows[$layer])) {
                $out[$layer] = ['replays' => (int) $rows[$layer]->replays, 'heat' => $grid + ['cells' => json_decode($rows[$layer]->cells, true)]];
            }
        }

        return $out;
    }

    /**
     * What one listed replay adds. Damage is rounded to whole points, so that
     * subtracting a share leaves no fraction behind.
     *
     * @return array{starts: list<array{0: float, 1: float, 2: ?bool}>, layers: array<string, array{world_width: int, world_height: int, cells: list<array{0: int, 1: int}>}>, sides: ?int, largest_side: ?int, figures: array<string, array<int|string, list<int>>>}
     */
    private static function share(object $replay): array
    {
        $winners = json_decode((string) $replay->winners, true) ?: [];
        $starts = DB::table('replay_team')->where('game_id', $replay->game_id)->whereNotNull('start_x')->whereNotNull('start_z')->orderBy('team')->get()
            ->map(fn ($t) => [(float) $t->start_x, (float) $t->start_z, $winners === [] ? null : (bool) $t->won])->all();

        $facts = ReplayPage::facts($replay->game_id);
        $layers = [];
        foreach (self::LAYERS as $layer) {
            $heat = $layer === 'orders' ? json_decode((string) $replay->order_heat, true) : ReplayPage::analysisHeat($facts, $layer);
            $cells = [];
            foreach ($heat['cells'] ?? [] as [$cell, $amount]) {
                if ((int) round($amount) > 0) {
                    $cells[] = [$cell, (int) round($amount)];
                }
            }
            if ($cells !== []) {
                $layers[$layer] = ['world_width' => $heat['world_width'], 'world_height' => $heat['world_height'], 'cells' => $cells];
            }
        }

        $seats = GameTotals::seats($replay->game_id);
        $sides = GameTotals::sides($seats);

        return [
            'starts' => $starts, 'layers' => $layers,
            'sides' => $sides->isEmpty() ? null : $sides->count(), 'largest_side' => $sides->first(),
            'figures' => GameTotals::sideCounts($seats, $winners !== []),
        ];
    }

    /** Adds one share's grids to the changes to make, `$sign` 1 to add and -1 to take out. */
    private static function gather(array &$changes, string $map, array $layers, int $sign): void
    {
        foreach ($layers as $layer => $grid) {
            $key = implode("\0", [$map, $layer, $grid['world_width'], $grid['world_height']]);
            $changes[$key] ??= [
                'row' => ['map' => $map, 'layer' => $layer, 'world_width' => $grid['world_width'], 'world_height' => $grid['world_height']],
                'replays' => 0, 'cells' => [],
            ];
            $changes[$key]['replays'] += $sign;
            foreach ($grid['cells'] as [$cell, $amount]) {
                $changes[$key]['cells'][$cell] = ($changes[$key]['cells'][$cell] ?? 0) + $sign * $amount;
            }
        }
    }

    /** @param array{row: array<string, mixed>, replays: int, cells: array<int, int>} $change */
    private static function apply(array $change): void
    {
        $delta = array_filter($change['cells']);
        if ($change['replays'] === 0 && $delta === []) {
            return;
        }
        // An upsert takes the row's write lock whether or not it was there, which an ignored insert does not.
        DB::table('replay_map_total')->upsert([$change['row'] + ['replays' => 0, 'cells' => '[]']], array_keys($change['row']), ['map']);
        $query = DB::table('replay_map_total')->where($change['row']);
        $total = (clone $query)->lockForUpdate()->first();
        $replays = (int) $total->replays + $change['replays'];
        if ($replays <= 0) {
            $query->delete();

            return;
        }
        $cells = array_column(json_decode($total->cells, true), 1, 0);
        foreach ($delta as $cell => $amount) {
            $cells[$cell] = ($cells[$cell] ?? 0) + $amount;
        }
        $cells = array_filter($cells, fn ($amount) => $amount > 0);
        ksort($cells);
        $query->update(['replays' => $replays, 'cells' => json_encode(array_map(null, array_keys($cells), array_values($cells)))]);
    }
}
