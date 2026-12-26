<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\MatchStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ChecksReplays;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * The Economy tab's advantage chart (#915), for the real SplinterFaction
 * replay on Tumult. The stats file is written by hand from Coilbox's
 * `docs/reference/match-stats-format.md`, version 5, with a third side so
 * the shares do not split evenly.
 */
class ReplayAdvantageTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;

    private const LAST_FRAME = 9000;

    private const STEP = 150;

    private const HEIGHT = 140;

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
     * Three sides, with shares that move at every sample and never split
     * evenly. Two key moments: the larger at 3:00 in the second battle, the
     * smaller at 1:00 in no battle.
     *
     * @return array<string, mixed>
     */
    private static function statsFile(int $version = 5, bool $advantage = true, bool $income = true): array
    {
        $file = [
            'statsVersion' => $version, 'gameId' => self::SF, 'loggerVersion' => 9, 'recorderVersion' => 7, 'framesPerSecond' => 30,
            'firstFrame' => 0, 'lastFrame' => self::LAST_FRAME, 'missing' => $income ? [] : ['advantage.metalIncome', 'advantage.energyIncome'],
            'battleRules' => ['margin' => 256, 'presenceFrames' => 150],
            'battles' => [
                'start' => [1800, 5100], 'end' => [2400, 6000], 'minX' => [0, 0], 'minZ' => [0, 0], 'maxX' => [100, 100], 'maxZ' => [100, 100], 'wreckMetal' => [null, null],
                'teams' => ['battle' => [], 'team' => [], 'lost' => [], 'lostMetal' => [], 'lostEnergy' => [], 'damageDealt' => [], 'damageTaken' => [], 'present' => [], 'presentMetal' => [], 'presentEnergy' => []],
                'types' => ['battle' => [], 'team' => [], 'type' => [], 'lost' => [], 'present' => []],
            ],
        ];
        if (! $advantage) {
            return $file;
        }
        $samples = intdiv(self::LAST_FRAME, self::STEP) + 1;
        $shares = function (int $seed) use ($samples): array {
            $out = [[], [], []];
            for ($i = 0; $i < $samples; $i++) {
                $a = 1000 + ($i * $seed * 137) % 6001;
                $b = intdiv(10000 - $a, 3) + 1;
                $out[0][] = $a;
                $out[1][] = $b;
                $out[2][] = 10000 - $a - $b;
            }

            return $out;
        };
        $file['advantageRules'] = ['step' => self::STEP, 'stretch' => 1800, 'moments' => 5, 'minSwing' => 500, 'minArmy' => 2000];
        $file['advantage'] = ['sides' => [0, 1, 2], 'teams' => [[0], [1], [7]], 'army' => $shares(1), 'economy' => $shares(2)];
        if ($income) {
            $file['advantage']['metalIncome'] = $shares(3);
            $file['advantage']['energyIncome'] = $shares(4);
        }
        $file['keyMoments'] = ['frame' => [5400, 1800], 'start' => [4500, 600], 'end' => [6300, 2400], 'side' => [1, 0], 'swing' => [1756, 790], 'battle' => [1, null]];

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

    /** The real Tumult track, so the page has the unit map and its scrubber. */
    private function tracked(): void
    {
        DB::table('replay_track')->insert([
            'game_id' => self::SF, 'format_version' => 1, 'state' => 'listed', 'uploader' => self::USER,
            'sha256' => hash_file('sha256', base_path('tests/Fixtures/replays/sf-tumult.cbtrack')),
            'size' => filesize(base_path('tests/Fixtures/replays/sf-tumult.cbtrack')), 'upload_mirror_id' => 'jj-darkstars',
            'upload_id' => '44444444-4444-4444-8444-444444444444', 'recorder_version' => 5,
            'created_at' => '2026-11-26 09:00:00', 'updated_at' => '2026-11-26 09:00:00',
        ]);
    }

    /**
     * Each side's band from the page's chart, as x => [top, bottom].
     *
     * @return list<array<string, array{0: float, 1: float}>>
     */
    private static function bands(string $page): array
    {
        preg_match_all('#<polygon data-side="\d+" points="([^"]+)"#', $page, $m);

        return array_map(function (string $points) {
            $pairs = array_map(fn ($p) => array_map('floatval', explode(',', $p)), explode(' ', $points));
            $half = intdiv(count($pairs), 2);
            $band = [];
            foreach (array_slice($pairs, 0, $half) as $i => [$x, $top]) {
                $band[(string) $x] = [$top, $pairs[count($pairs) - 1 - $i][1]];
            }

            return $band;
        }, $m[1]);
    }

    public function test_the_bands_fill_the_full_height_at_every_step(): void
    {
        $this->keep(self::statsFile());

        foreach (['army', 'economy', 'metal', 'energy'] as $choice) {
            $bands = self::bands($this->get('/replays/'.self::SF.'?tab=economy&advantage='.$choice)->assertOk()->getContent());
            $this->assertCount(3, $bands, $choice);
            $this->assertCount(intdiv(self::LAST_FRAME, self::STEP) + 1, $bands[0], $choice);
            foreach (array_keys($bands[0]) as $x) {
                $this->assertSame(self::HEIGHT, (int) round(array_sum(array_map(fn ($band) => $band[$x][1] - $band[$x][0], $bands))), "{$choice} at x {$x}");
                // Each band sits on the one before it, from the chart's foot to its top.
                $this->assertEqualsWithDelta(self::HEIGHT, $bands[0][$x][1], 0.001);
                $this->assertEqualsWithDelta($bands[0][$x][0], $bands[1][$x][1], 0.001);
                $this->assertEqualsWithDelta($bands[1][$x][0], $bands[2][$x][1], 0.001);
                $this->assertEqualsWithDelta(0, $bands[2][$x][0], 0.001);
            }
        }
    }

    public function test_the_chart_and_its_marks_hide_until_the_reader_shows_who_won(): void
    {
        $this->keep(self::statsFile());
        $this->tracked();

        $page = $this->get('/replays/'.self::SF.'?tab=economy')->assertOk()->getContent();
        $this->assertStringContainsString('The advantage chart is hidden with the result, because it shows who won at a glance.', $page);
        $this->assertMatchesRegularExpression('#<div data-advantage-chart class="hidden flex-col gap-3 \[body:has\(\#replays-show-results:checked\)_&\]:flex">.*?<polygon#s', $page);
        // The scrubber's ticks and their key hide the same way.
        $this->assertMatchesRegularExpression('#<span data-moment-marks class="[^"]*hidden[^"]*\[body:has\(\#replays-show-results:checked\)_&\]:block"#', $page);
    }

    public function test_key_moments_are_in_time_order_and_link_to_their_battle_or_their_time(): void
    {
        $this->keep(self::statsFile());

        $page = $this->get('/replays/'.self::SF.'?tab=economy')->assertOk()->getContent();
        preg_match_all('#<li data-moment="\d+".*?</li>#s', $page, $m);
        $rows = array_map(fn ($row) => trim(preg_replace('/\s+/', ' ', strip_tags($row))), $m[0]);
        $this->assertSame([
            "1 1:00 Team 1's share of army value rose 7.9 points from 0:20 to 1:20",
            "2 3:00, battle 2 Team 2's share of army value rose 17.6 points from 2:30 to 3:30",
        ], $rows);
        $this->assertMatchesRegularExpression('#<a href="/replays/'.self::SF.'\?tab=economy&amp;advantage=army&amp;minutes=1\#replay-map"\s+data-moment-seek data-frame="1800"#', $page);
        $this->assertStringContainsString('href="/replays/'.self::SF.'?tab=battles&amp;minutes=3#battle-2"', $page);
        // The battle it links to has that anchor.
        $this->get('/replays/'.self::SF.'?tab=battles')->assertSee('id="battle-2"', false);
        // On the chart, a mark at each moment's place along the match.
        $this->assertStringContainsString('style="left: 20%"', $page);
        $this->assertStringContainsString('style="left: 60%"', $page);
    }

    public function test_a_team_the_page_does_not_know_is_numbered_from_1(): void
    {
        $file = self::statsFile();
        $file['advantage']['teams'][0][] = 7;
        $this->keep($file);

        $page = $this->get('/replays/'.self::SF.'?tab=economy')->assertOk()->getContent();
        $this->assertStringContainsString('Team 8', $page);
        $this->assertStringNotContainsString('Team 7', $page);
    }

    public function test_a_share_the_file_names_as_missing_says_why_and_draws_nothing(): void
    {
        $this->keep(self::statsFile(income: false));

        $this->get('/replays/'.self::SF.'?tab=economy&advantage=metal')->assertOk()
            ->assertSee("This replay's track has no team numbers, so each side's share of metal income is not known.", false)
            ->assertDontSee('<polygon', false);
        $this->get('/replays/'.self::SF.'?tab=economy&advantage=economy')->assertOk()->assertSee('<polygon', false);
    }

    public function test_a_file_with_no_advantage_part_shows_no_chart(): void
    {
        $this->keep(self::statsFile(4, advantage: false));

        $this->get('/replays/'.self::SF.'?tab=economy')->assertOk()
            ->assertSee('This replay has not been analysed for advantage yet.')
            ->assertDontSee('data-advantage-chart', false)
            ->assertDontSee('<polygon', false);
    }

    public function test_the_economy_tab_is_offered_with_a_stats_file_and_no_history(): void
    {
        DB::table('replay_team')->where('game_id', self::SF)->update(['history' => null]);
        $this->get('/replays/'.self::SF)->assertOk()->assertDontSee('?tab=economy', false);

        $this->keep(self::statsFile());
        $this->get('/replays/'.self::SF)->assertOk()->assertSee('?tab=economy', false);
        $this->get('/replays/'.self::SF.'?tab=economy')->assertOk()->assertSee('data-advantage', false)->assertDontSee('Match statistics');
    }

    public function test_an_advantage_part_that_does_not_add_up_is_refused(): void
    {
        $bad = function (callable $change): string {
            $file = self::statsFile();
            $change($file);
            $read = MatchStats::read(gzencode(json_encode($file)));
            $this->assertIsString($read);

            return $read;
        };
        $this->assertSame("advantage.army's shares do not add up to 10000 at sample 3.", $bad(function (&$f) {
            $f['advantage']['army'][0][3]++;
        }));
        $this->assertSame('advantage.economy has 60 samples where the frames give 61.', $bad(function (&$f) {
            array_pop($f['advantage']['economy'][1]);
        }));
        $this->assertSame('advantage.teams does not have one entry per side.', $bad(function (&$f) {
            array_pop($f['advantage']['teams']);
        }));
        $this->assertSame('advantageRules.step is not a whole number above 0.', $bad(function (&$f) {
            unset($f['advantageRules']);
        }));
        $this->assertSame('keyMoments.battle 2 is not a row of battles.', $bad(function (&$f) {
            $f['keyMoments']['battle'][1] = 2;
        }));
        $this->assertSame('keyMoments.side 5 is not one of advantage.sides.', $bad(function (&$f) {
            $f['keyMoments']['side'][0] = 5;
        }));
        $this->assertSame("keyMoments's columns are not all the same length.", $bad(function (&$f) {
            $f['keyMoments']['swing'][] = 1;
        }));
    }
}
