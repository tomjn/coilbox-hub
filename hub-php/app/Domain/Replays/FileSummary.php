<?php

namespace App\Domain\Replays;

use App\Domain\Replays\Lua\FactionPick;
use Illuminate\Support\Facades\DB;

/**
 * The summary of a replay an autohost sent without one (#751), worked out
 * from the file in the shape `docs/replay-uploads.md` gives for Coilbox's.
 *
 * Unit names come from the replay's unit list, which only Beyond All
 * Reason's carry. Otherwise they come from the catalogue when it has the
 * exact release in full: the engine numbers units from 1 in sorted order of
 * their names (`UnitDefHandler.cpp` in the Recoil engine). With neither, the
 * summary has no units and the page shows unit numbers.
 */
final class FileSummary
{
    /** @return array<string, mixed> */
    public static function of(Replay $replay): array
    {
        $h = $replay->header;
        $s = $replay->script;
        $orders = BuildOrders::of($replay);
        $units = self::units($replay, $orders);

        $players = $spectators = [];
        $played = PlayedFactions::of($replay, $units);
        foreach ($s->players as $id => $p) {
            if ($p->spectator) {
                $spectators[] = $p->name;

                continue;
            }
            $players[] = ['name' => $p->name, 'team' => $p->team, 'ally_team' => $p->allyTeam, 'faction' => $played[$id]['faction'] ?? null];
        }

        $totals = [];
        foreach ($replay->endOfGame?->teams ?? [] as $team => $samples) {
            if ($samples === []) {
                continue;
            }
            $sample = $samples[array_key_last($samples)];
            $entry = ['team' => $team];
            foreach (ReplaySummary::TOTALS as $key) {
                $entry[$key] = $sample->{lcfirst(str_replace('_', '', ucwords($key, '_')))};
            }
            $totals[] = $entry;
        }

        $starts = [];
        foreach ($replay->stream->startPositions() as $team => $p) {
            if (isset($s->teams[$team])) {
                $starts[] = ['team' => $team, 'x' => $p->x, 'z' => $p->z];
            }
        }

        $builds = [];
        foreach ($orders as $team => $list) {
            $builds[] = ['team' => $team, 'orders' => $list];
        }

        return [
            'v' => 1, 'engine' => $h->engineVersion, 'game' => $s->gameType, 'map' => $s->map,
            'started_at' => $h->startTime, 'duration' => $h->gameTime,
            'players' => $players, 'spectators' => $spectators,
            'winners' => $replay->endOfGame?->winningAllyTeams ?? [],
            'totals' => $totals, 'start_positions' => $starts, 'build_orders' => $builds, 'units' => $units,
        ];
    }

    /**
     * The units the build orders and faction picks name, when the hub can
     * name them.
     *
     * @param  array<int, list<array{frame: int, unit_def_id: int}>>  $orders
     * @return list<array{unit_def_id: int, name: string, display_name: ?string, metal: int|float, energy: int|float, build_time: int|float|null, category: null}>
     */
    private static function units(Replay $replay, array $orders): array
    {
        $ids = $picked = [];
        foreach ($orders as $list) {
            foreach ($list as $order) {
                $ids[$order['unit_def_id']] = true;
            }
        }
        foreach ($replay->stream->luaMessagesOf('faction_pick') as $message) {
            if ($message->value instanceof FactionPick && $message->value->unitDefId !== null) {
                $ids[$message->value->unitDefId] = true;
                $picked[$message->value->unitDefId] = true;
            }
        }
        if ($ids === []) {
            return [];
        }
        ksort($ids);

        $release = self::release($replay->script->gameType);
        $list = ReplayCheck::unitList($replay);
        $names = $list === null ? self::releaseNames($release, array_key_last($ids)) : null;
        if ($list === null && ($names === null || ! self::picksAreStartUnits($release, $names, array_keys($picked)))) {
            return [];
        }
        $named = [];
        foreach (array_keys($ids) as $id) {
            $name = $list !== null ? $list->name($id) : $names[$id - 1] ?? null;
            if ($name !== null) {
                $named[$id] = $name;
            }
        }
        $facts = self::facts($release, array_values($named));

        $out = [];
        foreach ($named as $id => $name) {
            $stats = $facts[$name]['stats'] ?? [];
            $number = fn (string $key) => is_int($stats[$key] ?? null) || is_float($stats[$key] ?? null) ? $stats[$key] : null;
            $out[] = [
                'unit_def_id' => $id, 'name' => $name, 'display_name' => $facts[$name]['full_name'] ?? null,
                'metal' => $number('metalCost') ?? 0, 'energy' => $number('energyCost') ?? 0,
                'build_time' => $number('buildTime'), 'category' => null,
            ];
        }

        return $out;
    }

