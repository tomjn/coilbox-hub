<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\MatchStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ChecksReplays;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * The Economy tab's block of stalls, losses to full storage and idle
 * factories (#907), for the real SplinterFaction replay on Tumult: team 0
 * against team 1, each its own side. Team 7 is on no side of the page. The
 * stats file is written by hand from Coilbox's
 * `docs/reference/match-stats-format.md`, version 6, and its totals are
 * added up from its stretches.
 */
class ReplayEconomyHealthTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;

    /** Ten minutes at 30 frames a second. */
    private const LAST_FRAME = 18000;

    private const BUILDER_STEP = 150;

    /** Team, kind, start, end, unit and amount, in order of start, team, then kind. */
    private const STRETCHES = [
        [0, MatchStats::ENERGY_STALL, 600, 900, null, null],
        [0, MatchStats::ENERGY_EXCESS, 600, 1200, null, 500],
        [1, MatchStats::IDLE_FACTORY, 900, 1800, 55, null],
        [0, MatchStats::ENERGY_STALL, 2400, 3000, null, null],
        [1, MatchStats::METAL_STALL, 3000, 3150, null, null],
        [1, MatchStats::METAL_EXCESS, 3000, 3600, null, 120],
        [1, MatchStats::IDLE_FACTORY, 3000, 3900, 56, null],
        [0, MatchStats::METAL_EXCESS, 6000, 6300, null, 80],
    ];

    private const TEAMS = [0, 1, 7];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
        $this->replayMirror();
        Queue::fake();
        $this->uploaded(self::SF, 'sf-tumult', self::summary('sf-tumult'), 'Player');
        $this->check(self::SF);
    }

    /**
     * Frames of each team's stretches of one kind, or their amounts.
     *
     * @return list<int>
     */
    private static function sum(int $kind, bool $amount = false): array
    {
        return array_map(fn (int $team) => array_sum(array_map(
            fn (array $s) => $amount ? $s[5] : $s[3] - $s[2],
            array_filter(self::STRETCHES, fn (array $s) => $s[0] === $team && $s[1] === $kind),
        )), self::TEAMS);
    }

    /** @return array<string, mixed> */
    private static function statsFile(int $version = 6, bool $economy = true, bool $teamNumbers = true): array
    {
        $file = [
            'statsVersion' => $version, 'gameId' => self::SF, 'loggerVersion' => 9, 'recorderVersion' => 7, 'framesPerSecond' => 30,
            'firstFrame' => 0, 'lastFrame' => self::LAST_FRAME,
            'missing' => $teamNumbers ? [] : ['economy.stallFrames', 'economy.excess', 'economy.excessFrames'],
        ];
        if (! $economy) {
            return $file;
        }
        $stretches = array_filter(self::STRETCHES, fn (array $s) => $teamNumbers || $s[1] === MatchStats::IDLE_FACTORY);
        $columns = ['team', 'kind', 'start', 'end', 'unit', 'amount'];
        $samples = intdiv(self::LAST_FRAME, self::BUILDER_STEP) + 1;
        $file['economyRules'] = ['step' => 30, 'stallPullFrames' => 1, 'minExcess' => 1, 'minFactoryIdle' => 90, 'builderStep' => self::BUILDER_STEP];
        $file['economy'] = [
            'teams' => self::TEAMS,
            // Two factories for team 0, one never idle, and none for team 7.
            'factoryFrames' => [12000, 9000, 0],
            'idleFactoryFrames' => self::sum(MatchStats::IDLE_FACTORY),
            'builderFrames' => [30000, 12000, 0],
            'idleBuilderFrames' => [7500, 6000, 0],
            'idleBuilders' => [array_fill(0, $samples, 2500), array_fill(0, $samples, 5000), array_fill(0, $samples, null)],
            'stretches' => array_combine($columns, array_map(fn (int $c) => array_values(array_column($stretches, $c)), array_keys($columns))),
        ];
        if ($teamNumbers) {
            $file['economy']['stallFrames'] = ['metal' => self::sum(MatchStats::METAL_STALL), 'energy' => self::sum(MatchStats::ENERGY_STALL)];
            $file['economy']['excess'] = ['metal' => self::sum(MatchStats::METAL_EXCESS, true), 'energy' => self::sum(MatchStats::ENERGY_EXCESS, true)];
            $file['economy']['excessFrames'] = ['metal' => self::sum(MatchStats::METAL_EXCESS), 'energy' => self::sum(MatchStats::ENERGY_EXCESS)];
        }

        return $file;
    }

    /** @param array<string, mixed> $file */
    private function keep(array $file): void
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
    }

    /**
     * Each team's figures from the page, by team then figure.
     *
     * @return array<int, array<string, string>>
     */
    private static function figures(string $page): array
    {
        preg_match_all('#<article data-economy-team="(\d+)".*?</article>#s', $page, $teams, PREG_SET_ORDER);
        $out = [];
        foreach ($teams as [$block, $team]) {
            preg_match_all('#<dd data-figure="([a-z-]+)"[^>]*>(.*?)</dd>#s', $block, $m, PREG_SET_ORDER);
            foreach ($m as [, $key, $value]) {
                $out[(int) $team][$key] = trim(preg_replace('/\s+/', ' ', strip_tags($value)));
            }
        }

        return $out;
    }

    private function page(): string
    {
        return $this->get('/replays/'.self::SF.'?tab=economy')->assertOk()->getContent();
    }

    public function test_the_totals_equal_the_sums_of_the_stretches_in_the_file(): void
    {
        $this->keep(self::statsFile());

        $figures = self::figures($this->page());
        $this->assertSame(self::TEAMS, array_keys($figures));
        $time = fn (int $frames) => sprintf('%d:%02d', intdiv(intdiv($frames, 30), 60), intdiv($frames, 30) % 60);
        foreach (self::TEAMS as $t => $team) {
            $this->assertSame($time(self::sum(MatchStats::METAL_STALL)[$t]), $figures[$team]['stall-metal'], "team {$team}");
            $this->assertSame($time(self::sum(MatchStats::ENERGY_STALL)[$t]), $figures[$team]['stall-energy'], "team {$team}");
            $this->assertSame(number_format(self::sum(MatchStats::METAL_EXCESS, true)[$t]), $figures[$team]['excess-metal'], "team {$team}");
            $this->assertSame(number_format(self::sum(MatchStats::ENERGY_EXCESS, true)[$t]), $figures[$team]['excess-energy'], "team {$team}");
        }
        // 900 frames and 900 frames of idle factory, of 9000 frames of factory time.
        $this->assertSame('1:00 (20% of factory time)', $figures[1]['idle-factory']);
        $this->assertSame('0:00 (0% of factory time)', $figures[0]['idle-factory']);
        $this->assertSame(['0:30', '0:05', '0:00', '0:00'], [$figures[0]['stall-energy'], $figures[1]['stall-metal'], $figures[0]['stall-metal'], $figures[1]['stall-energy']]);
        $this->assertSame(['25%', '50%'], [$figures[0]['idle-builders'], $figures[1]['idle-builders']]);
    }

    public function test_teams_are_grouped_by_side_and_shown_without_the_result(): void
    {
        $this->keep(self::statsFile());

        $page = $this->page();
        $this->assertMatchesRegularExpression('#<h3[^>]*>Team 1</h3>.*data-economy-team="0".*<h3[^>]*>Team 2</h3>.*data-economy-team="1".*data-economy-team="7"#s', $page);
        // Team 7 is on no side of the page, and is numbered from 1 like the rest.
        $this->assertStringContainsString('Team 8', $page);
        $this->assertStringNotContainsString('Team 7', $page);
        $this->assertMatchesRegularExpression('#<section data-economy-health class="flex flex-col gap-3"#', $page);
    }

    public function test_each_stall_and_idle_factory_has_a_bar_that_links_to_its_time(): void
    {
        $this->keep(self::statsFile());

        $page = $this->page();
        preg_match('#<article data-economy-team="0".*?</article>#s', $page, $team0);
        preg_match_all('#<div data-lane="(\w+)".*?</div>#s', $team0[0], $lanes, PREG_SET_ORDER);
        $bars = [];
        foreach ($lanes as [$lane, $name]) {
            preg_match_all('#<a href="([^"]+)" data-moment-seek data-frame="(\d+)" title="([^"]+)"[^>]*style="left: ([\d.]+)%; width: ([\d.]+)%#', $lane, $m, PREG_SET_ORDER);
            $bars[$name] = array_map(fn ($b) => [html_entity_decode($b[1]), (int) $b[2], $b[3], (float) $b[4], (float) $b[5]], $m);
        }
        $this->assertSame(['metal', 'energy', 'factory'], array_keys($bars));
        $this->assertSame([], $bars['metal']);
        $this->assertSame([], $bars['factory']);
        // Excess stretches are not drawn.
        $this->assertSame([
            ['/replays/'.self::SF.'?tab=economy&minutes=0.33#replay-map', 600, 'Energy stall from 0:20 to 0:30', 3.333, 1.667],
            ['/replays/'.self::SF.'?tab=economy&minutes=1.33#replay-map', 2400, 'Energy stall from 1:20 to 1:40', 13.333, 3.333],
        ], $bars['energy']);
        $this->assertSame(2, substr_count(preg_match('#<article data-economy-team="1".*?</article>#s', $page, $team1) ? $team1[0] : '', 'title="Idle factory from'));
    }

    public function test_a_team_with_no_factory_or_builder_says_so(): void
    {
        $this->keep(self::statsFile());

        $figures = self::figures($this->page());
        $this->assertSame(['No factory', 'No builders'], [$figures[7]['idle-factory'], $figures[7]['idle-builders']]);
    }

    public function test_figures_the_file_names_as_missing_are_not_recorded_and_draw_no_stall_lanes(): void
    {
        $this->keep(self::statsFile(teamNumbers: false));

        $page = $this->page();
        $figures = self::figures($page);
        foreach (['stall-metal', 'stall-energy', 'excess-metal', 'excess-energy'] as $key) {
            $this->assertSame('Not recorded', $figures[1][$key], $key);
        }
        $this->assertSame('1:00 (20% of factory time)', $figures[1]['idle-factory']);
        $this->assertStringNotContainsString('data-lane="energy"', $page);
        $this->assertStringContainsString('data-lane="factory"', $page);
    }

    public function test_a_file_with_no_economy_part_shows_no_block(): void
    {
        $this->keep(self::statsFile(5, economy: false));

        $this->get('/replays/'.self::SF.'?tab=economy')->assertOk()
            ->assertDontSee('data-economy-health', false)
            ->assertDontSee('Stalls, waste and idle factories');
    }

    public function test_an_economy_part_that_does_not_hold_together_is_refused(): void
    {
        $bad = function (callable $change): string {
            $file = self::statsFile();
            $change($file);
            $read = MatchStats::read(gzencode(json_encode($file)));
            $this->assertIsString($read);

            return $read;
        };
        $this->assertInstanceOf(MatchStats::class, MatchStats::read(gzencode(json_encode(self::statsFile(teamNumbers: false)))));
        $this->assertSame('economyRules.builderStep is not a whole number above 0.', $bad(function (&$f) {
            unset($f['economyRules']);
        }));
        $this->assertSame('economy.factoryFrames is not a whole number from 0 up for each team.', $bad(function (&$f) {
            array_pop($f['economy']['factoryFrames']);
        }));
        $this->assertSame('economy has only some of stallFrames, excess and excessFrames.', $bad(function (&$f) {
            unset($f['economy']['excess']);
        }));
        $this->assertSame('economy.idleBuilders has 120 samples where the frames give 121.', $bad(function (&$f) {
            array_pop($f['economy']['idleBuilders'][1]);
        }));
        $this->assertSame('economy.stretches.team 3 is not one of economy.teams.', $bad(function (&$f) {
            $f['economy']['stretches']['team'][0] = 3;
        }));
        $this->assertSame('economy.stretches.kind 5 is not a kind from 0 to 4.', $bad(function (&$f) {
            $f['economy']['stretches']['kind'][0] = 5;
        }));
        $this->assertSame('economy.stretches row 0 does not end after it starts.', $bad(function (&$f) {
            $f['economy']['stretches']['end'][0] = 600;
        }));
        $this->assertSame("economy.stretches's columns are not all the same length.", $bad(function (&$f) {
            $f['economy']['stretches']['amount'][] = 1;
        }));
    }
}
