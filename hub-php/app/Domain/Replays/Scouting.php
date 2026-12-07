<?php

namespace App\Domain\Replays;

/**
 * When each side first saw its enemies, for the replay page's Summary tab
 * (#968), from the `scouting` part of its kept match stats file. A side is an
 * ally team. Coilbox works the frames out from the sight the track holds.
 */
final class Scouting
{
    /**
     * @param  list<array{team: int, side: ?int, name: string, colour: ?string}>  $teams  the page's teams, as `ReplayPage` lists them for build orders
     */
    public function __construct(private readonly MatchStats $stats, private readonly array $teams) {}

    /**
     * Each side in order, with its own teams, when it first saw each enemy
     * team's start unit and buildings, and each enemy unit type it saw or
     * detected, earliest first. A type is `detected` when the side had one on
     * radar before it had one in sight, which only a radar unit does, since
     * the engine sets the radar bit with every sight. Times are seconds from
     * the match's first frame, as the unit map's clock counts. Something a
     * side never saw is null, or left out of `types`. Empty when the file has
     * no scouting part.
     *
     * @return list<array{side: int, teams: list<array{name: string, colour: ?string}>, enemies: list<array{name: string, colour: ?string, startUnit: ?array{frame: int, time: int}, building: ?array{frame: int, time: int}}>, types: list<array{name: string, seen: ?array{frame: int, time: int}, detected: ?array{frame: int, time: int}, first: int}>}>
     */
    public function sides(): array
    {
        $scouting = $this->stats->scouting();
        if ($scouting === null) {
            return [];
        }
        $names = $this->stats->unitTypes()['name'] ?? [];
        $first = $this->stats->firstFrame();
        $perSecond = max(1, $this->stats->framesPerSecond());
        $at = fn (?int $frame) => $frame === null ? null : ['frame' => $frame, 'time' => intdiv(max(0, $frame - $first), $perSecond)];
        $byTeam = array_column($this->teams, null, 'team');
        $named = fn (int $team) => ['name' => $byTeam[$team]['name'] ?? 'Team '.($team + 1), 'colour' => $byTeam[$team]['colour'] ?? null];

        $sides = [];
        foreach ($scouting['teams']['side'] as $r => $side) {
            $sides[$side] ??= self::side($side);
            $sides[$side]['enemies'][] = $named($scouting['teams']['team'][$r]) + [
                'startUnit' => $at($scouting['teams']['startUnit'][$r]),
                'building' => $at($scouting['teams']['building'][$r]),
            ];
        }
        foreach ($scouting['types']['side'] as $r => $side) {
            $seen = $scouting['types']['seen'][$r];
            $radar = $scouting['types']['radar'][$r];
            if ($seen === null && $radar === null) {
                continue;
            }
            $sides[$side] ??= self::side($side);
            $type = $scouting['types']['type'][$r];
            $sides[$side]['types'][] = [
                'name' => $names[$type] ?? (string) $type,
                'seen' => $at($seen),
                'detected' => $radar !== null && ($seen === null || $radar < $seen) ? $at($radar) : null,
                'first' => min(array_filter([$seen, $radar], fn ($f) => $f !== null)),
            ];
        }
        foreach ($this->teams as $team) {
            if (isset($sides[$team['side']])) {
                $sides[$team['side']]['teams'][] = $named($team['team']);
            }
        }
        ksort($sides);
        foreach ($sides as &$entry) {
            usort($entry['types'], fn ($a, $b) => [$a['first'], $a['name']] <=> [$b['first'], $b['name']]);
        }

        return array_values($sides);
    }

    /** @return array{side: int, teams: list<mixed>, enemies: list<mixed>, types: list<mixed>} */
    private static function side(int $side): array
    {
        return ['side' => $side, 'teams' => [], 'enemies' => [], 'types' => []];
    }
}
