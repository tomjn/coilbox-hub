<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\MatchFigures;
use App\Domain\Replays\MatchStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ChecksReplays;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * The Summary tab's stats grid (#905), for the real SplinterFaction replay on
 * Tumult: team 0 against team 1, each its own side. The stats file is written
 * by hand from Coilbox's `docs/reference/match-stats-format.md`.
 */
class ReplayStatsGridTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;

    private const SHOWN = '[body:has(#replays-show-results:checked)_&]';

    /** The unit types: a commander, a tank and a metal extractor. */
    private const TYPES = ['name' => ['sfcom', 'tank', 'mex'], 'class' => ['builder', 'offence', 'economy'], 'metal' => [1000, 100, 50], 'energy' => [null, 900, 500], 'icon' => [null, null, null]];

    private const LAST_FRAME = 2400;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
        $this->replayMirror();
        Queue::fake();
        $this->uploaded(self::SF, 'sf-tumult', self::summary('sf-tumult'), 'Player');
        $this->check(self::SF);
        $this->assertSame([0 => 0, 1 => 1], DB::table('replay_team')->where('game_id', self::SF)->orderBy('team')->pluck('ally_team', 'team')->all());
    }

    /**
     * Both teams start with a commander. Team 0 builds a tank. Team 1 builds
     * a metal extractor and a tank, which team 0's tank kills at frame 1800.
     * Team 0's tank self destructs at 1900. At 2100 team 0's commander kills
     * all team 1 has left, so side 1 runs out of units then.
     *
     * @return array<string, mixed>
     */
    private static function statsFile(int $version = 2): array
    {
        $rows = ['frame' => [], 'team' => [], 'type' => [], 'why' => [], 'built' => [], 'building' => []];
        $kills = ['frame' => [], 'unit' => [], 'type' => [], 'team' => [], 'killer' => [], 'killerType' => [], 'killerTeam' => [], 'metal' => [], 'energy' => []];
        $row = function (int $frame, int $team, int $type, int $why) use (&$rows) {
            [$built, $building] = match ($why) {
                MatchStats::STARTED => [0, 1], MatchStats::FINISHED => [1, -1], MatchStats::LOST => [-1, 0],
            };
            foreach (compact('frame', 'team', 'type', 'why', 'built', 'building') as $column => $cell) {
                $rows[$column][] = $cell;
            }
        };
        $kill = function (int $frame, int $unit, int $type, int $team, ?int $killerTeam, ?int $killerType) use (&$kills, $row) {
            $row($frame, $team, $type, MatchStats::LOST);
            $cells = ['frame' => $frame, 'unit' => $unit, 'type' => $type, 'team' => $team, 'killer' => $killerTeam === null ? null : 99,
                'killerType' => $killerType, 'killerTeam' => $killerTeam, 'metal' => self::TYPES['metal'][$type], 'energy' => 0];
            foreach ($cells as $column => $cell) {
                $kills[$column][] = $cell;
            }
        };
        foreach ([0, 1] as $team) {
            $row(0, $team, 0, MatchStats::STARTED);
            $row(0, $team, 0, MatchStats::FINISHED);
        }
        $row(300, 0, 1, MatchStats::STARTED);
        $row(600, 0, 1, MatchStats::FINISHED);
        $row(900, 1, 2, MatchStats::STARTED);
        $row(1200, 1, 2, MatchStats::FINISHED);
        $row(1500, 1, 1, MatchStats::STARTED);
        $row(1500, 1, 1, MatchStats::FINISHED);
        $kill(1800, 5, 1, 1, 0, 1);
        $kill(1900, 4, 1, 0, 0, 1);
        $kill(2100, 2, 0, 1, 0, 0);
        $kill(2100, 3, 2, 1, 0, 0);

        // What each team owned, finished, at the end of each sample's frame.
        $classes = ['economy', 'defence', 'offence', 'factory', 'builder', 'intelligence', 'transport', 'unclassified'];
        $alive = [];
        foreach ([0, 1] as $t) {
            foreach ($classes as $c => $class) {
                for ($i = 0; $i <= intdiv(self::LAST_FRAME, 30); $i++) {
                    $sum = 0;
                    foreach ($rows['frame'] as $r => $frame) {
                        if ($frame <= $i * 30 && $rows['team'][$r] === $t && self::TYPES['class'][$rows['type'][$r]] === $class) {
                            $sum += $rows['built'][$r] * self::TYPES['metal'][$rows['type'][$r]];
                        }
                    }
                    $alive[$t][$c][$i] = $sum;
                }
            }
        }
        $production = array_fill(0, 2, array_fill(0, intdiv(self::LAST_FRAME, 30) + 1, 0));

        return [
            'statsVersion' => $version, 'gameId' => self::SF, 'loggerVersion' => 6, 'recorderVersion' => 5, 'framesPerSecond' => 30,
            'firstFrame' => 0, 'lastFrame' => self::LAST_FRAME, 'missing' => [],
            'unitTypes' => self::TYPES, 'composition' => $rows,
            'value' => ['step' => 30, 'classes' => $classes, 'teams' => [0, 1],
                'alive' => ['metal' => $alive, 'energy' => $alive], 'production' => ['metal' => $production, 'energy' => $production]],
        ] + ($version >= 2 ? ['kills' => $kills] : []);
    }

    /** @param array<string, mixed> $file */
    private function keep(array $file): string
    {
        $bytes = gzencode(json_encode($file));
        $sha = hash('sha256', $bytes);
        $id = DB::table('replay_stats_submission')->insertGetId([
            'game_id' => self::SF, 'user_id' => self::USER, 'stats_version' => $file['statsVersion'], 'sha256' => $sha, 'size' => strlen($bytes),
            'state' => 'kept', 'sent_at' => '2026-12-06 10:00:00.000000', 'checked_at' => '2026-12-06 10:00:00.000000',
        ]);
        DB::table('replay_stats')->insert([
            'game_id' => self::SF, 'stats_version' => $file['statsVersion'], 'submission_id' => $id, 'sha256' => $sha,
            'size' => strlen($bytes), 'file' => $bytes, 'kept_at' => '2026-12-06 10:00:00.000000',
        ]);

        return $sha;
    }

    /** The cells of a team's row on the page, in column order. */
    private static function row(string $page, int $team): array
    {
        preg_match('#<tr data-team="'.$team.'">(.*?)</tr>#s', $page, $match);
        preg_match_all('#<td data-column="([a-z_]+)"[^>]*>([^<]*)</td>#', $match[1] ?? '', $cells);

        return array_combine($cells[1], $cells[2]);
    }

    /**
     * Each team's figures at a frame, as a plain running sum of the file's
     * lists: the value samples by class, `built` over the composition, and the
     * kills table, where a team's own unit is a loss and not a kill.
     *
     * @param  array<string, mixed>  $file
     * @return array<int, array<string, int>>
     */
    private static function runningSum(array $file, int $frame): array
    {
        $groups = ['economy' => 'economy', 'defence' => 'army', 'offence' => 'army'];
        $out = [];
        foreach ([0, 1] as $t) {
            $out[$t] = array_fill_keys(array_keys(MatchFigures::COLUMNS), 0);
            foreach ($file['value']['classes'] as $c => $class) {
                $worth = $file['value']['alive']['metal'][$t][$c][intdiv($frame, 30)];
                $out[$t][$groups[$class] ?? 'other'] += $worth;
                $out[$t]['total'] += $worth;
            }
            foreach ($file['composition']['frame'] as $r => $at) {
                if ($at <= $frame && $file['composition']['team'][$r] === $t) {
                    $out[$t]['units'] += $file['composition']['built'][$r];
                }
            }
            foreach ($file['kills']['frame'] as $r => $at) {
                if ($at > $frame) {
                    continue;
                }
                if ($file['kills']['team'][$r] === $t) {
                    $out[$t]['lost']++;
                    $out[$t]['value_lost'] += $file['kills']['metal'][$r];
                } elseif ($file['kills']['killerTeam'][$r] === $t) {
                    $out[$t]['killed']++;
                    $out[$t]['value_killed'] += $file['kills']['metal'][$r];
                }
            }
        }

        return $out;
    }

    public function test_the_grid_at_a_chosen_minute_is_a_running_sum_of_the_file(): void
    {
        $file = self::statsFile();
        $sha = $this->keep($file);

        $page = $this->get('/replays/'.self::SF.'?minutes=1')->assertOk()->getContent();
        $expected = self::runningSum($file, 1800);
        $this->assertSame(['total' => 1100, 'army' => 100, 'economy' => 0, 'other' => 1000, 'units' => 2, 'lost' => 0, 'value_lost' => 0, 'killed' => 1, 'value_killed' => 100], $expected[0]);
        $this->assertSame(['total' => 1050, 'army' => 0, 'economy' => 50, 'other' => 1000, 'units' => 2, 'lost' => 1, 'value_lost' => 100, 'killed' => 0, 'value_killed' => 0], $expected[1]);
        foreach ([0, 1] as $team) {
            $this->assertSame(array_map(fn ($v) => number_format($v), $expected[$team]), self::row($page, $team));
        }
        $this->assertStringContainsString('Teams at <span data-stats-time class="tabular-nums">1:00</span>', $page);
        $this->assertStringContainsString('data-url="/api/v1/replays/'.self::SF.'/stats/'.$sha.'" data-reveal-frame="2100" data-ending="false"', $page);
        // Team 0's own tank blowing up is its loss and nobody's kill.
        $at1900 = MatchFigures::of(self::SF)->at(1900, [0, 1]);
        $this->assertSame(self::runningSum($file, 1900), $at1900);
        $this->assertSame([1, 100, 1, 100], [$at1900[0]['lost'], $at1900[0]['value_lost'], $at1900[0]['killed'], $at1900[0]['value_killed']]);
        // Every frame of the match agrees with the plain sum.
        foreach (range(0, self::LAST_FRAME, 30) as $frame) {
            $this->assertSame(self::runningSum($file, $frame), MatchFigures::of(self::SF)->at($frame, [0, 1]), "frame {$frame}");
        }
    }

    public function test_each_column_is_shaded_against_the_other_teams_and_fewer_losses_are_better(): void
    {
        $this->keep(self::statsFile());
        $page = $this->get('/replays/'.self::SF.'?minutes=1')->getContent();
        $best = 'style="background-color: '.MatchFigures::shadeColour(1.0).'"';

        // Team 0 has the larger total, team 1 lost more, and both have two units.
        $this->assertMatchesRegularExpression('#<tr data-team="0">.*?<td data-column="total" [^>]*'.preg_quote($best, '#').'>1,100</td>#s', $page);
        $this->assertMatchesRegularExpression('#<tr data-team="0">.*?<td data-column="lost" [^>]*'.preg_quote($best, '#').'>0</td>#s', $page);
        $this->assertMatchesRegularExpression('#<tr data-team="1">.*?<td data-column="lost" class="[^"]*">1</td>#s', $page);
        $this->assertMatchesRegularExpression('#<tr data-team="0">.*?<td data-column="units" class="[^"]*">2</td>#s', $page);
        $this->assertSame([0 => 1.0, 1 => 0.0], MatchFigures::shades([0 => 0, 1 => 3], true));
        $this->assertSame([0 => 0.0, 1 => 0.5, 2 => 1.0], MatchFigures::shades([0 => 2, 1 => 4, 2 => 6], false));
        $this->assertSame([0 => 0.0, 1 => 0.0], MatchFigures::shades([0 => 5, 1 => 5], false));
    }

    public function test_the_grid_is_hidden_with_the_result_once_a_side_has_run_out_of_units(): void
    {
        $this->keep(self::statsFile());

        // No minute is the end of the match, after side 1 ran out at frame 2100.
        $end = $this->get('/replays/'.self::SF)->assertOk()->getContent();
        $this->assertStringContainsString('data-reveal-frame="2100" data-ending="true"', $end);
        $this->assertStringContainsString('Teams at <span data-stats-time class="tabular-nums">1:20</span>', $end);
        $this->assertMatchesRegularExpression('#<p class="hidden [^"]*group-data-\[ending=true\]:block '.preg_quote(self::SHOWN, '#').':hidden">At this time the figures show who won#', $end);
        $this->assertMatchesRegularExpression('#<div class="flex flex-col gap-2 group-data-\[ending=true\]:hidden '.preg_quote(self::SHOWN, '#').':flex">#', $end);

        $this->assertStringContainsString('data-ending="true"', $this->get('/replays/'.self::SF.'?minutes=1.17')->getContent());
        $this->assertStringContainsString('data-ending="false"', $this->get('/replays/'.self::SF.'?minutes=1.15')->getContent());
    }

    public function test_a_version_1_file_has_no_losses_or_kills(): void
    {
        $this->keep(self::statsFile(1));
        $page = $this->get('/replays/'.self::SF.'?minutes=1')->getContent();

        $this->assertSame(['total' => '1,100', 'army' => '100', 'economy' => '0', 'other' => '1,000', 'units' => '2', 'lost' => '-', 'value_lost' => '-', 'killed' => '-', 'value_killed' => '-'], self::row($page, 0));
        $this->assertStringContainsString('too old to hold losses and kills', $page);
    }

    public function test_no_file_shows_no_grid(): void
    {
        $this->get('/replays/'.self::SF)->assertOk()->assertDontSee('data-stats-grid', false)->assertDontSee('stats-grid.ts', false);
    }

    public function test_a_newer_file_draws_the_grid_and_bars_from_the_parts_the_hub_knows(): void
    {
        $this->keep(self::statsFile());
        $known = $this->get('/replays/'.self::SF.'?minutes=1')->getContent();
        DB::table('replay_stats')->delete();

        $newer = self::statsFile();
        $newer['statsVersion'] = MatchStats::VERSION + 1;
        $newer['futurePart'] = ['label' => ['an-unknown-part']];
        $newer['composition']['extra'] = array_fill(0, count($newer['composition']['frame']), 'an-unknown-column');
        $this->keep($newer);
        $page = $this->get('/replays/'.self::SF.'?minutes=1')->assertOk()->assertSee('data-stats-grid', false)->assertSee('data-side-bars', false)->getContent();

        foreach ([0, 1] as $team) {
            $this->assertSame(self::row($known, $team), self::row($page, $team));
        }
        $this->assertStringNotContainsString('an-unknown-part', $page);
        $this->assertStringNotContainsString('an-unknown-column', $page);
        $this->assertArrayNotHasKey('extra', MatchFigures::of(self::SF)->stats()->composition());
    }

    public function test_only_the_summary_tab_reads_the_file(): void
    {
        $this->keep(self::statsFile());

        $this->get('/replays/'.self::SF.'?tab=events')->assertOk()->assertDontSee('data-stats-grid', false);
    }
}
