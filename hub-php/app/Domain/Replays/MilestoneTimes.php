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

    /** The query keys of the map page's narrowing form, then of its records. */
    public const PARAMS = ['area' => 'ms_area', 'size' => 'ms_size', 'faction' => 'ms_faction', 'milestone' => 'ms_for', 'alone' => 'ms_alone'];

    /** How many players a milestone's records list. */
    public const RECORDS = 10;

    /** `GAME_SPEED` in the engine. */
    private const FRAMES_PER_SECOND = 30;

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
            $facts = $replay !== null && $replay->state === 'listed' ? ReplayPage::facts($gameId) : [];
            $firsts = $facts['firsts'] ?? null;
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
            $help = is_array($firsts) ? self::help($gameId, $facts, (int) DB::table('replay_analysis')->where('game_id', $gameId)->value('logger_version')) : [];
            $oldHelp = DB::table('replay_team_help')->where('game_id', $gameId)->orderBy('team')->pluck('seconds', 'team')
                ->map(fn ($s) => (int) $s)->all();
            // Unchanged, so the figures' time stays as it was.
            if ($rows === $old && $help === $oldHelp) {
                return;
            }
            DB::table('replay_unit_first')->where('game_id', $gameId)->delete();
            foreach (array_chunk(array_values($rows), 500) as $chunk) {
                DB::table('replay_unit_first')->insert($chunk);
            }
            DB::table('replay_team_help')->where('game_id', $gameId)->delete();
            DB::table('replay_team_help')->insert(array_map(fn ($team, $seconds) => ['game_id' => $gameId, 'team' => $team, 'seconds' => $seconds], array_keys($help), array_values($help)));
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
        $replays = DB::table('replay')->whereIn('game_id', $ids)->get(['game_id', 'game', 'game_version', 'started_at', 'created_at'])->keyBy('game_id');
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
        $recorded = [];
        foreach ($seats as $seat) {
            $faction = $seat->faction !== null && ! Factions::isRandomFaction(['key' => $seat->faction, 'name' => $seat->faction]) ? (string) $seat->faction : null;
            $key = $seat->game_id.'|'.$seat->team;
            $recorded[$key] ??= ['game' => (string) $replays[$seat->game_id]?->game, 'faction' => $faction];
            $recorded[$key]['faction'] ??= $faction;
        }
        $known = RecordedFactions::of(array_column($recorded, 'game'));
        $factions = self::factions($recorded, $known);

        $teams = [];
        foreach (DB::table('replay_team')->whereIn('game_id', $ids)->orderBy('game_id')->orderBy('team')->get(['game_id', 'team', 'start_x', 'start_z']) as $row) {
            $key = $row->game_id.'|'.$row->team;
            if (! array_key_exists($key, $recorded)) {
                continue;
            }
            $teams[] = [
                'game_id' => (string) $row->game_id, 'team' => (int) $row->team,
                'area' => $row->start_x === null || $row->start_z === null ? null : ($areaOf[self::startKey($row->game_id, (float) $row->start_x, (float) $row->start_z)] ?? null),
                'size' => $sizes[$row->game_id] ?? null,
                'faction' => $factions['seats'][$key],
            ];
        }

        $options = self::options($teams, $areaOf, $factions['names']);
        $chosen = self::chosen(['faction' => self::offered($filters['faction'] ?? null, $options['faction'], $factions['placed'], $known)] + $filters, $options);
        $picked = array_values(array_filter($teams, fn ($t) => ($chosen['area'] === null || $t['area'] === $chosen['area'])
            && ($chosen['size'] === null || $t['size'] === $chosen['size'])
            && ($chosen['faction'] === null || ($t['faction'] ?? self::UNKNOWN) === $chosen['faction'])));

        $timed = self::teams(array_values(array_unique(array_column($picked, 'game_id'))));
        $ordered = self::ordered(self::tallied($picked, $timed));

        return [
            'listed' => count(array_unique(array_column($picked, 'game_id'))),
            'analysed' => count($timed),
            'milestones' => array_map(fn (array $row) => self::figures($row), $ordered),
            'records' => self::records($picked, $timed, $ordered, $replays->all(), $filters),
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
        $out = [];
        foreach (self::ordered(self::tallied($picked, self::teams($ids))) as $row) {
            $out[$row['id']] = self::figures($row);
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
        return str_starts_with($milestone['key'], Milestones::UNIT_KEY) ? $milestone['key'].'@'.$game : $milestone['key'];
    }

    /**
     * Each milestone with how many of these teams could reach it and the
     * times of those that did.
     *
     * @param  list<array{game_id: string, team: int}>  $picked
     * @param  array<string, array{game: ?string, milestones: list<array{key: string, label: string, units: list<string>}>, teams: array<int, array<string, int>>}>  $timed
     * @return array<string, array{id: string, game: ?string, key: string, label: string, teams: int, times: list<int>}>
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
                $own = str_starts_with($milestone['key'], Milestones::UNIT_KEY);
                $row = self::rowKey($milestone, $replay['game']);
                $rows[$row] ??= ['id' => $row, 'game' => $own ? $replay['game'] : null, 'key' => $milestone['key'], 'label' => $milestone['label'], 'teams' => 0, 'times' => []];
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
     * The fastest time each player in these teams reached one milestone
     * (#807), fastest first, {@see RECORDS} at most. Every player on a team
     * shares its time. A player is their account, so they are listed once
     * with their fastest replay. A seat with no known account is told apart
     * only within its own replay. `helped` says another team gave the team
     * units or resources by then, and `alone` leaves those times out, so a
     * player's fastest time without help shows instead.
     *
     * @param  list<array{game_id: string, team: int, area: ?int, size: ?string, faction: ?string}>  $picked
     * @param  array<string, array<string, mixed>>  $timed  {@see teams} for them
     * @param  list<array{id: string, game: ?string, key: string, label: string, times: list<int>}>  $milestones  an owner's milestone's `id` names its game too
     * @param  array<string, object>  $replays
     * @param  array<string, mixed>  $filters
     * @return array{options: array<string, string>, milestone: ?string, alone: bool, rows: list<array{seconds: int, name: string, href: ?string, game_id: string, played_at: string, area: ?int, size: ?string, helped: bool}>}
     */
    private static function records(array $picked, array $timed, array $milestones, array $replays, array $filters): array
    {
        $byId = array_column($milestones, null, 'id');
        $labels = array_count_values(array_column($milestones, 'label'));
        $options = [];
        foreach ($milestones as $milestone) {
            // Two games' owners can pick one label, so the game tells them apart.
            $options[$milestone['id']] = $milestone['label'].($labels[$milestone['label']] > 1 && $milestone['game'] !== null ? ' ('.$milestone['game'].')' : '');
        }
        $id = is_string($filters['milestone'] ?? null) && isset($options[$filters['milestone']]) ? $filters['milestone'] : null;
        // The first milestone anyone reached, so the list is not empty when it need not be.
        foreach ($id === null ? $milestones : [] as $milestone) {
            if ($milestone['times'] !== []) {
                $id = $milestone['id'];
                break;
            }
        }
        $id ??= array_key_first($options);
        $alone = ($filters['alone'] ?? null) === '1';
        $out = ['options' => $options, 'milestone' => $id, 'alone' => $alone, 'rows' => []];
        $chosen = $id === null ? null : $byId[$id];

        $teams = [];
        foreach ($chosen === null ? [] : $picked as $team) {
            $replay = $timed[$team['game_id']] ?? null;
            $seconds = $replay !== null && ($chosen['game'] === null || $replay['game'] === $chosen['game']) ? ($replay['teams'][$team['team']][$chosen['key']] ?? null) : null;
            if ($seconds !== null) {
                $teams[$team['game_id'].'|'.$team['team']] = $team + ['seconds' => (int) $seconds];
            }
        }
        if ($teams === []) {
            return $out;
        }
        $ids = array_values(array_unique(array_column($teams, 'game_id')));
        $help = [];
        foreach (DB::table('replay_team_help')->whereIn('game_id', $ids)->get() as $row) {
            $help[$row->game_id.'|'.$row->team] = (int) $row->seconds;
        }
        $accounts = [];
        foreach (DB::table('player_replay')->whereIn('game_id', $ids)->get(['game_id', 'number', 'player_id']) as $row) {
            $accounts[$row->game_id.'|'.$row->number] = (int) $row->player_id;
        }
        $links = Players::links($ids);
        $order = fn (array $r) => [$r['seconds'], $r['played_at'], $r['game_id'], $r['name']];

        $best = [];
        $seats = DB::table('replay_player')->whereIn('game_id', $ids)->where('kind', 'player')->whereNotNull('team')
            ->orderBy('game_id')->orderBy('number')->get(['game_id', 'number', 'name', 'team']);
        foreach ($seats as $seat) {
            $team = $teams[$seat->game_id.'|'.$seat->team] ?? null;
            if ($team === null) {
                continue;
            }
            $helped = ($help[$seat->game_id.'|'.$seat->team] ?? PHP_INT_MAX) <= $team['seconds'];
            if ($alone && $helped) {
                continue;
            }
            $replay = $replays[$seat->game_id] ?? null;
            $row = [
                'seconds' => $team['seconds'], 'name' => (string) $seat->name, 'href' => $links[$seat->game_id][(int) $seat->number] ?? null,
                'game_id' => (string) $seat->game_id, 'played_at' => substr((string) ($replay?->started_at ?? $replay?->created_at), 0, 19),
                'area' => $team['area'], 'size' => $team['size'], 'helped' => $helped,
            ];
            $who = isset($accounts[$seat->game_id.'|'.$seat->number]) ? 'p'.$accounts[$seat->game_id.'|'.$seat->number] : 's'.$seat->game_id.'|'.$seat->number;
            if (! isset($best[$who]) || $order($row) < $order($best[$who])) {
                $best[$who] = $row;
            }
        }
        usort($best, fn ($a, $b) => $order($a) <=> $order($b));
        $out['rows'] = array_slice($best, 0, self::RECORDS);

        return $out;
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
     * The earliest time each team may have been given units or resources by
     * another team, by team. Units come from the analysis, exactly. Resources
     * come from its `resource_transfer` lines when the logger wrote them
     * (logger version 9), which give the frame of each share. A log from an
     * older logger has none, so resources come from the replay's statistics.
     * Those hold only running totals at each sample, so a gift counts from the
     * sample before the first total above nothing, which can be early.
     *
     * @param  array<string, mixed>  $facts  the analysis facts
     * @return array<int, int>
     */
    private static function help(string $gameId, array $facts, int $loggerVersion): array
    {
        $out = [];
        $units = is_array($facts['given'] ?? null) ? $facts['given'] : [];
        // Facts kept before the line was read have no `transfers`, so they keep the fallback.
        $exact = $loggerVersion >= AnalysisLog::TRANSFER_LOGGER_VERSION && is_array($facts['transfers'] ?? null);
        foreach (array_merge($units, $exact ? $facts['transfers'] : []) as $row) {
            $out[(int) $row['team']] = min($out[(int) $row['team']] ?? PHP_INT_MAX, (int) $row['seconds']);
        }
        foreach ($exact ? [] : DB::table('replay_team')->where('game_id', $gameId)->whereNotNull('history')->get(['team', 'history']) as $team) {
            $history = json_decode((string) $team->history, true);
            $frames = $history['frame'] ?? [];
            foreach ($frames as $i => $frame) {
                if (($history['metal_received'][$i] ?? 0) > 0 || ($history['energy_received'][$i] ?? 0) > 0) {
                    $seconds = intdiv((int) ($i === 0 ? 0 : $frames[$i - 1]), self::FRAMES_PER_SECOND);
                    $out[(int) $team->team] = min($out[(int) $team->team] ?? PHP_INT_MAX, $seconds);
                    break;
                }
            }
        }
        ksort($out);

        return $out;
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
     * Each team's faction as the filter knows it, by the catalogue faction its
     * recorded value stands for (#786), so Legion and `legcom` are one. A value
     * the hub cannot place stays as recorded. A faction's choice is its key,
     * with its game after it where two games on the map share the key.
     *
     * @param  array<string, array{game: string, faction: ?string}>  $recorded  by team
     * @param  array<string, array<string, array{key: string, name: string, game: string}>>  $known  from {@see RecordedFactions::of()}
     * @return array{seats: array<string, ?string>, names: array<string, string>, placed: array<string, array{game: string, key: string}>}
     */
    private static function factions(array $recorded, array $known): array
    {
        $found = [];
        $teams = [];
        foreach ($recorded as $team => ['game' => $game, 'faction' => $faction]) {
            if ($faction === null) {
                continue;
            }
            $placed = RecordedFactions::place($known, $game, $faction);
            $identity = $placed === null ? "\0".$faction : $game."\0".$placed['key'];
            $found[$identity] ??= ['game' => $placed === null ? null : $game, 'value' => $placed['key'] ?? $faction, 'name' => $placed['name'] ?? null];
            $teams[$team] = $identity;
        }

        $unplaced = array_column(array_filter($found, fn ($f) => $f['game'] === null), 'value');
        $units = [];
        foreach (ReplayList::unitNames(array_map(fn ($game) => (object) ['game' => $game], array_values(array_unique(array_column($recorded, 'game')))), $unplaced) as $byGame) {
            $units += $byGame;
        }
        $found = array_map(fn ($f) => ['name' => $f['name'] ?? $units[$f['value']] ?? $f['value']] + $f, $found);

        $values = array_count_values(array_column($found, 'value'));
        $labels = array_count_values(array_column($found, 'name'));
        $ids = [];
        $names = [];
        $placed = [];
        foreach ($found as $identity => ['game' => $game, 'value' => $value, 'name' => $name]) {
            $id = $game !== null && $values[$value] > 1 ? $value.'@'.$game : $value;
            $ids[$identity] = $id;
            $names[$id] = $game !== null && $labels[$name] > 1 ? $name.' ('.$game.')' : $name;
            if ($game !== null) {
                $placed[$id] = ['game' => $game, 'key' => $value];
            }
        }

        $seats = array_fill_keys(array_keys($recorded), null);
        foreach ($teams as $team => $identity) {
            $seats[$team] = $ids[$identity];
        }

        return [
            'seats' => $seats,
            'names' => $names,
            'placed' => $placed,
        ];
    }

    /**
     * The faction choice the address means. A link made before factions were
     * merged carries a recorded spelling such as `legcom`, which chooses its
     * faction unless more than one game on the map could mean it.
     *
     * @param  array<string, string>  $offered
     * @param  array<string, array{game: string, key: string}>  $placed
     * @param  array<string, array<string, array{key: string, name: string, game: string}>>  $known
     */
    private static function offered(mixed $value, array $offered, array $placed, array $known): mixed
    {
        if (! is_string($value) || isset($offered[$value])) {
            return $value;
        }
        $meant = array_keys(array_filter($placed, fn (array $f) => (RecordedFactions::place($known, $f['game'], $value)['key'] ?? null) === $f['key']));

        return count($meant) === 1 ? (string) $meant[0] : $value;
    }

    /**
     * What the narrowing form offers: every start area of the map page, the
     * team sizes most played first, and the factions by name with unknown
     * last.
     *
     * @param  list<array{game_id: string, area: ?int, size: ?string, faction: ?string}>  $teams
     * @param  array<string, int>  $areaOf
     * @param  array<string, string>  $factions  choice => name
     * @return array{area: list<int>, size: list<string>, faction: array<string, string>}
     */
    private static function options(array $teams, array $areaOf, array $factions): array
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
