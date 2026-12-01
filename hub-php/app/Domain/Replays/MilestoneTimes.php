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
 * replays and {@see page} for a map's page.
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
            $had = DB::table('replay_unit_first')->where('game_id', $gameId)->delete();
            $firsts = $replay !== null && $replay->state === 'listed' ? (ReplayPage::facts($gameId)['firsts'] ?? null) : null;
            $rows = [];
            foreach (is_array($firsts) ? $firsts : [] as $team) {
                foreach ($team['units'] as [$name, $seconds]) {
                    $rows[] = ['game_id' => $gameId, 'team' => (int) $team['team'], 'unit_name' => (string) $name, 'seconds' => (int) $seconds];
                }
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('replay_unit_first')->insert($chunk);
            }
            if (($had > 0 || $rows !== []) && $replay?->map !== null) {
                Figures::stamp(self::KIND, (string) $replay->map);
            }
        });
    }

    /**
     * Each team's milestone times in these replays, for pages that show one
     * replay or one player. A replay is left out when it has no times kept. A
     * milestone the team never reached is left out of its times.
     *
     * @param  list<string>  $gameIds
     * @return array<string, array{milestones: list<array{key: string, label: string, units: list<string>}>, teams: array<int, array<string, int>>}>
     */
    public static function teams(array $gameIds): array
    {
        if ($gameIds === []) {
            return [];
        }
        $firsts = [];
        foreach (DB::table('replay_unit_first')->whereIn('game_id', $gameIds)->get() as $row) {
            $firsts[$row->game_id][(int) $row->team][$row->unit_name] = (int) $row->seconds;
        }
        $replays = DB::table('replay')->whereIn('game_id', array_keys($firsts))->get(['game_id', 'game', 'game_version']);
        $out = [];
        $known = [];
        foreach ($replays as $replay) {
            // Many replays share a release, and reading its milestones reads its whole catalogue.
            $milestones = $known[$replay->game."\0".$replay->game_version] ??= self::milestones($replay->game, $replay->game_version);
            $teams = [];
            foreach ($firsts[$replay->game_id] as $team => $units) {
                $teams[$team] = self::reached($milestones, $units);
            }
            $out[$replay->game_id] = ['milestones' => $milestones, 'teams' => $teams];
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
        $seats = DB::table('replay_player')->whereIn('game_id', $ids)->whereIn('kind', ['player', 'ai'])
            ->orderBy('game_id')->orderByDesc('kind')->orderBy('number')->get(['game_id', 'kind', 'team', 'ally_team', 'faction']);
        $sizes = [];
        foreach ($seats->whereNotNull('ally_team')->groupBy('game_id') as $gameId => $rows) {
            // As the game page names team sizes.
            $sizes[$gameId] = $rows->countBy('ally_team')->sortDesc()->values()->implode(' v ');
        }
        $factions = [];
        foreach ($seats->where('kind', 'player')->whereNotNull('team') as $seat) {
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
        $rows = [];
        foreach ($picked as $team) {
            $replay = $timed[$team['game_id']] ?? null;
            if ($replay === null) {
                continue;
            }
            foreach ($replay['milestones'] as $milestone) {
                $rows[$milestone['key']] ??= ['key' => $milestone['key'], 'label' => $milestone['label'], 'teams' => 0, 'times' => []];
                $rows[$milestone['key']]['teams']++;
                $time = $replay['teams'][$team['team']][$milestone['key']] ?? null;
                if ($time !== null) {
                    $rows[$milestone['key']]['times'][] = $time;
                }
            }
        }

        return [
            'listed' => count(array_unique(array_column($picked, 'game_id'))),
            'analysed' => count($timed),
            'milestones' => array_map(fn (array $row) => self::figures($row), self::ordered($rows)),
            'options' => $options,
            'chosen' => $chosen,
            'worked_out_at' => Figures::workedOut(self::KIND, $mapName),
        ];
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
    private static function ordered(array $rows): array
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
