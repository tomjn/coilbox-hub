<?php

namespace App\Domain\Replays;

/**
 * Side against side at one moment of a match (#910): each side's amount of a
 * figure and its share of all sides' amounts, drawn as a bar beside the map.
 * Values come from `MatchFigures` and production from `replay_team.history`.
 * `resources/js/replays/side-shares.ts` works the same out in the browser
 * when the bars follow the unit map's clock, so change both together.
 */
final class SideBars
{
    /** The rows, in order: figure => label. */
    public const ROWS = [
        'total' => 'Total value', 'army' => 'Army value', 'metal' => 'Metal produced a minute',
        'energy' => 'Energy produced a minute', 'value_killed' => 'Value killed',
    ];

    /** The rows read from the statistics history rather than the stats file. */
    public const PRODUCTION = ['metal' => 'metal_produced', 'energy' => 'energy_produced'];

    /**
     * Each side's sum of its teams' amounts. A null amount leaves the side's
     * sum null, because the figure is not known for that team.
     *
     * @param  array<int, float|int|null>  $byTeam
     * @param  array<int, int>  $sideOf  each team's side
     * @return array<int, float|null> by side, in the order sides first appear
     */
    public static function sum(array $byTeam, array $sideOf): array
    {
        $out = [];
        foreach ($sideOf as $team => $side) {
            $amount = $byTeam[$team] ?? null;
            if (! array_key_exists($side, $out)) {
                $out[$side] = 0.0;
            }
            $out[$side] = $amount === null || $out[$side] === null ? null : $out[$side] + $amount;
        }

        return $out;
    }

    /**
     * Each side's share of the whole as a percentage, rounded so the shares
     * add to exactly 100. Every share is 0 when the whole is 0, so the bar is
     * empty.
     *
     * @param  array<int, float|int>  $amounts  by side
     * @return array<int, float>
     */
    public static function shares(array $amounts): array
    {
        $whole = array_sum($amounts);
        $out = array_map(fn () => 0.0, $amounts);
        if ($whole <= 0) {
            return $out;
        }
        $last = null;
        foreach ($amounts as $side => $amount) {
            if ($amount > 0) {
                $out[$side] = round($amount / $whole * 100, 2);
                $last = $side;
            }
        }
        // The last side with a share takes what rounding left over.
        $out[$last] = round(100 - (array_sum($out) - $out[$last]), 2);

        return $out;
    }

    /**
     * How much a team produced a minute over the minute of history up to
     * `frame`. The history holds running totals at sample frames. Before two
     * samples are in, the rate is 0.
     *
     * @param  list<array{0: int, 1: float|int}>  $series  frame and running total
     */
    public static function rate(array $series, int $frame, int $framesPerSecond): float
    {
        $minute = 60 * $framesPerSecond;
        $now = null;
        foreach ($series as $i => [$at]) {
            if ($at > $frame) {
                break;
            }
            $now = $i;
        }
        if ($now === null) {
            return 0.0;
        }
        $before = 0;
        foreach ($series as $i => [$at]) {
            if ($at > $series[$now][0] - $minute) {
                break;
            }
            $before = $i;
        }
        $frames = $series[$now][0] - $series[$before][0];

        return $frames <= 0 ? 0.0 : ($series[$now][1] - $series[$before][1]) / ($frames / $minute);
    }
}