    /**
     * The catalogue's game and release for the game type, which is the game's
     * name, a space and the release, where either may hold spaces. When games
     * share a name and a release, the one reported in full is given.
     *
     * @return array{game_id: string, version: string, full: bool}|null
     */
    public static function release(string $gameType): ?array
    {
        $splits = [];
        for ($at = strpos($gameType, ' '); $at !== false; $at = strpos($gameType, ' ', $at + 1)) {
            $splits[substr($gameType, 0, $at)] = substr($gameType, $at + 1);
        }
        if ($splits === []) {
            return null;
        }
        $row = DB::table('game as g')->join('game_version as v', 'v.game_id', '=', 'g.id')
            ->whereIn('g.display_name', array_keys($splits))->whereIn('v.version', array_values($splits))
            ->orderByDesc('v.reported_in_full')->get(['g.id', 'g.display_name', 'v.version', 'v.reported_in_full'])
            ->first(fn ($r) => ($splits[$r->display_name] ?? null) === $r->version);
        if ($row !== null) {
            return ['game_id' => (string) $row->id, 'version' => (string) $row->version, 'full' => (bool) $row->reported_in_full];
        }
        // A release the catalogue has not seen still gets the game's latest unit facts.
        $game = DB::table('game')->whereIn('display_name', array_keys($splits))->get(['id', 'display_name'])
            // MariaDB ignores a space at the end of a name, so it can match one the game type does not hold.
            ->filter(fn ($g) => isset($splits[$g->display_name]))->sortByDesc(fn ($g) => strlen((string) $g->display_name))->first();

        return $game === null ? null : ['game_id' => (string) $game->id, 'version' => $splits[$game->display_name], 'full' => false];
    }

    /**
     * The release's unit names in the engine's order, so id 1 is the first.
     * Null when the catalogue does not hold the release in full, or holds
     * fewer units than the replay's highest id, which means it is missing some.
     *
     * @param  array{game_id: string, version: string, full: bool}|null  $release
     * @return list<string>|null
     */
    private static function releaseNames(?array $release, int $highest): ?array
    {
        if ($release === null || ! $release['full']) {
            return null;
        }
        $names = DB::table('game_unit_revision as r')->join('game_unit as u', 'u.id', '=', 'r.unit_id')
            ->where('u.game_id', $release['game_id'])->where('r.version', $release['version'])
            ->pluck('u.unit_name')->all();
        sort($names, SORT_STRING);

        return count($names) < $highest ? null : $names;
    }

    /**
     * A faction pick names a start unit. When the release's names put a pick
     * on any other unit, the catalogue's list is not the engine's, so none of
     * its names can be trusted. Nor can they when the game lists no start units.
     *
     * @param  array{game_id: string, version: string, full: bool}  $release
     * @param  list<string>  $names
     * @param  list<int>  $picked
     */
    private static function picksAreStartUnits(array $release, array $names, array $picked): bool
    {
        if ($picked === []) {
            return true;
        }
        $starts = json_decode((string) DB::table('game')->where('id', $release['game_id'])->value('start_units'), true);
        if (! is_array($starts) || $starts === []) {
            return false;
        }
        $starts = array_map(fn ($s) => strtolower((string) $s), $starts);
        foreach ($picked as $id) {
            if (! in_array(strtolower($names[$id - 1] ?? ''), $starts, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Each unit's full name and stats, from the release's revision when the
     * catalogue has one and the unit's latest facts otherwise.
     *
     * @param  array{game_id: string, version: string, full: bool}|null  $release
     * @param  list<string>  $names
     * @return array<string, array{full_name: ?string, stats: array<string, mixed>}>
     */
    private static function facts(?array $release, array $names): array
    {
        if ($release === null || $names === []) {
            return [];
        }
        $out = [];
        foreach (DB::table('game_unit')->where('game_id', $release['game_id'])->whereIn('unit_name', $names)->get(['unit_name', 'full_name', 'stats']) as $u) {
            $out[$u->unit_name] = ['full_name' => $u->full_name, 'stats' => json_decode((string) $u->stats, true) ?: []];
        }
        $revisions = DB::table('game_unit_revision as r')->join('game_unit as u', 'u.id', '=', 'r.unit_id')
            ->where('u.game_id', $release['game_id'])->where('r.version', $release['version'])->whereIn('u.unit_name', $names)
            ->get(['u.unit_name', 'r.full_name', 'r.stats']);
        foreach ($revisions as $r) {
            $out[$r->unit_name] = ['full_name' => $r->full_name, 'stats' => json_decode((string) $r->stats, true) ?: []];
        }

        return $out;
    }
}
