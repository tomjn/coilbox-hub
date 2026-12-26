<?php

namespace App\Domain\Replays;

/**
 * The fights of a match for the replay page's Battles tab (#914), from the
 * `battles` part of its kept match stats file. Coilbox finds them and writes
 * each team's losses and the units it had there. This groups the teams into
 * the page's sides.
 */
final class Battles
{
    /** The side of teams the page puts on no side, such as the game's own neutral team. */
    public const NO_SIDE = -1;

    /**
     * @param  list<array{team: int, side: ?int, name: string, colour: ?string}>  $teams  the page's teams, as `ReplayPage` lists them for build orders
     */
    public function __construct(private readonly MatchStats $stats, private readonly array $teams) {}

    /** Whether the file has a battles part. A file before version 4 has none. */
    public function analysed(): bool
    {
        return $this->stats->battles() !== null;
    }

    /**
     * Each battle in time order. `time` and `length` are in seconds, counted
     * from the match's first frame as the unit map's clock counts. Each side
     * lists the teams that were in the battle, with their losses and what
     * they had there, added up, and each unit type it lost or had. `least`
     * is the side that lost the least metal, or null when only one side was
     * there or two lost the same.
     *
     * @return list<array<string, mixed>>
     */
    public function list(): array
    {
        $battles = $this->stats->battles();
        if ($battles === null) {
            return [];
        }
        $first = $this->stats->firstFrame();
        $perSecond = max(1, $this->stats->framesPerSecond());
        $byTeam = array_column($this->teams, null, 'team');

        $out = [];
        foreach ($battles['start'] as $i => $start) {
            $end = $battles['end'][$i];
            $out[$i] = [
                'start' => $start, 'end' => $end,
                'time' => intdiv(max(0, $start - $first), $perSecond),
                'length' => intdiv(max(0, $end - $start), $perSecond),
                'box' => [$battles['minX'][$i], $battles['minZ'][$i], $battles['maxX'][$i], $battles['maxZ'][$i]],
                'wreckMetal' => $battles['wreckMetal'][$i],
                'sides' => [],
                'least' => null,
            ];
        }

        $sideOf = [];
        foreach ($battles['teams']['battle'] as $r => $i) {
            $team = $battles['teams']['team'][$r];
            $known = $byTeam[$team] ?? null;
            $side = $known['side'] ?? self::NO_SIDE;
            $sideOf[$i][$team] = $side;
            $entry = &$out[$i]['sides'][$side];
            $entry ??= ['teams' => [], 'lost' => 0, 'lostMetal' => 0, 'present' => 0, 'presentMetal' => 0, 'types' => []];
            $entry['teams'][] = ['team' => $team, 'name' => $known['name'] ?? 'Team '.($team + 1), 'colour' => $known['colour'] ?? null];
            foreach (['lost', 'lostMetal', 'present', 'presentMetal'] as $column) {
                $entry[$column] += $battles['teams'][$column][$r];
            }
            unset($entry);
        }

        foreach ($battles['types']['battle'] as $r => $i) {
            $side = $sideOf[$i][$battles['types']['team'][$r]] ?? self::NO_SIDE;
            $type = $battles['types']['type'][$r];
            $tile = &$out[$i]['sides'][$side]['types'][$type];
            $tile ??= ['present' => 0, 'lost' => 0];
            $tile['present'] += $battles['types']['present'][$r];
            $tile['lost'] += $battles['types']['lost'][$r];
            unset($tile);
        }

        $names = $this->stats->unitTypes()['name'] ?? [];
        foreach ($out as $i => $battle) {
            // The page's sides in order, then teams on no side.
            uksort($battle['sides'], fn (int $a, int $b) => [$a === self::NO_SIDE, $a] <=> [$b === self::NO_SIDE, $b]);
            foreach ($battle['sides'] as $side => $entry) {
                // Most brought first, then most lost, then by name.
                uksort($entry['types'], fn (int $a, int $b) => [$entry['types'][$b]['present'], $entry['types'][$b]['lost'], $names[$a] ?? ''] <=> [$entry['types'][$a]['present'], $entry['types'][$a]['lost'], $names[$b] ?? '']);
                $battle['sides'][$side] = $entry;
            }
            $battle['least'] = self::least($battle['sides']);
            $out[$i] = $battle;
        }

        return array_values($out);
    }

    /**
     * The unit type names the battles name, for their build pictures.
     *
     * @return list<string>
     */
    public function typeNames(): array
    {
        $names = $this->stats->unitTypes()['name'] ?? [];
        $types = array_unique($this->stats->battles()['types']['type'] ?? []);

        return array_values(array_map(fn (int $t) => $names[$t] ?? (string) $t, $types));
    }

    /** Each unit type's name, by row of unitTypes. @return list<string> */
    public function names(): array
    {
        return $this->stats->unitTypes()['name'] ?? [];
    }

    /**
     * The side that lost the least metal among the page's sides in the
     * battle. Teams on no side do not count.
     *
     * @param  array<int, array{lostMetal: int}>  $sides
     */
    private static function least(array $sides): ?int
    {
        $losses = array_map(fn ($s) => $s['lostMetal'], $sides);
        unset($losses[self::NO_SIDE]);
        if (count($losses) < 2) {
            return null;
        }
        $at = array_keys($losses, min($losses), true);

        return count($at) === 1 ? $at[0] : null;
    }
}
