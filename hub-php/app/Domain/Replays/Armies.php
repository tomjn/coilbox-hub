<?php

namespace App\Domain\Replays;

/**
 * What each player owned at one moment of a match, for the replay page's
 * Armies tab (#906), added up from the kept match stats file. Each unit type
 * a team has or had is a tile with how many were alive, being built and lost,
 * and each team has a bar splitting its value by class. `resources/js/replays/army-counts.ts`
 * works the same out in the browser when the tab follows the unit map's
 * clock, so change both together.
 */
final class Armies
{
    /** The bar's segments, in order: the stats grid's value groups, then value still in production. */
    public const SEGMENTS = ['army' => 'Army', 'economy' => 'Economy', 'other' => 'Other', 'production' => 'In production'];

    /**
     * Where each class's tiles go, after the start unit. Then come the other
     * buildings, then the units that move. A file before version 3 does not
     * say which types move, so every other class goes with the units that move.
     */
    private const PLACE = ['factory' => 1, 'economy' => 2, 'defence' => 3];

    private const OTHER_BUILDINGS = 4;

    private const MOBILE = 5;

    public function __construct(private readonly MatchStats $stats) {}

    /**
     * Each team's unit types in tile order: what the team started with, then
     * factories, economy, defence, other buildings, then the units that move.
     * Within each, by metal cost, cheapest first. A team lists every type it
     * had at any time in the match.
     *
     * @return array<int, list<int>> rows of unitTypes, by team
     */
    public function order(): array
    {
        $types = $this->stats->unitTypes();
        $composition = $this->stats->composition();
        if ($types === null || $composition === null) {
            return [];
        }
        $had = [];
        $first = [];
        $replacedAt = [];
        foreach ($composition['frame'] as $r => $frame) {
            $team = $composition['team'][$r];
            $type = $composition['type'][$r];
            $had[$team][$type] = true;
            if ($composition['why'][$r] === MatchStats::REPLACED) {
                $replacedAt[$team][$frame] = true;
            }
        }
        foreach ($composition['frame'] as $r => $frame) {
            if ($composition['why'][$r] !== MatchStats::STARTED) {
                continue;
            }
            $team = $composition['team'][$r];
            // The team's first unit, and one the game's script put in place of a start unit on the same frame.
            if (! isset($first[$team]) || isset($replacedAt[$team][$frame])) {
                $first[$team][$composition['type'][$r]] = true;
            }
        }
        $out = [];
        foreach ($had as $team => $set) {
            $list = array_keys($set);
            usort($list, function (int $a, int $b) use ($types, $first, $team) {
                $place = fn (int $t) => isset($first[$team][$t]) ? 0
                    : (self::PLACE[$types['class'][$t]] ?? (($types['mobile'][$t] ?? true) ? self::MOBILE : self::OTHER_BUILDINGS));

                return [$place($a), $types['metal'][$a] ?? 0, $types['name'][$a]] <=> [$place($b), $types['metal'][$b] ?? 0, $types['name'][$b]];
            });
            $out[$team] = $list;
        }
        ksort($out);

        return $out;
    }

    /**
     * Each team's tiles at a frame: for every unit type it had at the frame or
     * before, how many were alive, being built and lost. A unit given away
     * leaves the giver's counts and joins the receiver's on the frame it was
     * given, and it is no loss.
     *
     * @param  list<int>  $teams
     * @return array<int, array<int, array{alive: int, building: int, lost: int}>> by team, then row of unitTypes
     */
    public function tiles(int $frame, array $teams): array
    {
        $out = array_fill_keys($teams, []);
        $composition = $this->stats->composition() ?? ['frame' => []];
        foreach ($composition['frame'] as $r => $at) {
            if ($at > $frame) {
                break;
            }
            $team = $composition['team'][$r];
            if (! isset($out[$team])) {
                continue;
            }
            $tile = &$out[$team][$composition['type'][$r]];
            $tile ??= ['alive' => 0, 'building' => 0, 'lost' => 0];
            $tile['alive'] += $composition['built'][$r];
            $tile['building'] += $composition['building'][$r];
            if ($composition['why'][$r] === MatchStats::LOST) {
                $tile['lost']++;
            }
            unset($tile);
        }

        return $out;
    }

    /**
     * Each team's value at a frame, in metal, split as the bar draws it: the
     * stats grid's army, economy and other values, and the value of what is
     * still being built.
     *
     * @param  list<int>  $teams
     * @return array<int, array{army: int, economy: int, other: int, production: int}>
     */
    public function bars(MatchFigures $figures, int $frame, array $teams): array
    {
        $values = $figures->at($frame, $teams);
        $out = [];
        foreach ($teams as $team) {
            $out[$team] = ['army' => $values[$team]['army'], 'economy' => $values[$team]['economy'], 'other' => $values[$team]['other'], 'production' => 0];
        }
        $value = $this->stats->value();
        $samples = count($value['production']['metal'][0] ?? []);
        if ($value !== null && $samples > 0) {
            $i = max(0, min($samples - 1, intdiv($frame - $this->stats->firstFrame(), $value['step'])));
            foreach ($value['teams'] as $t => $team) {
                if (isset($out[$team])) {
                    $out[$team]['production'] = $value['production']['metal'][$t][$i];
                }
            }
        }

        return $out;
    }

    /**
     * Each unit type's name, class and metal cost, by row of unitTypes.
     *
     * @return array<int, array{name: string, class: string, metal: int|float|null}>
     */
    public function types(): array
    {
        $types = $this->stats->unitTypes();
        $out = [];
        foreach ($types['name'] ?? [] as $i => $name) {
            $out[$i] = ['name' => $name, 'class' => $types['class'][$i], 'metal' => $types['metal'][$i]];
        }

        return $out;
    }
}
