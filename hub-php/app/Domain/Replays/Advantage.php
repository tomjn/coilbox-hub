<?php

namespace App\Domain\Replays;

/**
 * Which side was ahead over a match, and where it turned, for the Economy
 * tab's advantage chart (#915). It reads the `advantage` and `keyMoments`
 * parts of the replay's kept match stats file, from version 5. Each side's
 * share is stacked on the ones before it, so the bands fill the chart's
 * height at every sample.
 */
final class Advantage
{
    /** The query parameter's values, each with the file's share list and the label the page shows. */
    public const CHOICES = [
        'army' => ['army', 'Army value'],
        'economy' => ['economy', 'Economy value'],
        'metal' => ['metalIncome', 'Metal income'],
        'energy' => ['energyIncome', 'Energy income'],
    ];

    /** A side's colour when none of its teams has one. */
    private const NO_COLOUR = '#94a3b8';

    /**
     * @param  list<array{team: int, side: ?int, name: string, colour: ?string}>  $teams  the page's teams, as `ReplayPage` lists them for build orders
     */
    public function __construct(private readonly MatchStats $stats, private readonly array $teams) {}

    /** The query parameter's value, or `army` when it names no choice. */
    public static function choice(string $asked): string
    {
        return isset(self::CHOICES[$asked]) ? $asked : 'army';
    }

    /** Whether the file has an advantage part. A file before version 5 has none. */
    public function analysed(): bool
    {
        return $this->stats->advantage() !== null;
    }

    /** Whether the file has the shares for a choice. Income shares are absent when the track had no team numbers. */
    public function has(string $choice): bool
    {
        return isset(($this->stats->advantage() ?? [])[self::CHOICES[$choice][0]]);
    }

    /**
     * Each side, bottom of the chart first: its ally team, its name as the
     * Battles tab names it, its first team's colour, and its teams' names and
     * colours.
     *
     * @return list<array{side: int, name: string, colour: string, teams: list<array{name: string, colour: ?string}>}>
     */
    public function sides(): array
    {
        $advantage = $this->stats->advantage();
        if ($advantage === null) {
            return [];
        }
        $byTeam = array_column($this->teams, null, 'team');
        $out = [];
        foreach ($advantage['sides'] as $s => $side) {
            $teams = array_map(fn (int $team) => [
                'name' => $byTeam[$team]['name'] ?? 'Team '.($team + 1),
                'colour' => $byTeam[$team]['colour'] ?? null,
            ], $advantage['teams'][$s]);
            $colours = array_values(array_filter(array_column($teams, 'colour')));
            $out[] = ['side' => $side, 'name' => 'Team '.($side + 1), 'colour' => $colours[0] ?? self::NO_COLOUR, 'teams' => $teams];
        }

        return $out;
    }

    /**
     * Each side's band for a chart `width` by `height`, in the order of
     * `sides()`, as points from the left: x, the band's top and its bottom.
     * Each band's bottom is the top of the one before, the first band's bottom
     * is the chart's foot and the last band's top is 0, so the bands fill the
     * height at every sample. Null when the file has no shares for the choice.
     *
     * @return list<list<array{0: float, 1: float, 2: float}>>|null
     */
    public function bands(string $choice, int $width, int $height): ?array
    {
        $advantage = $this->stats->advantage();
        $shares = $advantage[self::CHOICES[$choice][0]] ?? null;
        if ($shares === null) {
            return null;
        }
        $step = (int) ($this->stats->advantageRules()['step'] ?? 1);
        $span = max(1, $this->stats->lastFrame() - $this->stats->firstFrame());
        $samples = count($shares[0]);
        $below = array_fill(0, $samples, 0);
        $out = [];
        foreach ($shares as $side) {
            $band = [];
            foreach ($side as $i => $share) {
                $x = round(min($i * $step, $span) / $span * $width, 1);
                // Worked out from the running total, so rounding never leaves a gap between bands.
                $band[] = [$x, self::y($below[$i] + $share, $height), self::y($below[$i], $height)];
                $below[$i] += $share;
            }
            $out[] = $band;
        }

        return $out;
    }

    /** Seconds between two samples. */
    public function stepSeconds(): int
    {
        return $this->seconds('step');
    }

    /** Seconds a key moment's swing is measured over. */
    public function stretchSeconds(): int
    {
        return $this->seconds('stretch');
    }

    private function seconds(string $rule): int
    {
        return intdiv((int) ($this->stats->advantageRules()[$rule] ?? 0), max(1, $this->stats->framesPerSecond()));
    }

    private static function y(int $share, int $height): float
    {
        return round($height - $share / MatchStats::WHOLE_SHARE * $height, 1);
    }

    /**
     * The key moments in time order. `time` is seconds from the first frame,
     * as the unit map's clock counts, and `at` how far along the match it is,
     * from 0 to 1. `swing` is the side's rise in army share in ten
     * thousandths, and `battle` a row of `battles` or null.
     *
     * @return list<array{frame: int, time: int, at: float, side: int, name: string, swing: int, battle: ?int, startTime: int, endTime: int}>
     */
    public function moments(): array
    {
        $moments = $this->stats->keyMoments();
        if ($moments === null || $this->stats->advantage() === null) {
            return [];
        }
        $first = $this->stats->firstFrame();
        $span = max(1, $this->stats->lastFrame() - $first);
        $perSecond = max(1, $this->stats->framesPerSecond());
        $seconds = fn (int $frame) => intdiv(max(0, $frame - $first), $perSecond);
        $out = [];
        foreach ($moments['frame'] as $i => $frame) {
            $out[] = [
                'frame' => $frame, 'time' => $seconds($frame), 'at' => min(1, max(0, ($frame - $first) / $span)),
                'side' => $moments['side'][$i], 'name' => 'Team '.($moments['side'][$i] + 1),
                'swing' => $moments['swing'][$i], 'battle' => $moments['battle'][$i],
                'startTime' => $seconds($moments['start'][$i]), 'endTime' => $seconds($moments['end'][$i]),
            ];
        }
        usort($out, fn ($a, $b) => $a['frame'] <=> $b['frame']);

        return $out;
    }
}
