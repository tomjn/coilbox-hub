<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\MilestoneTimes;
use App\Domain\Replays\ReplayAnalyses;
use App\Domain\Replays\ReplayListing;
use App\Domain\Replays\ReplayModeration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ChecksReplays;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * Milestone times on each map's page (#805), from the real SplinterFaction
 * replay on Tumult and its analysis log, both put through the real checks.
 * The fixture's summary names units `unit48` and so on, so the catalogue here
 * gives those names the facts that make each one a milestone.
 *
 * Team 0 first finishes, read from `sf-tumult.events.jsonl`: unit48 at frame
 * 729 (0:24), unit60 (0:36), unit137 (0:57), unit9 (1:14), unit33 (1:39) and
 * unit12 (7:28).
 */
class MilestoneTimesTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;

    private const SECOND = 'ffffffffffffffffffffffffffffffff';

    private const CATALOGUE_GAME = 'cccccccc-0000-4000-8000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.games_store' => 'mariadb', 'hub.maps_store' => 'mariadb', 'hub.pictures_store' => 'mariadb',
            'hub.mirrors_store' => 'mariadb', 'hub.items_store' => 'mariadb', 'app.url' => 'https://hub.test',
            'hub.mirrors.secret_key' => self::fixtureKeys()['hub_secret_key'], 'hub.mirrors.next_secret_key' => '',
        ]);
        $this->replayMirror();
        Queue::fake();
        $now = '2026-10-01 10:00:00.000000';
        DB::table('map')->insert([
            'id' => 'aaaaaaaa-0000-4000-8000-000000000001', 'map_name' => 'Tumult', 'slug' => 'tumult', 'display_name' => 'Tumult',
            'width_elmos' => 7168, 'height_elmos' => 7168, 'world_height_min' => 0.0, 'world_height_max' => 100.0,
            'appearance' => '{}', 'curated_tags' => '[]', 'source_hash' => 'h', 'source_archive' => 'tumult',
            'catalog_version' => 1, 'facts_digest' => 'd', 'seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('asset_licence')->insert([
            'id' => 'bbbbbbbb-0000-4000-8000-000000000001', 'all_maps' => true, 'checked_at' => $now, 'checked_by' => 'test',
            'redistribute_extracted' => 'allowed', 'redistribute_rendered' => 'allowed', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** The replay's game in the catalogue, with a unit of each kind and an owner's milestone. */
    private function catalogue(): void
    {
        $game = (string) DB::table('replay')->where('game_id', self::SF)->value('game');
        $now = '2026-10-01 10:00:00.000000';
        DB::table('game')->insert([
            'id' => self::CATALOGUE_GAME, 'shortname' => 'SF', 'display_name' => $game, 'description' => null, 'links' => '[]',
            'start_units' => null, 'submitted_by' => null, 'created_at' => $now, 'updated_at' => $now, 'owner_user_id' => null,
            'logo_path' => null, 'logo_hash' => null, 'banner_path' => null, 'banner_hash' => null, 'hidden_at' => null,
            'hidden_by' => null, 'logo_staged_tier' => null, 'banner_staged_tier' => null, 'featured_at' => null,
            'featured_by' => null, 'card_path' => null, 'card_hash' => null, 'card_staged_tier' => null,
            'conquest_factions' => '[]', 'base_game' => null,
        ]);
        $units = [
            'unit48' => ['["unit60"]', '{}'],
            'unit60' => ['["unit48"]', '{"maxVelocity":40}'],
            'unit137' => ['[]', '{"maxVelocity":80,"weapons":[{"range":200}]}'],
            'unit33' => ['[]', '{"energyMake":20}'],
            'unit12' => ['[]', '{"weapons":[{"range":400}]}'],
            'unit9' => ['[]', '{"radarDistance":2000}'],
            'unitT' => ['[]', '{"canFly":true,"transportCapacity":1}'],
        ];
        $i = 0;
        foreach ($units as $name => [$options, $stats]) {
            DB::table('game_unit')->insert([
                'id' => 100 + $i++, 'game_id' => self::CATALOGUE_GAME, 'unit_name' => $name, 'full_name' => null, 'faction_key' => null,
                'build_options' => $options, 'stats' => $stats, 'facts_digest' => 'd'.$name, 'source_version' => '1',
                'removed_at' => null, 'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now, 'snippet' => null, 'morph_targets' => '[]',
            ]);
        }
        DB::table('game_milestone_unit')->insert(['game_id' => self::CATALOGUE_GAME, 'unit_name' => 'unit9', 'label' => 'Radar', 'created_at' => $now, 'updated_at' => $now]);
    }

    private function listed(): void
    {
        $this->uploaded(self::SF, 'sf-tumult', self::summary('sf-tumult'), 'Player');
        $this->check(self::SF);
        $this->assertSame('listed', DB::table('replay')->where('game_id', self::SF)->value('state'));
    }

    private function analyse(): void
    {
        $events = file_get_contents(base_path('tests/Fixtures/replays/sf-tumult.events.jsonl'));
        $id = DB::table('replay_analysis_submission')->insertGetId([
            'game_id' => self::SF, 'user_id' => self::USER, 'logger_version' => 6, 'sha256' => hash('sha256', $events),
            'size' => strlen($events), 'events' => $events, 'state' => 'checking', 'sent_at' => '2026-11-26 10:00:00.000000',
        ]);
        $this->assertSame('kept', ReplayAnalyses::check($id));
    }

    /** Another match on the map, not analysed, its teams starting far from the first's. */
    private function second(): void
    {
        $replay = (array) DB::table('replay')->where('game_id', self::SF)->first();
        DB::table('replay')->insert(['game_id' => self::SECOND, 'state' => 'checking', 'sha256' => str_repeat('e', 64)] + $replay);
        foreach (DB::table('replay_team')->where('game_id', self::SF)->get() as $team) {
            DB::table('replay_team')->insert(['game_id' => self::SECOND, 'start_x' => 3584.0 + $team->team, 'start_z' => 3584.0] + (array) $team);
        }
        foreach (DB::table('replay_player')->where('game_id', self::SF)->get() as $player) {
            DB::table('replay_player')->insert(['game_id' => self::SECOND] + (array) $player);
        }
        $this->assertTrue(ReplayListing::publish(self::SECOND));
    }

    /** @return array<string, string> label => "middle | range | built" */
    private function rows(array $filters = []): array
    {
        $page = MilestoneTimes::page('Tumult', ['width_elmos' => 7168, 'height_elmos' => 7168], $filters);
        $out = [];
        foreach ($page['milestones'] as $m) {
            $out[$m['label']] = $m['spread'] === null ? "none | {$m['built']} of {$m['teams']}"
                : "{$m['spread']['middle']} | {$m['spread']['low']}-{$m['spread']['high']} | {$m['built']} of {$m['teams']}";
        }

        return $out;
    }

    public function test_the_analysis_keeps_each_teams_first_finishes_from_the_log(): void
    {
        $this->listed();
        $this->analyse();

        $firsts = DB::table('replay_unit_first')->where('game_id', self::SF)->where('team', 0)->pluck('seconds', 'unit_name')->all();
        $named = array_intersect_key($firsts, array_flip(['unit48', 'unit60', 'unit137', 'unit9', 'unit33', 'unit59', 'unit12']));
        asort($named);
        $this->assertSame(['unit48' => 24, 'unit60' => 36, 'unit137' => 57, 'unit9' => 74, 'unit33' => 99, 'unit59' => 119, 'unit12' => 448], $named);
        // The commander was placed, not built.
        $this->assertArrayNotHasKey('unit20', $firsts);
    }

    public function test_the_map_page_shows_times_that_match_the_analysis(): void
    {
        $this->listed();
        $this->catalogue();
        $this->analyse();

        $this->assertSame([
            'First factory' => '24 | 24-24 | 1 of 1',
            'First constructor' => '36 | 36-36 | 1 of 1',
            'First fighting unit' => '57 | 57-57 | 1 of 1',
            'First defence' => '448 | 448-448 | 1 of 1',
            'First economy building' => '99 | 99-99 | 1 of 1',
            'First transport' => 'none | 0 of 1',
            'Radar' => '74 | 74-74 | 1 of 1',
        ], $this->rows());

        $this->get('/map/tumult')->assertOk()
            ->assertSeeInOrder(['When milestones are reached', 'First factory', '0:24', '0:24 to 0:24', '100% (1 of 1)'])
            ->assertSeeInOrder(['First defence', '7:28', 'First transport', 'Not built', '0% (0 of 1)', 'Radar', '1:14'])
            ->assertSee('From 1 analysed of 1 replay.');
    }

    public function test_a_start_area_with_no_analysed_replays_says_no_data(): void
    {
        $this->listed();
        $this->catalogue();
        $this->analyse();
        $this->second();

        $page = MilestoneTimes::page('Tumult', ['width_elmos' => 7168, 'height_elmos' => 7168], []);
        $this->assertSame(2, $page['listed']);
        $this->assertSame(1, $page['analysed']);
        $this->assertGreaterThanOrEqual(2, count($page['options']['area']));

        // The second match's area, which only it started in.
        $areas = MilestoneTimes::page('Tumult', ['width_elmos' => 7168, 'height_elmos' => 7168], []);
        $empty = null;
        foreach ($areas['options']['area'] as $area) {
            $narrowed = MilestoneTimes::page('Tumult', ['width_elmos' => 7168, 'height_elmos' => 7168], ['area' => (string) $area]);
            if ($narrowed['listed'] > 0 && $narrowed['analysed'] === 0) {
                $empty = $area;
            }
        }
        $this->assertNotNull($empty);

        $this->get('/map/tumult?ms_area='.$empty)->assertOk()
            ->assertSeeInOrder(['When milestones are reached', 'Start area '.$empty, 'No data'])
            ->assertSee('Clear');
        // A value the form does not offer is not applied.
        $this->get('/map/tumult?ms_area=99&ms_size=nonsense')->assertOk()->assertSee('From 1 analysed of 2 replays.')->assertDontSee('No data');
    }

    public function test_narrowing_by_team_size_and_faction(): void
    {
        $this->listed();
        $this->catalogue();
        $this->analyse();
        $page = MilestoneTimes::page('Tumult', ['width_elmos' => 7168, 'height_elmos' => 7168], []);
        $size = $page['options']['size'][0];

        $this->assertSame('24 | 24-24 | 1 of 1', $this->rows(['size' => $size])['First factory']);
        // The fixture's player picked no faction.
        $this->assertSame(['unknown' => 'Unknown faction'], $page['options']['faction']);
        $this->assertSame('24 | 24-24 | 1 of 1', $this->rows(['faction' => 'unknown'])['First factory']);

        DB::table('replay_player')->where('game_id', self::SF)->where('kind', 'player')->update(['faction' => 'Rebels']);
        $this->assertSame(['Rebels' => 'Rebels'], MilestoneTimes::page('Tumult', ['width_elmos' => 7168, 'height_elmos' => 7168], [])['options']['faction']);
        $this->assertSame('24 | 24-24 | 1 of 1', $this->rows(['faction' => 'Rebels'])['First factory']);
    }

    public function test_the_middle_and_middle_half_of_times(): void
    {
        $this->assertNull(MilestoneTimes::spread([]));
        $this->assertSame(['middle' => 30, 'low' => 30, 'high' => 30], MilestoneTimes::spread([30]));
        $this->assertSame(['middle' => 25, 'low' => 18, 'high' => 33], MilestoneTimes::spread([40, 10, 30, 20]));
        $this->assertSame(['middle' => 30, 'low' => 20, 'high' => 40], MilestoneTimes::spread([50, 10, 30, 20, 40]));
    }

    public function test_removing_the_replay_takes_its_times(): void
    {
        $this->listed();
        $this->analyse();
        $this->assertGreaterThan(0, DB::table('replay_unit_first')->count());

        $this->assertTrue(ReplayModeration::remove(self::SF, array_key_first(ReplayModeration::REASONS), self::USER));
        $this->assertSame(0, DB::table('replay_unit_first')->count());
    }

    public function test_the_command_keeps_times_for_analyses_kept_before_them(): void
    {
        $this->listed();
        $this->analyse();
        $facts = json_decode(DB::table('replay_analysis')->value('facts'), true);
        unset($facts['firsts']);
        DB::table('replay_analysis')->update(['facts' => json_encode($facts)]);
        DB::table('replay_unit_first')->delete();

        $this->artisan('replays:milestone-times --dry-run')->expectsOutput('Would do 1 replay.')->assertOk();
        $this->assertSame(0, DB::table('replay_unit_first')->count());

        $this->artisan('replays:milestone-times')->expectsOutput(self::SF.' (facts worked out again)')->assertOk();
        $this->assertSame(24, (int) DB::table('replay_unit_first')->where('unit_name', 'unit48')->value('seconds'));
        $this->assertArrayHasKey('firsts', json_decode(DB::table('replay_analysis')->value('facts'), true));
    }
}
