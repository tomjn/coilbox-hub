<?php

namespace App\Domain\Replays;

use Illuminate\Support\Facades\DB;

/**
 * Each team's figures at one moment of a match, added up from its kept match
 * stats file (#905). The replay page's stats grid reads them here, and so does
 * `resources/js/replays/stats.ts` in the browser, by the same rules, when the
 * grid follows the unit map's clock. Panels that follow the same clock read
 * their figures the same way.
 *
 * Values are in metal, as the page's awards are. The file keeps metal and
 * energy apart, and no rate between them is agreed across games.
 */
final class MatchFigures
{
    /** The unit classes in each value column. Coilbox's grid uses the same split. */
    public const GROUPS = [
        'army' => ['offence', 'defence'],
        'economy' => ['economy'],
        'other' => ['factory', 'builder', 'intelligence', 'transport', 'unclassified'],
    ];

    /** The figures of each team, in the grid's column order. */
    public const COLUMNS = [
        'total' => 'Total value', 'army' => 'Army value', 'economy' => 'Economy value', 'other' => 'Other value',
        'units' => 'Units', 'lost' => 'Units lost', 'value_lost' => 'Value lost', 'killed' => 'Units killed', 'value_killed' => 'Value killed',
    ];

    /** The columns where fewer is better. */
    public const LOW_IS_GOOD = ['lost', 'value_lost'];

    /** The green's opacity behind the best team's cell. Chosen by eye, so white text stays clear on it. */
    public const MOST_SHADE = 0.35;

    private function __construct(private readonly MatchStats $stats, public readonly string $sha256) {}

    /**
     * The replay's kept file, or null when it keeps none or the file does not
     * read. A file newer than `MatchStats::VERSION` is drawn from the parts the
     * reader knows (#929).
     */
    public static function of(string $gameId): ?self
    {
        $sha256 = DB::table('replay_stats')->where('game_id', $gameId)->value('sha256');
        $stats = $sha256 === null ? null : MatchStats::kept($gameId);

        return $stats === null ? null : self::from($stats, (string) $sha256);
    }

    public static function from(MatchStats $stats, string $sha256 = ''): self
    {
        return new self($stats, $sha256);
    }

    /**
     * Whether the replay keeps a file, of any version, without reading it. A
     * tab that needs the file is offered only then.
     */
    public static function kept(string $gameId): bool
    {
        return DB::table('replay_stats')->where('game_id', $gameId)->exists();
    }

    public function stats(): MatchStats
    {
        return $this->stats;
    }

    /** Where the browser reads the same file. */
    public function url(string $gameId): string
    {
        return self::address($gameId, $this->sha256);
    }

    /** Where the browser reads the replay's kept file, without reading it here. Null when the hub keeps none. */
    public static function keptUrl(string $gameId): ?string
    {
        $sha256 = DB::table('replay_stats')->where('game_id', $gameId)->value('sha256');

        return $sha256 === null ? null : self::address($gameId, (string) $sha256);
    }

    private static function address(string $gameId, string $sha256): string
    {
        return '/api/v1/replays/'.$gameId.'/stats/'.$sha256;
    }

    public function firstFrame(): int
    {
        return $this->stats->firstFrame();
    }

    public function lastFrame(): int
    {
        return $this->stats->lastFrame();
    }

    public function framesPerSecond(): int
    {
        return $this->stats->framesPerSecond();
    }

    /**
     * The frame `minutes` of match time falls on, counted from the first frame
     * as the unit map's clock counts. No minutes is the end of the match.
     */
    public function frameOf(?float $minutes): int
    {
        if ($minutes === null) {
            return $this->lastFrame();
        }

        return (int) min($this->lastFrame(), $this->firstFrame() + round($minutes * 60 * $this->framesPerSecond()));
    }

