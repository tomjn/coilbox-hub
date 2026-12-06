<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\MatchStats;
use App\Domain\Replays\SideBars;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ChecksReplays;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * The Summary tab's side bars (#910), on the real SplinterFaction replay on
 * Tumult with a third team added on a third side, so there are three sides
 * of one team each. The stats file is written by hand.
 */
class ReplaySideBarsTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;

    private const LAST_FRAME = 2400;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
        $this->replayMirror();
        Queue::fake();
        $this->uploaded(self::SF, 'sf-tumult', self::summary('sf-tumult'), 'Player');
        $this->check(self::SF);
        DB::table('replay_team')->insert(['game_id' => self::SF, 'team' => 2, 'ally_team' => 2, 'won' => false, 'colour' => '#22c55e', 'build_orders' => '[]']);
    }

    /**
     * Each team owns a commander worth 1,000 and team t owns offence worth
     * 100 times t + 1 for the whole match. Team 1 starts with a tank too,
     * which team 0 kills at frame 600. No side runs out of units.
     *
     * @return array<string, mixed>
     */
    private static function statsFile(int $version = 2): array
    {
        $types = ['name' => ['sfcom', 'tank'], 'class' => ['builder', 'offence'], 'metal' => [1000, 100], 'energy' => [null, 900], 'icon' => [null, null]];
        $rows = ['frame' => [], 'team' => [], 'type' => [], 'why' => [], 'built' => [], 'building' => []];
        $row = function (int $frame, int $team, int $type, int $why) use (&$rows) {
            [$built, $building] = match ($why) {
                MatchStats::STARTED => [0, 1], MatchStats::FINISHED => [1, -1], MatchStats::LOST => [-1, 0],
            };
            foreach (compact('frame', 'team', 'type', 'why', 'built', 'building') as $column => $cell) {
                $rows[$column][] = $cell;
            }
        };
        foreach ([0, 1, 2] as $team) {
            $row(0, $team, 0, MatchStats::STARTED);
            $row(0, $team, 0, MatchStats::FINISHED);
        }
        $row(0, 1, 1, MatchStats::STARTED);
        $row(0, 1, 1, MatchStats::FINISHED);
        $row(600, 1, 1, MatchStats::LOST);
        $kills = ['frame' => [600], 'unit' => [4], 'type' => [1], 'team' => [1], 'killer' => [99], 'killerType' => [0], 'killerTeam' => [0], 'metal' => [100], 'energy' => [0]];

        $samples = intdiv(self::LAST_FRAME, 30) + 1;
        $classes = ['economy', 'offence', 'builder'];
        $alive = [];
        foreach ([0, 1, 2] as $t) {
            $alive[$t] = [array_fill(0, $samples, 0), array_fill(0, $samples, 100 * ($t + 1)), array_fill(0, $samples, 1000)];
        }
        $production = array_fill(0, 3, array_fill(0, $samples, 0));

        return [
            'statsVersion' => $version, 'gameId' => self::SF, 'loggerVersion' => 6, 'recorderVersion' => 5, 'framesPerSecond' => 30,
            'firstFrame' => 0, 'lastFrame' => self::LAST_FRAME, 'missing' => [],
            'unitTypes' => $types, 'composition' => $rows,
            'value' => ['step' => 30, 'classes' => $classes, 'teams' => [0, 1, 2],
                'alive' => ['metal' => $alive, 'energy' => $alive], 'production' => ['metal' => $production, 'energy' => $production]],
        ] + ($version >= 2 ? ['kills' => $kills] : []);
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

    /** Running metal totals at frames 0, 900 and 1800: team 0 makes 900 a minute, team 1 1,500 and team 2 600. Energy stays 0. */
    private function keepHistory(): void
    {
        foreach ([0 => [0, 300, 900], 1 => [0, 600, 1500], 2 => [0, 0, 600]] as $team => $metal) {
            $history = ['frame' => [0, 900, 1800], 'metal_produced' => $metal, 'energy_produced' => [0, 0, 0]];
            foreach (['damage_dealt', 'damage_received', 'units_produced', 'units_killed'] as $column) {
                $history[$column] = [0, 0, 0];
            }
            DB::table('replay_team')->where('game_id', self::SF)->where('team', $team)->update(['history' => json_encode($history)]);
        }
    }

    /**
     * Each side's amount and bar width in a row on the page, by side.
     *
     * @return array{amounts: array<int, string>, shares: array<int, float>}|null
     */
    private static function row(string $page, string $row): ?array
    {
        if (! preg_match('#<div data-row="'.$row.'"(.*?)</div>#s', $page, $match)) {
            return null;
        }
        preg_match_all('#data-amount="(\d+)"[^>]*>([^<]*)<#', $match[1], $amounts);
        preg_match_all('#data-share="(\d+)" class="h-full" style="width: ([0-9.]+)%#', $match[1], $shares);

        return ['amounts' => array_combine(array_map('intval', $amounts[1]), $amounts[2]), 'shares' => array_combine(array_map('intval', $shares[1]), array_map('floatval', $shares[2]))];
    }

    public function test_each_of_three_sides_takes_its_share_and_the_shares_add_to_the_whole(): void
    {
        $this->keep(self::statsFile());
        $this->keepHistory();
        $page = $this->get('/replays/'.self::SF.'?minutes=1')->assertOk()->getContent();

        $this->assertStringContainsString('Sides at <span data-side-bars-time class="tabular-nums">1:00</span>', $page);
        $this->assertSame(['amounts' => [0 => '1,100', 1 => '1,200', 2 => '1,300'], 'shares' => [0 => 30.56, 1 => 33.33, 2 => 36.11]], self::row($page, 'total'));
        $this->assertSame(['amounts' => [0 => '100', 1 => '200', 2 => '300'], 'shares' => [0 => 16.67, 1 => 33.33, 2 => 50.0]], self::row($page, 'army'));
        $this->assertSame(['amounts' => [0 => '900', 1 => '1,500', 2 => '600'], 'shares' => [0 => 30.0, 1 => 50.0, 2 => 20.0]], self::row($page, 'metal'));
        $this->assertSame(['amounts' => [0 => '100', 1 => '0', 2 => '0'], 'shares' => [0 => 100.0, 1 => 0.0, 2 => 0.0]], self::row($page, 'value_killed'));
        foreach (array_keys(SideBars::ROWS) as $row) {
            $this->assertEqualsWithDelta(in_array($row, ['energy'], true) ? 0 : 100, array_sum(self::row($page, $row)['shares']), 0.0001, $row);
        }
        // Rounding is taken up by the last side, so thirds add to exactly 100.
        $this->assertSame([0 => 33.33, 1 => 33.33, 2 => 33.34], SideBars::shares([0 => 1, 1 => 1, 2 => 1]));
        $this->assertSame(100.0, array_sum(SideBars::shares([0 => 2, 1 => 3, 2 => 7])));
    }

    public function test_a_row_whose_total_is_zero_draws_an_empty_bar(): void
    {
        $this->keep(self::statsFile());
        $this->keepHistory();

        // No side has made any energy.
        $this->assertSame(['amounts' => [0 => '0', 1 => '0', 2 => '0'], 'shares' => [0 => 0.0, 1 => 0.0, 2 => 0.0]], self::row($this->get('/replays/'.self::SF.'?minutes=1')->getContent(), 'energy'));
        // Before the first kill nobody has killed anything.
        $this->assertSame([0 => 0.0, 1 => 0.0, 2 => 0.0], self::row($this->get('/replays/'.self::SF.'?minutes=0.1')->getContent(), 'value_killed')['shares']);
    }

    public function test_production_is_the_amount_made_over_the_minute_before(): void
    {
        $series = [[0, 0], [900, 300], [1800, 900]];
        $this->assertSame(0.0, SideBars::rate($series, 0, 30));
        // Half a minute of history, 300 made, so 600 a minute.
        $this->assertSame(600.0, SideBars::rate($series, 1000, 30));
        $this->assertSame(900.0, SideBars::rate($series, 1800, 30));
        // From frame 2700 the minute before starts at frame 900.
        $this->assertSame(1800.0, SideBars::rate([...$series, [2700, 2100]], 2700, 30));
        $this->assertSame(0.0, SideBars::rate([], 1800, 30));
    }

    public function test_without_a_history_production_is_left_out(): void
    {
        $this->keep(self::statsFile());
        $page = $this->get('/replays/'.self::SF.'?minutes=1')->assertOk()->getContent();

        $this->assertNotNull(self::row($page, 'total'));
        $this->assertNull(self::row($page, 'metal'));
        $this->assertNull(self::row($page, 'energy'));
        $this->assertStringContainsString('This replay has no statistics history, so production is left out.', $page);
        $this->assertStringNotContainsString('data-history=', $page);
    }

    public function test_the_page_holds_the_history_for_the_clock(): void
    {
        $this->keep(self::statsFile());
        $this->keepHistory();
        $page = $this->get('/replays/'.self::SF.'?minutes=1')->getContent();

        preg_match('#data-sides="([^"]*)"\s+data-history="([^"]*)"#', $page, $match);
        $this->assertSame(['0' => 0, '1' => 1, '2' => 2], json_decode(html_entity_decode($match[1]), true));
        $history = json_decode(html_entity_decode($match[2]), true);
        $this->assertSame([[0, 0], [900, 300], [1800, 900]], $history[0]['metal_produced']);
        $this->assertSame(['metal_produced', 'energy_produced'], array_keys($history[2]));
    }

    public function test_a_version_1_file_leaves_value_killed_out(): void
    {
        $this->keep(self::statsFile(1));
        $page = $this->get('/replays/'.self::SF.'?minutes=1')->getContent();

        $this->assertNull(self::row($page, 'value_killed'));
        $this->assertStringContainsString('too old to hold kills', $page);
    }

    public function test_the_bars_hide_with_the_result_at_the_end(): void
    {
        $this->keep(self::statsFile());

        $this->assertMatchesRegularExpression('#data-side-bars [^>]*data-reveal-frame="2400" data-ending="true"#', $this->get('/replays/'.self::SF)->getContent());
        $this->assertMatchesRegularExpression('#data-side-bars [^>]*data-reveal-frame="2400" data-ending="false"#', $this->get('/replays/'.self::SF.'?minutes=1')->getContent());
    }

    public function test_no_stats_file_shows_no_bars(): void
    {
        $this->keepHistory();

        $this->get('/replays/'.self::SF)->assertOk()->assertDontSee('data-side-bars', false)->assertDontSee('side-bars.ts', false);
    }
}
