<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\Armies;
use App\Domain\Replays\MatchFigures;
use App\Domain\Replays\MatchStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ChecksReplays;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * The replay page's Armies tab (#906), for the real SplinterFaction replay on
 * Tumult: team 0 against team 1, each its own side. The stats file is written
 * by hand from Coilbox's `docs/reference/match-stats-format.md`.
 */
class ReplayArmiesTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;
    use SeedsGameCatalogue;

    private const TYPES = [
        'name' => ['sfcom', 'tank', 'mex', 'lab', 'tower', 'scout', 'gunship', 'sfcom2', 'radar'],
        'class' => ['builder', 'offence', 'economy', 'factory', 'defence', 'intelligence', 'offence', 'builder', 'intelligence'],
        'metal' => [1000, 100, 50, 300, 200, 30, 400, 1100, 60],
        'energy' => [null, null, null, null, null, null, null, null, null],
        'icon' => [null, null, null, null, null, null, null, null, null],
    ];

    /** Version 3's column: the radar and the buildings stay put, the rest move. */
    private const MOBILE = [true, true, false, false, false, true, true, true, false];

    private const CLASSES = ['economy', 'defence', 'offence', 'factory', 'builder', 'intelligence', 'transport', 'unclassified'];

    private const LAST_FRAME = 2400;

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
     * Team 0 starts with a commander, then builds a lab, a metal extractor, a
     * tank, a tower, a gunship and a scout, and gives the tank to team 1 at
     * frame 1500. Team 1's commander is swapped by the game's script for
     * another at frame 10, it builds a metal extractor, the tank it was given
     * dies at 1800, and all it has left dies at 2100. With `$radar`, team 0
     * also builds a radar at frame 1200.
     *
     * @return array<string, mixed>
     */
    private static function statsFile(int $version = 2, bool $radar = false): array
    {
        $rows = ['frame' => [], 'team' => [], 'type' => [], 'why' => [], 'built' => [], 'building' => []];
        $row = function (int $frame, int $team, int $type, int $why, int $built, int $building) use (&$rows) {
            foreach (compact('frame', 'team', 'type', 'why', 'built', 'building') as $column => $cell) {
                $rows[$column][] = $cell;
            }
        };
        $make = function (int $start, int $finish, int $team, int $type) use ($row) {
            $row($start, $team, $type, MatchStats::STARTED, 0, 1);
            $row($finish, $team, $type, MatchStats::FINISHED, 1, -1);
        };
        $make(0, 0, 0, 0);
        $make(0, 0, 1, 0);
        $row(10, 1, 0, MatchStats::REPLACED, -1, 0);
        $make(10, 10, 1, 7);
        $make(100, 200, 0, 3);
        $make(250, 300, 0, 2);
        $make(300, 600, 0, 1);
        $make(400, 500, 0, 4);
        $row(700, 0, 6, MatchStats::STARTED, 0, 1);
        $make(900, 1200, 1, 2);
        $row(1000, 0, 6, MatchStats::FINISHED, 1, -1);
        $make(1100, 1100, 0, 5);
        if ($radar) {
            $make(1200, 1200, 0, 8);
        }
        $row(1500, 0, 1, MatchStats::GIVEN, -1, 0);
        $row(1500, 1, 1, MatchStats::RECEIVED, 1, 0);
        $row(1800, 1, 1, MatchStats::LOST, -1, 0);
        $row(2100, 1, 7, MatchStats::LOST, -1, 0);
        $row(2100, 1, 2, MatchStats::LOST, -1, 0);
        // Sorted by frame, keeping the order of rows on one frame.
        $order = array_keys($rows['frame']);
        usort($order, fn ($a, $b) => [$rows['frame'][$a], $a] <=> [$rows['frame'][$b], $b]);
        $rows = array_map(fn ($column) => array_map(fn ($i) => $column[$i], $order), $rows);

        $samples = intdiv(self::LAST_FRAME, 30) + 1;
        $alive = [];
        $production = [];
        foreach ([0, 1] as $t) {
            for ($i = 0; $i < $samples; $i++) {
                $production[$t][$i] = 0;
                foreach (self::CLASSES as $c => $class) {
                    $alive[$t][$c][$i] ??= 0;
                }
                foreach ($rows['frame'] as $r => $frame) {
                    if ($frame <= $i * 30 && $rows['team'][$r] === $t) {
                        $type = $rows['type'][$r];
                        $c = array_search(self::TYPES['class'][$type], self::CLASSES, true);
                        $alive[$t][$c][$i] += $rows['built'][$r] * self::TYPES['metal'][$type];
                        // Half built, whatever the frame, so the sum is easy to follow.
                        $production[$t][$i] += intdiv($rows['building'][$r] * self::TYPES['metal'][$type], 2);
                    }
                }
            }
        }

        return [
            'statsVersion' => $version, 'gameId' => self::SF, 'loggerVersion' => 6, 'recorderVersion' => 5, 'framesPerSecond' => 30,
            'firstFrame' => 0, 'lastFrame' => self::LAST_FRAME, 'missing' => [],
            'unitTypes' => self::TYPES + ($version >= 3 ? ['mobile' => self::MOBILE] : []), 'composition' => $rows,
            'value' => ['step' => 30, 'classes' => self::CLASSES, 'teams' => [0, 1],
                'alive' => ['metal' => $alive, 'energy' => $alive], 'production' => ['metal' => $production, 'energy' => $production]],
            'kills' => ['frame' => [], 'unit' => [], 'type' => [], 'team' => [], 'killer' => [], 'killerType' => [], 'killerTeam' => [], 'metal' => [], 'energy' => []],
        ];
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
     * Each team's counts at a frame, as a plain running sum over the file's
     * composition: `built`, `building`, and one loss for each `lost` row.
     *
     * @param  array<string, mixed>  $file
     * @return array<int, array<int, array{alive: int, building: int, lost: int}>>
     */
    private static function runningSum(array $file, int $frame): array
    {
        $out = [0 => [], 1 => []];
        $c = $file['composition'];
        foreach ($c['frame'] as $r => $at) {
            if ($at > $frame) {
                continue;
            }
            $tile = $out[$c['team'][$r]][$c['type'][$r]] ?? ['alive' => 0, 'building' => 0, 'lost' => 0];
            $tile['alive'] += $c['built'][$r];
            $tile['building'] += $c['building'][$r];
            $tile['lost'] += $c['why'][$r] === MatchStats::LOST ? 1 : 0;
            $out[$c['team'][$r]][$c['type'][$r]] = $tile;
        }
        foreach ($out as &$tiles) {
            ksort($tiles);
        }

        return $out;
    }

    /**
     * The tiles shown in a team's block on the page, by row of unitTypes, in
     * page order. Hidden tiles are left out.
     *
     * @return array<int, array{alive: int, building: int, lost: int}>
     */
    private static function shown(string $page, int $team): array
    {
        preg_match('#<article data-team="'.$team.'"(.*?)</article>#s', $page, $block);
        preg_match_all('#<li data-type="(\d+)"\s*(hidden)?.*?data-count="alive">(\d+)<.*?data-count="building">(-?\d+)<.*?data-count="lost">(\d+)<#s', $block[1] ?? '', $tiles, PREG_SET_ORDER);
        $out = [];
        foreach ($tiles as [, $type, $hidden, $alive, $building, $lost]) {
            if ($hidden === '') {
                $out[(int) $type] = ['alive' => (int) $alive, 'building' => (int) $building, 'lost' => (int) $lost];
            }
        }

        return $out;
    }

    /** @return list<int> every tile in a team's block, hidden or not, in page order */
    private static function order(string $page, int $team): array
    {
        preg_match('#<article data-team="'.$team.'"(.*?)</article>#s', $page, $block);
        preg_match_all('#<li data-type="(\d+)"#', $block[1] ?? '', $types);

        return array_map('intval', $types[1]);
    }

    public function test_the_tiles_at_a_chosen_minute_are_a_running_sum_of_the_composition(): void
    {
        $file = self::statsFile();
        $this->keep($file);

        foreach (['0.5' => 900, '1' => 1800, '0.25' => 450] as $minutes => $frame) {
            $page = $this->get('/replays/'.self::SF.'?tab=armies&minutes='.$minutes)->assertOk()->getContent();
            $expected = self::runningSum($file, $frame);
            foreach ([0, 1] as $team) {
                $shown = self::shown($page, $team);
                ksort($shown);
                $this->assertSame($expected[$team], $shown, "team {$team} at minute {$minutes}");
            }
        }

        $page = $this->get('/replays/'.self::SF.'?tab=armies&minutes=0.5')->getContent();
        // At 0:15 the gunship is still being built, and the scout is not yet started, so its tile is hidden.
        $this->assertSame(['alive' => 0, 'building' => 1, 'lost' => 0], self::shown($page, 0)[6]);
        $this->assertArrayNotHasKey(5, self::shown($page, 0));
        $this->assertMatchesRegularExpression('#<li data-type="5"\s+hidden#', $page);
        $this->assertStringContainsString('Armies at <span data-armies-time class="tabular-nums">0:30</span>', $page);
        $this->assertStringContainsString('<input type="hidden" name="tab" value="armies">', $page);

        // Every frame of the match agrees with the plain sum.
        $armies = new Armies(MatchFigures::of(self::SF)->stats());
        foreach (range(0, self::LAST_FRAME, 50) as $frame) {
            $tiles = $armies->tiles($frame, [0, 1]);
            ksort($tiles[0]);
            ksort($tiles[1]);
            $this->assertSame(self::runningSum($file, $frame), $tiles, "frame {$frame}");
        }
    }

    public function test_a_unit_given_away_is_in_the_receiver_s_block_from_the_minute_it_was_given(): void
    {
        $this->keep(self::statsFile());

        // Frame 1470 is before the gift, and 1500 is the frame of it.
        $before = $this->get('/replays/'.self::SF.'?tab=armies&minutes=0.817')->getContent();
        $this->assertSame(['alive' => 1, 'building' => 0, 'lost' => 0], self::shown($before, 0)[1]);
        $this->assertArrayNotHasKey(1, self::shown($before, 1));

        $after = $this->get('/replays/'.self::SF.'?tab=armies&minutes=0.8334')->getContent();
        $this->assertSame(['alive' => 0, 'building' => 0, 'lost' => 0], self::shown($after, 0)[1]);
        $this->assertSame(['alive' => 1, 'building' => 0, 'lost' => 0], self::shown($after, 1)[1]);

        // When it dies, it is the receiver's loss.
        $died = $this->get('/replays/'.self::SF.'?tab=armies&minutes=1')->getContent();
        $this->assertSame(['alive' => 0, 'building' => 0, 'lost' => 1], self::shown($died, 1)[1]);
        $this->assertSame(0, self::shown($died, 0)[1]['lost']);
    }

    public function test_tiles_are_ordered_start_unit_factories_economy_defence_then_by_cost(): void
    {
        $this->keep(self::statsFile());
        $page = $this->get('/replays/'.self::SF.'?tab=armies&minutes=0')->getContent();

        // sfcom, lab, mex, tower, then scout, tank and gunship by cost.
        $this->assertSame([0, 3, 2, 4, 5, 1, 6], self::order($page, 0));
        // Both commanders count as the start, the one the script put in after the first.
        $this->assertSame([0, 7, 2, 1], self::order($page, 1));
    }

    public function test_a_version_2_file_keeps_buildings_of_other_classes_among_the_units_that_move(): void
    {
        $this->keep(self::statsFile(2, radar: true));
        $page = $this->get('/replays/'.self::SF.'?tab=armies&minutes=0')->getContent();

        // The file does not say the radar is a building, so it sorts by cost after the cheaper scout.
        $this->assertSame([0, 3, 2, 4, 5, 8, 1, 6], self::order($page, 0));
    }

    public function test_a_version_3_file_shows_its_panels_and_puts_other_buildings_before_the_units_that_move(): void
    {
        $file = self::statsFile(3, radar: true);
        $this->keep($file);

        $summary = $this->get('/replays/'.self::SF)->assertOk()->getContent();
        $this->assertStringContainsString('?tab=armies', $summary);
        $this->assertStringContainsString('data-stats-time', $summary);
        $this->assertStringContainsString('data-side-bars-time', $summary);

        $page = $this->get('/replays/'.self::SF.'?tab=armies&minutes=0')->assertOk()->getContent();
        // sfcom, lab, mex, tower, the radar as another building, then scout, tank and gunship by cost.
        $this->assertSame([0, 3, 2, 4, 8, 5, 1, 6], self::order($page, 0));
        $this->assertSame([0, 7, 2, 1], self::order($page, 1));
        $this->assertSame(self::MOBILE, MatchFigures::of(self::SF)->stats()->unitTypes()['mobile']);

        // The counts are the same running sum as for an older file.
        $later = $this->get('/replays/'.self::SF.'?tab=armies&minutes=1')->getContent();
        $shown = self::shown($later, 0);
        ksort($shown);
        $this->assertSame(self::runningSum($file, 1800)[0], $shown);
    }

    public function test_the_bar_splits_value_by_class_with_production_on_its_own(): void
    {
        $file = self::statsFile();
        $this->keep($file);
        $figures = MatchFigures::of(self::SF);
        $bars = (new Armies($figures->stats()))->bars($figures, 900, [0, 1]);

        // At frame 900 team 0 has a lab, a mex, a tank and a tower, a commander, and half a gunship.
        $this->assertSame(['army' => 300, 'economy' => 50, 'other' => 1300, 'production' => 200], $bars[0]);
        $page = $this->get('/replays/'.self::SF.'?tab=armies&minutes=0.5')->getContent();
        $this->assertMatchesRegularExpression('#<article data-team="0".*?Value <span data-total[^>]*>1,850</span>#s', $page);
        $this->assertMatchesRegularExpression('#<article data-team="0".*?<dd data-amount="production"[^>]*>200</dd>#s', $page);
    }

    public function test_a_known_unit_shows_its_catalogue_name_and_buildpic_and_an_unknown_one_its_file_name(): void
    {
        $this->keep(self::statsFile());
        $game = DB::table('replay')->where('game_id', self::SF)->value('game');
        DB::table('game')->insert($this->gameRow('dddddddd-0000-4000-8000-000000000002', 'SF', ['display_name' => $game]));
        $now = '2026-10-01 10:00:00.000000';
        DB::table('game_unit')->insert([
            'game_id' => 'dddddddd-0000-4000-8000-000000000002', 'unit_name' => 'tank', 'full_name' => 'Heavy Tank', 'build_options' => '[]', 'stats' => '{}',
            'facts_digest' => 'd', 'morph_targets' => '[]', 'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('asset')->insert([
            'id' => 'cccccccc-0000-4000-8000-000000000098', 'game' => 'SF', 'unit_name' => 'tank', 'variant' => 'buildpic',
            'source_hash' => 'raw', 'hash' => str_repeat('8', 64), 'encode_profile' => 'webp', 'path' => 'units/tank.webp',
            'origin' => 'extracted', 'tier' => 'static', 'mime' => 'image/webp', 'bytes' => 40, 'width' => 64, 'height' => 64,
            'source_archive' => 'sf', 'seen_at' => $now, 'moderation' => 'approved', 'created_at' => $now, 'updated_at' => $now,
        ]);

        $page = $this->get('/replays/'.self::SF.'?tab=armies&minutes=0.5')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<li data-type="1" +title="Heavy Tank".*?<img src="[^"]*units/tank\.webp"#s', $page);
        $this->assertMatchesRegularExpression('#<li data-type="2" +title="mex"#', $page);
    }

    public function test_the_tab_hides_with_the_result_once_a_side_has_run_out_of_units(): void
    {
        $this->keep(self::statsFile());

        $end = $this->get('/replays/'.self::SF.'?tab=armies')->assertOk()->getContent();
        $this->assertStringContainsString('data-reveal-frame="2100" data-ending="true"', $end);
        $this->assertStringContainsString('At this time the armies show who won', $end);
        $this->assertStringContainsString('data-ending="false"', $this->get('/replays/'.self::SF.'?tab=armies&minutes=1')->getContent());
    }

    public function test_the_tab_is_offered_only_with_a_stats_file_the_hub_can_read(): void
    {
        $this->get('/replays/'.self::SF)->assertOk()->assertDontSee('?tab=armies', false);
        // Asking for it without a file shows the summary.
        $this->get('/replays/'.self::SF.'?tab=armies')->assertOk()->assertDontSee('data-armies', false)->assertSee('Headline figures');

        $this->keep(self::statsFile());
        $this->get('/replays/'.self::SF)->assertOk()->assertSee('?tab=armies', false);
        // Other tabs do not read the file.
        $this->get('/replays/'.self::SF.'?tab=events')->assertOk()->assertDontSee('data-armies', false);
    }

    public function test_a_newer_file_shows_the_tab_from_the_parts_the_hub_knows(): void
    {
        $file = self::statsFile(3, radar: true);
        $this->keep($file);
        $known = $this->get('/replays/'.self::SF.'?tab=armies&minutes=1')->getContent();
        DB::table('replay_stats')->delete();

        $newer = $file;
        $newer['statsVersion'] = MatchStats::VERSION + 1;
        $newer['futurePart'] = ['label' => ['an-unknown-part']];
        $newer['unitTypes']['extra'] = array_fill(0, count($newer['unitTypes']['name']), 'an-unknown-column');
        $this->keep($newer);

        $this->get('/replays/'.self::SF)->assertOk()->assertSee('?tab=armies', false);
        $page = $this->get('/replays/'.self::SF.'?tab=armies&minutes=1')->assertOk()->assertSee('data-armies', false)->getContent();
        $this->assertSame(self::order($known, 0), self::order($page, 0));
        $this->assertSame(self::shown($known, 0), self::shown($page, 0));
        $this->assertStringNotContainsString('an-unknown-part', $page);
        $this->assertStringNotContainsString('an-unknown-column', $page);
    }
}
