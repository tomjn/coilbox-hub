<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\Battles;
use App\Domain\Replays\MatchStats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ChecksReplays;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * The replay page's Battles tab (#914), for the real SplinterFaction replay on
 * Tumult: team 0 against team 1, each its own side. The stats file is written
 * by hand from Coilbox's `docs/reference/match-stats-format.md`, version 4.
 */
class ReplayBattlesTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;
    use SeedsGameCatalogue;

    private const LAST_FRAME = 9000;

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
     * Two battles. The first, from 1:00 to 2:30, team 0 loses 2 tanks and
     * team 1 loses 3 tanks and a tower. The second, from 4:00 to 4:20, team 0
     * loses 600 metal and team 1 loses 100. Team 7 is on no side of the page,
     * and only lost a wreck in the second.
     *
     * @return array<string, mixed>
     */
    private static function statsFile(int $version = 4, bool $battles = true): array
    {
        $file = [
            'statsVersion' => $version, 'gameId' => self::SF, 'loggerVersion' => 9, 'recorderVersion' => 7, 'framesPerSecond' => 30,
            'firstFrame' => 0, 'lastFrame' => self::LAST_FRAME, 'missing' => $battles ? ['battles.wreckMetal'] : ['battles'],
            'unitTypes' => ['name' => ['tank', 'tower', 'scout'], 'class' => ['offence', 'defence', 'intelligence'], 'metal' => [100, 200, 30],
                'energy' => [null, null, null], 'icon' => [null, null, null], 'mobile' => [true, false, true]],
        ];
        if ($battles) {
            $file['battleRules'] = ['damageFrames' => 450, 'cell' => 384, 'quietFrames' => 900, 'minCellDamage' => 2000.0, 'minDeaths' => 2, 'margin' => 256, 'presenceFrames' => 150, 'sampleStep' => 30];
            $file['battles'] = [
                'start' => [1800, 7200], 'end' => [4500, 7800],
                'minX' => [1000, 3000], 'minZ' => [2000, 500], 'maxX' => [1800, 3400], 'maxZ' => [2600, 900],
                'wreckMetal' => [null, null],
                'teams' => [
                    'battle' => [0, 0, 1, 1, 1], 'team' => [0, 1, 0, 1, 7],
                    'lost' => [2, 4, 6, 1, 1], 'lostMetal' => [200, 500, 600, 100, 0], 'lostEnergy' => [0, 0, 0, 0, 0],
                    'damageDealt' => [900, 400, 100, 700, 0], 'damageTaken' => [400, 900, 700, 100, 0],
                    'present' => [5, 6, 6, 3, 1], 'presentMetal' => [500, 700, 600, 230, 0], 'presentEnergy' => [0, 0, 0, 0, 0],
                ],
                'types' => [
                    'battle' => [0, 0, 0, 1, 1, 1, 1], 'team' => [0, 1, 1, 0, 1, 1, 7], 'type' => [0, 0, 1, 0, 0, 2, 2],
                    'lost' => [2, 3, 1, 6, 1, 0, 1], 'present' => [5, 5, 1, 6, 2, 1, 1],
                ],
            ];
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

    /** The text of each battle's card, with tags and runs of space taken out. @return list<string> */
    private static function cards(string $page): array
    {
        preg_match_all('#<li data-battle="\d+".*?</details>#s', $page, $m);

        return array_map(fn ($card) => trim(preg_replace('/\s+/', ' ', strip_tags($card))), $m[0]);
    }

    public function test_the_list_shows_each_battle_in_time_order_with_its_sides_losses(): void
    {
        $this->keep(self::statsFile());

        $page = $this->get('/replays/'.self::SF.'?tab=battles')->assertOk()->getContent();
        $cards = self::cards($page);
        $this->assertCount(2, $cards);
        $this->assertStringStartsWith('Battle 1 at 1:00 Lasted 1:30', $cards[0]);
        $this->assertStringStartsWith('Battle 2 at 4:00 Lasted 0:20', $cards[1]);
        // Side, units lost, value lost, units there.
        $this->assertMatchesRegularExpression('#Team 1 \S.*? 2 200 5 Team 2 \S.*? 4 500 6 Lost less: Team 1 #', $cards[0]);
        $this->assertMatchesRegularExpression('#Team 1 \S.*? 6 600 6 Team 2 \S.*? 1 100 3 Unassigned Team 7 1 0 1 #', $cards[1]);
        // Neither file battle has wreck metal, so neither says what the wrecks were worth.
        $this->assertStringNotContainsString('Wrecks left', $page);
    }

    public function test_each_battle_links_to_the_tab_at_its_minute_with_its_area_for_the_map(): void
    {
        $this->keep(self::statsFile());

        $page = $this->get('/replays/'.self::SF.'?tab=battles')->assertOk()->getContent();
        $this->assertStringContainsString('<a href="/replays/'.self::SF.'?tab=battles&amp;minutes=4#replay-map" data-battle-seek data-frame="7200" data-box="3000,500,3400,900" data-margin="256"', $page);
        $this->assertStringContainsString('?tab=battles&amp;minutes=1#replay-map', $page);
    }

    public function test_only_the_last_battle_hides_who_lost_less_with_the_result(): void
    {
        $this->keep(self::statsFile());

        $cards = self::cards($this->get('/replays/'.self::SF.'?tab=battles')->getContent());
        $this->assertStringNotContainsString('hidden with the result', $cards[0]);
        $this->assertStringContainsString('Who lost less in the last battle is hidden with the result. Show who won Lost less: Team 2', $cards[1]);
    }

    public function test_a_row_opens_to_what_each_side_brought_and_lost_by_unit_type(): void
    {
        $this->keep(self::statsFile());

        $page = $this->get('/replays/'.self::SF.'?tab=battles')->getContent();
        preg_match('#<li data-battle="0".*?</details>#s', $page, $m);
        $this->assertMatchesRegularExpression('#aria-label="Units of Team 2 in battle 1">\s*<li data-type="0" +title="tank".*?>5<.*?>3<.*?<li data-type="1" +title="tower".*?>1<.*?>1<#s', $m[0]);
        // A type with nothing lost shows no loss.
        preg_match('#<li data-battle="1".*?</details>#s', $page, $m);
        $this->assertMatchesRegularExpression('#<li data-type="2" +title="scout".*?data-show="lost"[^>]*hidden#s', $m[0]);
    }

    public function test_a_known_unit_shows_its_catalogue_name_and_buildpic(): void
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

        $page = $this->get('/replays/'.self::SF.'?tab=battles')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#<li data-type="0" +title="Heavy Tank".*?<img src="[^"]*units/tank\.webp"#s', $page);
        $this->assertMatchesRegularExpression('#<li data-type="1" +title="tower"#', $page);
    }

    public function test_a_file_with_no_battles_part_shows_the_tab_with_a_line_saying_so(): void
    {
        $this->keep(self::statsFile(3, battles: false));

        $this->get('/replays/'.self::SF)->assertOk()->assertSee('?tab=battles', false);
        $this->get('/replays/'.self::SF.'?tab=battles')->assertOk()
            ->assertSee('This replay has not been analysed for battles yet.')
            ->assertDontSee('data-battle-seek', false);
    }

    public function test_the_tab_is_offered_only_with_a_stats_file(): void
    {
        $this->get('/replays/'.self::SF)->assertOk()->assertDontSee('?tab=battles', false);
        $this->get('/replays/'.self::SF.'?tab=battles')->assertOk()->assertDontSee('data-battles', false)->assertSee('Headline figures');
    }

    public function test_sides_lose_less_only_when_two_sides_fought_and_lost_different_amounts(): void
    {
        $file = self::statsFile();
        $file['battles']['teams']['lostMetal'] = [300, 300, 600, 100, 0];
        $stats = MatchStats::read(gzencode(json_encode($file)));
        $this->assertInstanceOf(MatchStats::class, $stats);

        $list = (new Battles($stats, [['team' => 0, 'side' => 0, 'name' => 'A', 'colour' => null], ['team' => 1, 'side' => 1, 'name' => 'B', 'colour' => null]]))->list();
        $this->assertNull($list[0]['least']);
        $this->assertSame(1, $list[1]['least']);
        // Team 7 is on no side of the page, so it is not in the running.
        $this->assertSame([0, 1, Battles::NO_SIDE], array_keys($list[1]['sides']));
    }

    public function test_a_battles_part_that_does_not_add_up_is_refused(): void
    {
        $bad = function (callable $change): string {
            $file = self::statsFile();
            $change($file);
            $read = MatchStats::read(gzencode(json_encode($file)));
            $this->assertIsString($read);

            return $read;
        };
        $this->assertSame('battles.wreckMetal holds something other than a whole number or null.', $bad(function (&$f) {
            $f['battles']['wreckMetal'][0] = 'x';
        }));
        $this->assertSame("battles.teams's columns are not all the same length.", $bad(function (&$f) {
            $f['battles']['teams']['lost'][] = 1;
        }));
        $this->assertSame('battles.teams.battle 2 is not a row of battles.', $bad(function (&$f) {
            $f['battles']['teams']['battle'][0] = 2;
        }));
        $this->assertSame('battles.types.type 3 is not a row of unitTypes.', $bad(function (&$f) {
            $f['battles']['types']['type'][0] = 3;
        }));
        $this->assertSame('battles.types is not an object.', $bad(function (&$f) {
            unset($f['battles']['types']);
        }));
    }
}
