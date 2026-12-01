<?php

namespace App\Domain\Replays;

use Illuminate\Support\Collection;

/**
 * A player's usual milestone times beside everyone's on the same map (#806).
 * Only the player's analysed replays count. A replay is timed by the player's
 * team, so teammates share a time. The middle times are worked out as the map
 * page works them out, by {@see MilestoneTimes::tallied}.
 */
final class PlayerMilestones
{
    /** Game and map pairs shown, most played first. The same number as the most played maps. */
    public const MAPS = PlayerPage::MAPS;

    /**
     * @param  Collection<int, object>  $matches  one row for each of the player's replays, with `game_id`, `game`, `map` and the player's `team`
     * @return array{replays: int, analysed: int, map_count: int, maps: list<string>, groups: list<array{game: string, map: string, replays: int, milestones: list<array<string, mixed>>}>}
     */
    public static function of(Collection $matches): array
    {
        $timed = MilestoneTimes::teams($matches->pluck('game_id')->map(strval(...))->all());
        $analysed = $matches->filter(fn ($m) => $m->team !== null && isset($timed[$m->game_id]));

        $on = $analysed->filter(fn ($m) => (string) $m->map !== '' && $timed[$m->game_id]['milestones'] !== [])
            ->groupBy(fn ($m) => json_encode([(string) $m->game, (string) $m->map]))
            ->sortBy(fn (Collection $group, string $key) => [-$group->count(), $key]);

        $everyone = [];
        $groups = [];
        foreach ($on->take(self::MAPS) as $group) {
            $map = (string) $group->first()->map;
            $everyone[$map] ??= MilestoneTimes::everyone($map);
            $groups[] = [
                'game' => (string) $group->first()->game,
                'map' => $map,
                'replays' => $group->count(),
                'milestones' => self::milestones($group, $timed, $everyone[$map]),
            ];
        }

        return [
            'replays' => $matches->count(),
            'analysed' => $analysed->count(),
            'map_count' => $on->count(),
            'maps' => array_keys($everyone),
            'groups' => $groups,
        ];
    }

    /**
     * @param  Collection<int, object>  $group  the player's analysed replays of one game on one map
     * @param  array<string, mixed>  $timed
     * @param  array<string, array<string, mixed>>  $everyone
     * @return list<array<string, mixed>>
     */
    private static function milestones(Collection $group, array $timed, array $everyone): array
    {
        $picked = $group->map(fn ($m) => ['game_id' => (string) $m->game_id, 'team' => (int) $m->team])->all();
        $rows = [];
        foreach (MilestoneTimes::tallied($picked, $timed) as $row => $tally) {
            $rows[$row] = $tally + ['row' => $row];
        }

        return array_map(fn (array $row) => [
            'label' => $row['label'],
            'replays' => $row['teams'],
            'built' => count($row['times']),
            'theirs' => MilestoneTimes::spread($row['times']),
            'everyone' => $everyone[$row['row']]['spread'] ?? null,
        ], MilestoneTimes::ordered($rows));
    }
}
