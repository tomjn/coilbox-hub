<?php

namespace App\Domain\Replays;

/**
 * Where each player's economy let them down, for the Economy tab (#907). It
 * reads the `economy` part of the replay's kept match stats file, from
 * version 6: time stalled, resources lost to full storage, idle factory time
 * and builders with no work, and the stretches of stalls and idle factories
 * for each player's strip. Teams are grouped by the page's sides.
 */
final class EconomyHealth
{
    /** The strip's lanes, top first, each with the stretch kind it draws and its label. Losses to full storage are not drawn, as they run for much of most matches. */
    public const LANES = [
        'metal' => [MatchStats::METAL_STALL, 'Metal stall'],
        'energy' => [MatchStats::ENERGY_STALL, 'Energy stall'],
        'factory' => [MatchStats::IDLE_FACTORY, 'Idle factory'],
    ];

    /**
     * @param  list<array{team: int, side: ?int, name: string, colour: ?string}>  $teams  the page's teams, as `ReplayPage` lists them for build orders
     */
    public function __construct(private readonly MatchStats $stats, private readonly array $teams) {}

    /** Whether the file has an economy part. A file before version 6 has none. */
    public function analysed(): bool
    {
        return $this->stats->economy() !== null;
    }

    /**
     * Each side in the page's order, then the teams on no side, with its
     * teams. For each team: seconds stalled and resources lost to full
     * storage (null when the track had no team numbers), idle factory seconds
     * and their share of factory time (null with no factory), the share of
     * builder time with no work (null with no builder), and its bars, one
     * list per lane of `LANES`. A bar's `at` and `width` are parts of the
     * match from 0 to 1, and `time` and `endTime` seconds from the first
     * frame, as the unit map's clock counts.
     *
     * @return list<array{side: ?int, name: ?string, teams: list<array{team: int, name: string, colour: ?string, stall: ?array{metal: int, energy: int}, excess: ?array{metal: int, energy: int}, idleFactory: ?array{seconds: int, share: float}, idleBuilders: ?float, bars: array<string, list<array{frame: int, time: int, endTime: int, at: float, width: float}>>}>}>
     */
    public function sides(): array
    {
        $economy = $this->stats->economy();
        if ($economy === null) {
            return [];
        }
        $first = $this->stats->firstFrame();
        $span = max(1, $this->stats->lastFrame() - $first);
        $perSecond = max(1, $this->stats->framesPerSecond());
        $seconds = fn (int $frames) => intdiv(max(0, $frames), $perSecond);
        $place = fn (int $frame) => min(1, max(0, ($frame - $first) / $span));

        $bars = [];
        $lanes = array_flip(array_map(fn ($lane) => $lane[0], self::LANES));
        foreach ($economy['stretches']['team'] as $i => $team) {
            $lane = $lanes[$economy['stretches']['kind'][$i]] ?? null;
            if ($lane === null) {
                continue;
            }
            $start = $economy['stretches']['start'][$i];
            $end = $economy['stretches']['end'][$i];
            $bars[$team][$lane][] = [
                'frame' => $start, 'time' => $seconds($start - $first), 'endTime' => $seconds($end - $first),
                'at' => $place($start), 'width' => $place($end) - $place($start),
            ];
        }

        $byTeam = array_column($this->teams, null, 'team');
        $groups = [];
        foreach ($economy['teams'] as $t => $team) {
            $known = $byTeam[$team] ?? null;
            $side = $known['side'] ?? null;
            $resource = fn (string $key) => isset($economy[$key]) ? ['metal' => $economy[$key]['metal'][$t], 'energy' => $economy[$key]['energy'][$t]] : null;
            $stall = $resource('stallFrames');
            $factoryFrames = $economy['factoryFrames'][$t];
            $builderFrames = $economy['builderFrames'][$t];
            $groups[$side ?? -1][] = [
                'team' => $team,
                'name' => $known['name'] ?? 'Team '.($team + 1),
                'colour' => $known['colour'] ?? null,
                'stall' => $stall === null ? null : array_map($seconds, $stall),
                'excess' => $resource('excess'),
                'idleFactory' => $factoryFrames === 0 ? null : ['seconds' => $seconds($economy['idleFactoryFrames'][$t]), 'share' => $economy['idleFactoryFrames'][$t] / $factoryFrames],
                'idleBuilders' => $builderFrames === 0 ? null : $economy['idleBuilderFrames'][$t] / $builderFrames,
                'bars' => array_map(fn ($lane) => $bars[$team][$lane] ?? [], array_combine(array_keys(self::LANES), array_keys(self::LANES))),
            ];
        }
        // The page's sides in order, then teams on no side.
        uksort($groups, fn (int $a, int $b) => [$a === -1, $a] <=> [$b === -1, $b]);
        $out = [];
        foreach ($groups as $side => $teams) {
            $out[] = ['side' => $side === -1 ? null : $side, 'name' => $side === -1 ? null : 'Team '.($side + 1), 'teams' => $teams];
        }

        return $out;
    }
}