    /**
     * Each team's figures at a frame, by team. A team the file has no row for
     * has zeros. Losses and kills are null in a version 1 file, which has no
     * kills table.
     *
     * @param  list<int>  $teams
     * @return array<int, array<string, int|null>>
     */
    public function at(int $frame, array $teams): array
    {
        $kills = $this->stats->kills();
        $out = [];
        foreach ($teams as $team) {
            $out[$team] = array_fill_keys(array_keys(self::COLUMNS), 0);
            if ($kills === null) {
                $out[$team] = array_merge($out[$team], ['lost' => null, 'value_lost' => null, 'killed' => null, 'value_killed' => null]);
            }
        }

        $value = $this->stats->value();
        if ($value !== null) {
            $samples = count($value['alive']['metal'][0][0] ?? []);
            $i = max(0, min($samples - 1, intdiv($frame - $this->firstFrame(), $value['step'])));
            foreach ($value['teams'] as $t => $team) {
                if (! isset($out[$team]) || $samples === 0) {
                    continue;
                }
                foreach ($value['classes'] as $c => $class) {
                    $worth = $value['alive']['metal'][$t][$c][$i];
                    $group = self::groupOf($class);
                    $out[$team][$group] += $worth;
                    $out[$team]['total'] += $worth;
                }
            }
        }

        $composition = $this->stats->composition() ?? ['frame' => [], 'team' => [], 'built' => []];
        foreach ($composition['frame'] as $r => $at) {
            if ($at > $frame) {
                break;
            }
            $team = $composition['team'][$r];
            if (isset($out[$team])) {
                $out[$team]['units'] += $composition['built'][$r];
            }
        }

        foreach ($kills['frame'] ?? [] as $r => $at) {
            if ($at > $frame) {
                break;
            }
            $team = $kills['team'][$r];
            $killer = $kills['killerTeam'][$r];
            if (isset($out[$team])) {
                $out[$team]['lost']++;
                $out[$team]['value_lost'] += $kills['metal'][$r];
            }
            // A kill of the killer's own team's unit is a loss and not a kill.
            if ($killer !== null && $killer !== $team && isset($out[$killer])) {
                $out[$killer]['killed']++;
                $out[$killer]['value_killed'] += $kills['metal'][$r];
            }
        }

        return $out;
    }

    /**
     * The first frame at which a side had no units left, finished or being
     * built, after it had some. From then on the grid shows who lost, so it
     * stays hidden until the reader asks who won. The last frame when no side
     * ran out.
     *
     * @param  array<int, int>  $sideOf  each team's side
     */
    public function revealFrame(array $sideOf): int
    {
        $composition = $this->stats->composition();
        if ($composition === null) {
            return $this->lastFrame();
        }
        $owned = [];
        $rows = count($composition['frame']);
        for ($r = 0; $r < $rows; $r++) {
            $team = $composition['team'][$r];
            if (isset($sideOf[$team])) {
                $side = $sideOf[$team];
                $owned[$side] = ($owned[$side] ?? 0) + $composition['built'][$r] + $composition['building'][$r];
            }
            // A side is counted once every change on the frame is in.
            $frame = $composition['frame'][$r];
            if ($r + 1 < $rows && $composition['frame'][$r + 1] === $frame) {
                continue;
            }
            if (in_array(0, $owned, true)) {
                return min($frame, $this->lastFrame());
            }
        }

        return $this->lastFrame();
    }

    /**
     * How strongly to shade each team's cell in a column, from 0 to 1, where 1
     * is the best of the teams. All equal, or missing, shades nothing.
     *
     * @param  array<int, int|null>  $values  by team
     * @return array<int, float>
     */
    public static function shades(array $values, bool $lowIsGood): array
    {
        $known = array_filter($values, fn ($v) => $v !== null);
        if ($known === []) {
            return array_map(fn () => 0.0, $values);
        }
        $low = min($known);
        $high = max($known);

        return array_map(function ($v) use ($low, $high, $lowIsGood) {
            if ($v === null || $high === $low) {
                return 0.0;
            }
            $share = ($v - $low) / ($high - $low);

            return (float) ($lowIsGood ? 1 - $share : $share);
        }, $values);
    }

    /** The cell's green, stronger for the better teams, or null for none. */
    public static function shadeColour(float $shade): ?string
    {
        return $shade <= 0 ? null : 'rgb(16 185 129 / '.round($shade * self::MOST_SHADE, 3).')';
    }

    private static function groupOf(string $class): string
    {
        foreach (self::GROUPS as $group => $classes) {
            if (in_array($class, $classes, true)) {
                return $group;
            }
        }

        return 'other';
    }
}
