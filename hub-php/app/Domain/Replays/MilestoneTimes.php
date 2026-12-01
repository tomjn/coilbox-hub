<?php

namespace App\Domain\Replays;

use App\Domain\Games\Factions;
use App\Domain\Games\Milestones;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * When each team in an analysed replay reached each milestone (#805). Each
 * team's first finish of each unit is kept in `replay_unit_first`, copied from
 * the `firsts` in its analysis facts. A milestone's time is the earliest of
 * its units, read through {@see Milestones::of} for the replay's game and
 * version, so an owner's change to the milestones shows at once.
 *
 * {@see refresh} is the only writer, and keeps the rows for listed replays
 * with a kept analysis only. Read times through {@see teams} for single
 * replays, {@see openers} for every first finish in one replay and
 * {@see page} for a map's page.
 */
final class MilestoneTimes
{
    /** The `Figures::stamp` kind, named by map. */
    public const KIND = 'mstimes';

    /** The query keys of the map page's narrowing form. */
    public const PARAMS = ['area' => 'ms_area', 'size' => 'ms_size', 'faction' => 'ms_faction'];

    /** The faction filter's value for teams with no known faction. */
    public const UNKNOWN = 'unknown';

    /**
     * Makes the rows hold what the replay's kept analysis says now. Safe to
     * call again. Call it wherever {@see MapTotals::refresh} is called.
     */
    public static function refresh(string $gameId): void
    {
        DB::transaction(function () use ($gameId) {
            $replay = DB::table('replay')->where('game_id', $gameId)->lockForUpdate()->first();
            $firsts = $replay !== null && $replay->state === 'listed' ? (ReplayPage::facts($gameId)['firsts'] ?? null) : null;
            $rows = [];
            foreach (is_array($firsts) ? $firsts : [] as $team) {
                foreach ($team['units'] as [$name, $seconds]) {
                    $rows[(int) $team['team']."\0".$name] = ['game_id' => $gameId, 'team' => (int) $team['team'], 'unit_name' => (string) $name, 'seconds' => (int) $seconds];
                }
            }
            $old = [];
            foreach (DB::table('replay_unit_first')->where('game_id', $gameId)->get() as $row) {
                $old[$row->team."\0".$row->unit_name] = ['game_id' => $gameId, 'team' => (int) $row->team, 'unit_name' => (string) $row->unit_name, 'seconds' => (int) $row->seconds];
            }
            ksort($rows);
            ksort($old);
            // Unchanged, so the figures' time stays as it was.
            if ($rows === $old) {
                return;
            }
            DB::table('replay_unit_first')->where('game_id', $gameId)->delete();
            foreach (array_chunk(array_values($rows), 500) as $chunk) {
                DB::table('replay_unit_first')->insert($chunk);
            }
            if ($replay?->map !== null) {
                Figures::stamp(self::KIND, (string) $replay->map);
            }
        });
    }

    /**
     * Each team's milestone times in these replays, for pages that show one
     * replay or one player. Every listed replay whose kept analysis facts
     * hold `firsts` is in it, even when that list is empty. A team that reached no milestone, and a
     * milestone a team never reached, are left out of `teams`.
     *
     * @param  list<string>  $gameIds
     * @return array<string, array{game: ?string, milestones: list<array{key: string, label: string, units: list<string>}>, teams: array<int, array<string, int>>}>
     */
    public static function teams(array $gameIds): array
    {
        if ($gameIds === []) {
            return [];
        }
        $replays = DB::table('replay as r')->join('replay_analysis as a', 'a.game_id', '=', 'r.game_id')
            ->whereIn('r.game_id', $gameIds)->where('r.state', 'listed')
            ->where('a.facts->v', AnalysisFacts::VERSION)->whereNotNull('a.facts->firsts')
            ->get(['r.game_id', 'r.game', 'r.game_version']);
        $out = [];
        $known = [];
        $names = [];
        foreach ($replays as $replay) {
            // Many replays share a release, and reading its milestones reads its whole catalogue.
            $milestones = $known[$replay->game."\0".$replay->game_version] ??= self::milestones($replay->game, $replay->game_version);
            foreach ($milestones as $milestone) {
                $names += array_flip($milestone['units']);
            }
            $out[$replay->game_id] = ['game' => $replay->game, 'milestones' => $milestones, 'teams' => []];
        }
        if ($names === []) {
            return $out;
        }

        $firsts = [];
        // Only the units some milestone needs, not every unit each team finished.
        foreach (array_chunk(array_map('strval', array_keys($names)), 500) as $chunk) {
            foreach (DB::table('replay_unit_first')->whereIn('game_id', array_map('strval', array_keys($out)))->whereIn('unit_name', $chunk)->get() as $row) {
                $firsts[$row->game_id][(int) $row->team][$row->unit_name] = (int) $row->seconds;
            }
        }
        foreach ($firsts as $gameId => $teams) {
            foreach ($teams as $team => $units) {
                $out[$gameId]['teams'][$team] = self::reached($out[$gameId]['milestones'], $units);
            }
        }

        return $out;
    }

    /**
     * Each team's first finish of every unit in one replay, earliest first,
     * with the labels of the milestones that finish reached (#804). Of two
     * units that reach a milestone in the same second, one is marked. Null
     * when {@see teams} has no times for the replay.
     *
     * @return array<int, list<array{unit: string, seconds: int, milestones: list<string>}>>|null
     */
    public static function openers(string $gameId): ?array
    {
        $timed = self::teams([$gameId])[$gameId] ?? null;
        if ($timed === null) {
            return null;
        }
        $rows = DB::table('replay_unit_first')->where('game_id', $gameId)->get()
            ->sort(fn ($a, $b) => [(int) $a->team, (int) $a->seconds, $a->unit_name] <=> [(int) $b->team, (int) $b->seconds, $b->unit_name]);
        $out = [];
        $marked = [];
        foreach ($rows as $row) {
            [$team, $unit, $seconds] = [(int) $row->team, (string) $row->unit_name, (int) $row->seconds];
            $reached = [];
            foreach ($timed['milestones'] as $milestone) {
                $key = $milestone['key'];
                if (! isset($marked[$team][$key]) && ($timed['teams'][$team][$key] ?? null) === $seconds && in_array($unit, $milestone['units'], true)) {
                    $marked[$team][$key] = true;
                    $reached[] = $milestone['label'];
                }
            }
            $out[$team][] = ['unit' => $unit, 'seconds' => $seconds, 'milestones' => $reached];
        }

        return $out;
    }

    /**
     * The map page's milestone figures, narrowed by `$filters` (keys of
     * {@see PARAMS}). Teams of human players only. A time counts only the
     * teams that reached the milestone, and `built` says how many of the
     * teams that could have did. Null when no listed replay is on the map.
     *
     * @param  array<string, mixed>  $facts  the map catalogue's facts
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>|null
     */
    public static function page(string $mapName, array $facts, array $filters): ?array
    {
        try {
            $ids = DB::table('replay_map_share')->where('map', $mapName)->orderBy('game_id')->pluck('game_id')->all();
        } catch (QueryException) {
            return null;
        }
        if ($ids === []) {
            return null;
        }

        $areaOf = self::areas($mapName, $facts);
        $replays = DB::table('replay')->whereIn('game_id', $ids)->get(['game_id', 'game', 'game_version'])->keyBy('game_id');
        $sizes = [];
        // The team size the map's team sizes table counts the replay under.
        foreach (DB::table('replay_map_share')->whereIn('game_id', $ids)->get(['game_id', 'figures']) as $share) {
            $size = array_key_first(json_decode((string) $share->figures, true)['sizes'] ?? []);
            if ($size !== null) {
                $sizes[$share->game_id] = (string) $size;
            }
        }
        $seats = DB::table('replay_player')->whereIn('game_id', $ids)->where('kind', 'player')->whereNotNull('team')
            ->orderBy('game_id')->orderBy('number')->get(['game_id', 'team', 'faction']);
        $factions = [];
        foreach ($seats as $seat) {
            $faction = $seat->faction !== null && ! Factions::isRandomFaction(['key' => $seat->faction, 'name' => $seat->faction]) ? (string) $seat->faction : null;
            $key = $seat->game_id.'|'.$seat->team;
            if (! array_key_exists($key, $factions) || $factions[$key] === null) {
                $factions[$key] = $faction;
            }
        }

        $teams = [];
        foreach (DB::table('replay_team')->whereIn('game_id', $ids)->orderBy('game_id')->orderBy('team')->get(['game_id', 'team', 'start_x', 'start_z']) as $row) {
            $key = $row->game_id.'|'.$row->team;
            if (! array_key_exists($key, $factions)) {
                continue;
            }
            $teams[] = [
                'game_id' => (string) $row->game_id, 'team' => (int) $row->team,
                'area' => $row->start_x === null || $row->start_z === null ? null : ($areaOf[self::startKey($row->game_id, (float) $row->start_x, (float) $row->start_z)] ?? null),
                'size' => $sizes[$row->game_id] ?? null,
                'faction' => $factions[$key],
            ];
        }

        $options = self::options($teams, $areaOf, $replays->all());
        $chosen = self::chosen($filters, $options);
        $picked = array_values(array_filter($teams, fn ($t) => ($chosen['area'] === null || $t['area'] === $chosen['area'])
            && ($chosen['size'] === null || $t['size'] === $chosen['size'])
            && ($chosen['faction'] === null || ($t['faction'] ?? self::UNKNOWN) === $chosen['faction'])));

        $timed = self::teams(array_values(array_unique(array_column($picked, 'game_id'))));

        return [
            'listed' => count(array_unique(array_column($picked, 'game_id'))),
            'analysed' => count($timed),
            'milestones' => array_map(fn (array $row) => self::figures($row), self::ordered(self::tallied($picked, $timed))),
            'options' => $options,
            'chosen' => $chosen,
            'worked_out_at' => Figures::workedOut(self::KIND, $mapName),
        ];
    }

    /**
     * Everyone's figures on a map, as the map page shows them with nothing
     * narrowed and in its order, by {@see rowKey}. A player's page sets its own
     * times beside them.
     *
     * @return array<string, array{key: string, label: string, teams: int, built: int, spread: ?array{middle: int, low: int, high: int}}>
     */
    public static function everyone(string $mapName): array
    {
        $ids = DB::table('replay_map_share')->where('map', $mapName)->pluck('game_id')->map(strval(...))->all();
        $picked = DB::table('replay_player')->whereIn('game_id', $ids)->where('kind', 'player')->whereNotNull('team')
            ->distinct()->orderBy('game_id')->orderBy('team')->get(['game_id', 'team'])
            ->map(fn ($row) => ['game_id' => (string) $row->game_id, 'team' => (int) $row->team])->all();
        $rows = [];
        foreach (self::tallied($picked, self::teams($ids)) as $key => $row) {
            $rows[$key] = $row + ['row' => $key];
        }
        $out = [];
        foreach (self::ordered($rows) as $row) {
            $out[$row['row']] = self::figures($row);
        }

        return $out;
    }

    /**
     * The row a milestone is counted in. An owner's milestone belongs to one
     * game, so two games picking one unit name stay apart.
     *
     * @param  array{key: string, label: string, units: list<string>}  $milestone
     */
    public static function rowKey(array $milestone, ?string $game): string
    {
        return str_starts_with($milestone['key'], Milestones::UNIT_KEY) ? $milestone['key']."\0".$game : $milestone['key'];
    }

    /**
     * Each milestone with how many of these teams could reach it and the
     * times of those that did.
     *
     * @param  list<array{game_id: string, team: int}>  $picked
     * @param  array<string, array{game: ?string, milestones: list<array{key: string, label: string, units: list<string>}>, teams: array<int, array<string, int>>}>  $timed
     * @return array<string, array{key: string, label: string, teams: int, times: list<int>}>
     */
    public static function tallied(array $picked, array $timed): array
    {
        $rows = [];
        foreach ($picked as $team) {
            $replay = $timed[$team['game_id']] ?? null;
            if ($replay === null) {
                continue;
            }
            foreach ($replay['milestones'] as $milestone) {
                $row = self::rowKey($milestone, $replay['game']);
                $rows[$row] ??= ['key' => $milestone['key'], 'label' => $milestone['label'], 'teams' => 0, 'times' => []];
                $rows[$row]['teams']++;
                $time = $replay['teams'][$team['team']][$milestone['key']] ?? null;
                if ($time !== null) {
                    $rows[$row]['times'][] = $time;
                }
            }
        }

        return $rows;
    }

    /**
     * The middle time and the middle half of these times, by linear
     * interpolation between the nearest ranks, in whole seconds.
     *
     * @param  list<int>  $times
     * @return array{middle: int, low: int, high: int}|null
     */
    public static function spread(array $times): ?array
    {
        if ($times === []) {
            return null;
        }
        sort($times);
        $at = function (float $p) use ($times): int {
            $h = (count($times) - 1) * $p;
            $lo = (int) floor($h);
            $hi = min($lo + 1, count($times) - 1);

            return (int) round($times[$lo] + ($h - $lo) * ($times[$hi] - $times[$lo]));
        };

        return ['middle' => $at(0.5), 'low' => $at(0.25), 'high' => $at(0.75)];
    }

    /**
     * The milestones of a replay's game at its version, or none when the
     * catalogue does not have the game.
     *
     * @return list<array{key: string, label: string, units: list<string>}>
     */
    private static function milestones(?string $game, ?string $version): array
    {
        if ($game === null) {
            return [];
        }
        $id = DB::table('game')->where('display_name', $game)->whereNull('hidden_at')->value('id');

        return $id === null ? [] : Milestones::of((string) $id, $version);
    }

    /**
     * The earliest time each milestone's units were first finished.
     *
     * @param  list<array{key: string, label: string, units: list<string>}>  $milestones
     * @param  array<string, int>  $units
     * @return array<string, int>
     */
    private static function reached(array $milestones, array $units): array
    {
        $out = [];
        foreach ($milestones as $milestone) {
            $times = array_values(array_intersect_key($units, array_flip($milestone['units'])));
            if ($times !== []) {
                $out[$milestone['key']] = min($times);
            }
        }

        return $out;
    }

    /**
     * The start area of each start on the map, numbered as the map page's
     * start areas table numbers them, by {@see startKey}.
     *
     * @param  array<string, mixed>  $facts
     * @return array<string, int>
     */
    private static function areas(string $mapName, array $facts): array
    {
        $starts = [];
        foreach (MapTotals::starts($mapName) as $start) {
            $starts[self::startKey($start['game_id'], $start['x'], $start['z'])] = $start;
        }

        return StartAreas::numbers($starts, $facts['points']['start'] ?? [], $facts['width_elmos'], $facts['height_elmos']);
    }

    private static function startKey(string $gameId, float $x, float $z): string
    {
        return $gameId.'|'.$x.'|'.$z;
    }

    /**
     * What the narrowing form offers: every start area of the map page, the
     * team sizes most played first, and the factions by name with unknown
     * last.
     *
     * @param  list<array{game_id: string, area: ?int, size: ?string, faction: ?string}>  $teams
     * @param  array<string, int>  $areaOf
     * @param  array<string, object>  $replays
     * @return array{area: list<int>, size: list<string>, faction: array<string, string>}
     */
    private static function options(array $teams, array $areaOf, array $replays): array
    {
        $areas = array_values(array_unique($areaOf));
        sort($areas);

        $sizes = [];
        foreach ($teams as $team) {
            if ($team['size'] !== null) {
                $sizes[$team['size']][$team['game_id']] = true;
            }
        }
        $sizes = array_map('count', $sizes);
        uksort($sizes, fn ($a, $b) => [$sizes[$b], (string) $a] <=> [$sizes[$a], (string) $b]);

        $known = array_values(array_unique(array_filter(array_column($teams, 'faction'), fn ($f) => $f !== null)));
        $games = array_map(fn ($r) => ['game' => $r->game], array_values($replays));
        $names = [];
        foreach (ReplayList::unitNames($games, $known) as $byGame) {
            $names += $byGame;
        }
        $factions = [];
        foreach ($known as $faction) {
            $factions[$faction] = $names[$faction] ?? $faction;
        }
        uasort($factions, fn ($a, $b) => strcasecmp($a, $b));
        if (in_array(null, array_column($teams, 'faction'), true)) {
            $factions[self::UNKNOWN] = 'Unknown faction';
        }

        return ['area' => $areas, 'size' => array_map('strval', array_keys($sizes)), 'faction' => $factions];
    }

    /**
     * The filters the form offers that the address chose. Any other value is
     * not applied, so a shared link never breaks.
     *
     * @param  array<string, mixed>  $filters
     * @param  array{area: list<int>, size: list<string>, faction: array<string, string>}  $options
     * @return array{area: ?int, size: ?string, faction: ?string}
     */
    private static function chosen(array $filters, array $options): array
    {
        $area = $filters['area'] ?? null;
        $area = is_string($area) && ctype_digit($area) && in_array((int) $area, $options['area'], true) ? (int) $area : null;
        $size = $filters['size'] ?? null;
        $faction = $filters['faction'] ?? null;

        return [
            'area' => $area,
            'size' => is_string($size) && in_array($size, $options['size'], true) ? $size : null,
            'faction' => is_string($faction) && isset($options['faction'][$faction]) ? $faction : null,
        ];
    }

    /**
     * The rows in milestone order: the general ones as `Milestones::GENERAL`
     * lists them, then the owners' by label.
     *
     * @param  array<string, array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    public static function ordered(array $rows): array
    {
        $rank = array_flip(array_keys(Milestones::GENERAL));
        uasort($rows, fn ($a, $b) => [$rank[$a['key']] ?? count($rank), $a['label'], $a['key']] <=> [$rank[$b['key']] ?? count($rank), $b['label'], $b['key']]);

        return array_values($rows);
    }

    /**
     * @param  array{key: string, label: string, teams: int, times: list<int>}  $row
     * @return array{key: string, label: string, teams: int, built: int, spread: ?array{middle: int, low: int, high: int}}
     */
    private static function figures(array $row): array
    {
        return ['key' => $row['key'], 'label' => $row['label'], 'teams' => $row['teams'], 'built' => count($row['times']), 'spread' => self::spread($row['times'])];
    }
}
