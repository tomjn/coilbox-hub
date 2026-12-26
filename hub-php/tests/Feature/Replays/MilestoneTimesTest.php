<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\AnalysisFacts;
use App\Domain\Replays\AnalysisLog;
use App\Domain\Replays\LobbyServers;
use App\Domain\Replays\MapTotals;
use App\Domain\Replays\MilestoneTimes;
use App\Domain\Replays\Players;
use App\Domain\Replays\ReplayAnalyses;
use App\Domain\Replays\ReplayListing;
use App\Domain\Replays\ReplayModeration;
use App\Domain\Replays\ReplayPage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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
            'app.url' => 'https://hub.test',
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

    /** @param list<array<string, mixed>> $extra more log lines, such as `resource_transfer` lines from logger version 9 */
    private function analyse(int $version = 6, array $extra = []): void
    {
        $events = file_get_contents(base_path('tests/Fixtures/replays/sf-tumult.events.jsonl'));
        if ($extra !== []) {
            $events = rtrim($events, "\n")."\n".implode("\n", array_map('json_encode', $extra))."\n";
        }
        $id = DB::table('replay_analysis_submission')->insertGetId([
            'game_id' => self::SF, 'user_id' => self::USER, 'logger_version' => $version, 'sha256' => hash('sha256', $events),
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
        $page = $this->get('/map/tumult?ms_area=99&ms_size=nonsense')->assertOk()->assertSee('From 1 analysed of 2 replays.')->getContent();
        $this->assertStringNotContainsString('No data', strstr($page, 'When milestones are reached'));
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

    /**
     * The second match analysed too: its human team picked Rebels, plays in a
     * 2 v 1 and first finished the factory at 0:40.
     */
    private function secondAnalysed(): void
    {
        $this->second();
        // Its own run, so its analysis outlives the first match's removal.
        $run = (array) DB::table('replay_analysis_submission')->where('game_id', self::SF)->first();
        unset($run['id']);
        $run = DB::table('replay_analysis_submission')->insertGetId(['game_id' => self::SECOND] + $run);
        DB::table('replay_analysis')->insert(['game_id' => self::SECOND, 'submission_id' => $run] + (array) DB::table('replay_analysis')->where('game_id', self::SF)->first());
        MilestoneTimes::refresh(self::SECOND);
        DB::table('replay_unit_first')->where('game_id', self::SECOND)->where('unit_name', 'unit48')->update(['seconds' => 40]);
        DB::table('replay_player')->where('game_id', self::SECOND)->where('kind', 'player')->update(['faction' => 'Rebels']);
        DB::table('replay_player')->insert(['game_id' => self::SECOND, 'kind' => 'ai', 'number' => 99, 'name' => 'Extra AI', 'team' => 1, 'ally_team' => 1]);
        // The seats changed, so the map's team sizes count the match again.
        MapTotals::refresh(self::SECOND);
    }

    public function test_times_from_two_teams_are_added_up_and_narrowed(): void
    {
        $this->listed();
        $this->catalogue();
        $this->analyse();
        $this->secondAnalysed();

        $this->assertSame('32 | 28-36 | 2 of 2', $this->rows()['First factory']);
        $this->assertSame('none | 0 of 2', $this->rows()['First transport']);
        $this->assertSame('24 | 24-24 | 1 of 1', $this->rows(['faction' => 'unknown'])['First factory']);
        $this->assertSame('40 | 40-40 | 1 of 1', $this->rows(['faction' => 'Rebels'])['First factory']);
        $this->assertSame('24 | 24-24 | 1 of 1', $this->rows(['size' => '1 v 1'])['First factory']);
        $this->assertSame('40 | 40-40 | 1 of 1', $this->rows(['size' => '2 v 1'])['First factory']);
        $page = MilestoneTimes::page('Tumult', ['width_elmos' => 7168, 'height_elmos' => 7168], ['size' => '2 v 1']);
        $this->assertSame([1, 1], [$page['listed'], $page['analysed']]);
    }

    public function test_reading_the_file_again_works_out_the_times_again(): void
    {
        $this->listed();
        $this->catalogue();
        $this->analyse();
        DB::table('replay_unit_first')->delete();
        Http::fake(['https://mirror.test/replays/'.self::SF.'.sdfz' => Http::response(self::file('sf-tumult'))]);

        $this->artisan('replays:page-facts', ['game_id' => self::SF])->assertSuccessful();

        $this->assertGreaterThan(0, DB::table('replay_unit_first')->count());
    }

    /** A Legion faction for a catalogue game, which its start unit `legcom` begins. */
    private function legion(string $gameId): void
    {
        $now = '2026-10-01 10:00:00.000000';
        DB::table('game_faction')->insert(['game_id' => $gameId, 'key' => 'legion', 'name' => 'Legion']);
        DB::table('game')->where('id', $gameId)->update(['start_units' => '["legcom"]']);
        DB::table('game_unit')->insert([
            'game_id' => $gameId, 'unit_name' => 'legcom', 'faction_key' => 'legion', 'build_options' => '[]', 'stats' => '{}',
            'facts_digest' => 'legcom', 'morph_targets' => '[]', 'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function recorded(string $gameId, string $faction): void
    {
        DB::table('replay_player')->where('game_id', $gameId)->where('kind', 'player')->update(['faction' => $faction]);
    }

    public function test_a_faction_recorded_two_ways_is_one_choice(): void
    {
        $this->listed();
        $this->catalogue();
        $this->legion(self::CATALOGUE_GAME);
        $this->analyse();
        $this->secondAnalysed();
        $this->recorded(self::SF, 'Legion');
        $this->recorded(self::SECOND, 'legcom');

        $page = MilestoneTimes::page('Tumult', ['width_elmos' => 7168, 'height_elmos' => 7168], []);
        $this->assertSame(['legion' => 'Legion'], $page['options']['faction']);
        // The key, and each recorded spelling an older link may carry.
        foreach (['legion', 'Legion', 'legcom'] as $value) {
            $page = MilestoneTimes::page('Tumult', ['width_elmos' => 7168, 'height_elmos' => 7168], ['faction' => $value]);
            $this->assertSame('legion', $page['chosen']['faction'], $value);
            $this->assertSame([2, 2], [$page['listed'], $page['analysed']]);
            $this->assertCount(2, $page['records']['rows']);
            $this->assertSame('32 | 28-36 | 2 of 2', $this->rows(['faction' => $value])['First factory']);
        }
    }

    public function test_two_games_with_one_faction_key_stay_apart(): void
    {
        $this->listed();
        $this->catalogue();
        $this->legion(self::CATALOGUE_GAME);
        $this->analyse();
        $this->secondAnalysed();
        $game = (string) DB::table('replay')->where('game_id', self::SF)->value('game');
        $other = 'cccccccc-0000-4000-8000-000000000002';
        DB::table('game')->insert(['id' => $other, 'shortname' => 'OT', 'display_name' => 'Other'] + (array) DB::table('game')->where('id', self::CATALOGUE_GAME)->first());
        $this->legion($other);
        DB::table('replay')->where('game_id', self::SECOND)->update(['game' => 'Other']);
        $this->recorded(self::SF, 'legcom');
        $this->recorded(self::SECOND, 'Legion');

        $page = MilestoneTimes::page('Tumult', ['width_elmos' => 7168, 'height_elmos' => 7168], []);
        $this->assertEqualsCanonicalizing(
            ['legion@'.$game => 'Legion ('.$game.')', 'legion@Other' => 'Legion (Other)'],
            $page['options']['faction'],
        );
        $page = MilestoneTimes::page('Tumult', ['width_elmos' => 7168, 'height_elmos' => 7168], ['faction' => 'legion@Other']);
        $this->assertSame(1, $page['listed']);
        // A spelling only one of the games can mean still chooses it, and one both can mean chooses neither.
        $page = MilestoneTimes::page('Tumult', ['width_elmos' => 7168, 'height_elmos' => 7168], ['faction' => 'Legion']);
        $this->assertNull($page['chosen']['faction']);
        $this->assertSame(2, $page['listed']);
    }

    public function test_an_analysed_team_that_finished_nothing_named_still_counts(): void
    {
        $this->listed();
        $this->catalogue();
        $this->analyse();
        $this->secondAnalysed();
        DB::table('replay_unit_first')->where('game_id', self::SECOND)->delete();

        $this->assertSame('24 | 24-24 | 1 of 2', $this->rows()['First factory']);
        $this->assertSame(2, MilestoneTimes::page('Tumult', ['width_elmos' => 7168, 'height_elmos' => 7168], [])['analysed']);
    }

    public function test_a_replay_is_timed_against_its_own_release(): void
    {
        $this->listed();
        $this->catalogue();
        $this->analyse();
        $version = (string) DB::table('replay')->where('game_id', self::SF)->value('game_version');
        // The release was reported in full, without the unit that is a factory today.
        DB::table('game_version')->insert(['id' => 50, 'game_id' => self::CATALOGUE_GAME, 'version' => $version, 'first_seen_at' => '2026-10-01 10:00:00.000000', 'last_seen_at' => '2026-10-01 10:00:00.000000', 'reported_in_full' => true]);
        foreach (DB::table('game_unit')->where('game_id', self::CATALOGUE_GAME)->where('unit_name', '!=', 'unit48')->get() as $i => $unit) {
            DB::table('game_unit_revision')->insert([
                'id' => 500 + $i, 'unit_id' => $unit->id, 'version' => $version, 'full_name' => null, 'faction_key' => null,
                'build_options' => $unit->build_options, 'stats' => $unit->stats, 'facts_digest' => 'r'.$i,
                'recorded_at' => '2026-10-01 10:00:00.000000', 'morph_targets' => '[]',
            ]);
        }

        $rows = $this->rows();
        $this->assertArrayNotHasKey('First factory', $rows);
        $this->assertSame('36 | 36-36 | 1 of 1', $rows['First constructor']);
    }

    /** One team's first finishes on the build orders tab, as text, read down its column of the time axis. */
    private function readyList(string $query = '', int $team = 0): string
    {
        $page = $this->get('/replays/'.self::SF.'?tab=builds'.$query)->assertOk()->getContent();
        preg_match_all('~<td[^>]*data-ready-team="'.$team.'"[^>]*>(.*?)</td>~s', $page, $cells);
        $this->assertNotSame([], $cells[1]);

        return trim(preg_replace('/\s+/', ' ', strip_tags(str_replace('<', ' <', implode(' ', $cells[1])))));
    }

    public function test_the_build_orders_tab_shows_when_each_first_finish_was_ready(): void
    {
        $this->listed();
        $this->catalogue();
        $this->analyse();

        $this->assertStringStartsWith(
            '0:24 unit48 First factory 0:36 unit60 First constructor 0:57 unit137 First fighting unit 1:14 unit9 Radar '
            .'1:39 unit33 First economy building 1:59 unit59 7:28 unit12 First defence',
            $this->readyList(),
        );
        $this->get('/replays/'.self::SF.'?tab=builds')
            ->assertSee('>First finished</caption>', false)
            ->assertDontSee('>Orders given</caption>', false)
            ->assertDontSee('need an analysis');
    }

    public function test_a_switch_picks_which_list_the_time_axis_shows_for_every_team(): void
    {
        $this->listed();
        $this->catalogue();
        $this->analyse();
        $base = '/replays/'.self::SF;

        // First finished by default, with a link to the other list. Links work without JavaScript.
        $page = $this->get($base.'?tab=builds')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('~<a href="'.$base.'\?tab=builds"\s+aria-current="true"[^>]*>First finished</a>~', $page);
        $this->assertMatchesRegularExpression('~<a href="'.$base.'\?tab=builds&amp;list=orders"(?!\s+aria-current)[^>]*>Orders given</a>~', $page);
        $this->assertStringContainsString('data-ready-team="0"', $page);

        // Orders given shows the orders and no first finishes.
        $orders = $this->get($base.'?tab=builds&list=orders')->assertOk()
            ->assertSee('>Orders given</caption>', false)
            ->assertDontSee('data-ready-team', false)
            ->assertSee('Ordered cost')
            ->assertSee('Cost by kind of unit')
            ->getContent();
        $this->assertMatchesRegularExpression('~<a href="'.$base.'\?tab=builds&amp;list=orders"\s+aria-current="true"[^>]*>Orders given</a>~', $orders);
        $this->assertStringContainsString('data-order-team="0"', $orders);

        // An unknown list is the default one.
        $this->get($base.'?tab=builds&list=nonsense')->assertOk()->assertSee('>First finished</caption>', false);
    }

    public function test_the_switch_changes_the_list_for_every_team(): void
    {
        $this->listed();
        $this->analyse();
        // The bot's team gets the player's orders and first finishes, so two teams have both lists.
        $orders = DB::table('replay_team')->where('game_id', self::SF)->where('team', 0)->value('build_orders');
        DB::table('replay_team')->where('game_id', self::SF)->where('team', 1)->update(['build_orders' => $orders]);
        foreach (DB::table('replay_unit_first')->where('game_id', self::SF)->where('team', 0)->get() as $row) {
            DB::table('replay_unit_first')->insert(['team' => 1] + (array) $row);
        }
        $count = fn (string $page, string $attribute, int $team) => preg_match_all('~<td[^>]*'.$attribute.'="'.$team.'"~', $page);

        $ready = $this->get('/replays/'.self::SF.'?tab=builds')->assertOk()->getContent();
        $orders = $this->get('/replays/'.self::SF.'?tab=builds&list=orders')->assertOk()->getContent();
        foreach ([0, 1] as $team) {
            $this->assertGreaterThan(0, $count($ready, 'data-ready-team', $team));
            $this->assertSame(0, $count($ready, 'data-order-team', $team));
            $this->assertGreaterThan(0, $count($orders, 'data-order-team', $team));
            $this->assertSame(0, $count($orders, 'data-ready-team', $team));
        }
    }

    public function test_a_team_that_did_nothing_still_gets_an_empty_column(): void
    {
        $this->listed();
        $this->analyse();
        $this->assertSame('[]', DB::table('replay_team')->where('game_id', self::SF)->where('team', 1)->value('build_orders'));
        $this->assertSame(0, DB::table('replay_unit_first')->where('game_id', self::SF)->where('team', 1)->count());

        $page = $this->get('/replays/'.self::SF.'?tab=builds')->assertOk()->assertSee('Nothing finished.')->getContent();
        $this->assertSame(2, preg_match_all('~<th scope="col" class="[^"]*snap-start~', $page));
        // Two teams share a phone's width, so neither column has a minimum width below `sm`.
        $this->assertSame(2, preg_match_all('~<th scope="col" class="sm:min-w-44 snap-start~', $page));
        $this->assertStringNotContainsString('Where the teams do not fit', $page);
        $this->get('/replays/'.self::SF.'?tab=builds&list=orders')->assertOk()->assertSee('No orders.');
    }

    public function test_an_analysis_that_finished_nothing_shows_the_orders_with_no_switch(): void
    {
        $this->listed();
        $this->analyse();
        DB::table('replay_unit_first')->where('game_id', self::SF)->delete();

        $this->get('/replays/'.self::SF.'?tab=builds')->assertOk()
            ->assertSee("The replay's analysis has no ready times.")
            ->assertSee('>Opening</caption>', false)
            ->assertDontSee('>First finished</a>', false)
            ->assertDontSee('list=orders', false)
            ->assertDontSee('data-ready-team', false);
    }

    public function test_the_switch_keeps_a_custom_minute_exactly(): void
    {
        $this->listed();
        $this->analyse();

        $this->get('/replays/'.self::SF.'?tab=builds&minutes=1.2345')->assertOk()
            ->assertSee('href="/replays/'.self::SF.'?tab=builds&amp;minutes=1.2345&amp;list=orders"', false);
    }

    public function test_the_list_and_the_opening_length_keep_each_other(): void
    {
        $this->listed();
        $this->catalogue();
        $this->analyse();
        $base = '/replays/'.self::SF;

        // The switch keeps the opening length.
        $page = $this->get($base.'?tab=builds&minutes=5')->assertOk()->getContent();
        $this->assertStringContainsString('href="'.$base.'?tab=builds&amp;minutes=5&amp;list=orders"', $page);

        // The opening length's links and form keep the list.
        $page = $this->get($base.'?tab=builds&list=orders')->assertOk()
            ->assertSee('>Orders given</caption>', false)
            ->getContent();
        $this->assertStringContainsString('href="'.$base.'?tab=builds&amp;minutes=5&amp;list=orders"', $page);
        $this->assertStringContainsString('<input type="hidden" name="list" value="orders">', $page);
        $this->get($base.'?tab=builds&list=orders&minutes=1')->assertOk()
            ->assertSee('>Orders given, first 1 min</caption>', false)
            ->assertSee('All orders');
    }

    public function test_the_opening_cut_applies_to_ready_times_too(): void
    {
        $this->listed();
        $this->catalogue();
        $this->analyse();

        // Up to 0:57 exactly, which is still inside.
        $this->assertSame('0:24 unit48 First factory 0:36 unit60 First constructor 0:57 unit137 First fighting unit', $this->readyList('&minutes=0.95'));
        $this->get('/replays/'.self::SF.'?tab=builds&minutes=0.1')->assertOk()->assertSee('Nothing finished yet.');
    }

    public function test_a_team_with_no_orders_still_shows_what_it_finished(): void
    {
        $this->listed();
        $this->analyse();
        DB::table('replay_team')->where('game_id', self::SF)->where('team', 0)->update(['build_orders' => '[]']);

        // With no catalogue there are no milestones to mark.
        $this->assertStringStartsWith('0:24 unit48 0:36 unit60', $this->readyList());
    }

    public function test_a_replay_with_no_analysis_shows_orders_and_says_ready_times_need_one(): void
    {
        $this->listed();

        $this->get('/replays/'.self::SF.'?tab=builds')->assertOk()
            ->assertSee('Ready times need an analysis of this replay.')
            ->assertSeeInOrder(['>Opening</caption>', 'Ordered cost'], false)
            ->assertDontSee('First finished')
            ->assertDontSee('data-ready-team', false);
    }

    public function test_an_analysis_kept_before_ready_times_says_they_are_not_worked_out(): void
    {
        $this->listed();
        $this->analyse();
        $facts = json_decode(DB::table('replay_analysis')->value('facts'), true);
        unset($facts['firsts']);
        DB::table('replay_analysis')->update(['facts' => json_encode($facts)]);

        $this->get('/replays/'.self::SF.'?tab=builds')->assertOk()
            ->assertSee('Ready times have not been worked out for this replay yet.')
            ->assertDontSee('need an analysis')
            ->assertDontSee('First finished');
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

        // A second run finds nothing changed, so the figures keep their time.
        $before = DB::table('replay_figures_time')->where('kind', MilestoneTimes::KIND)->value('worked_out_at');
        $this->travel(1)->hours();
        $this->artisan('replays:milestone-times')->expectsOutput(self::SF)->assertOk();
        $this->assertSame($before, DB::table('replay_figures_time')->where('kind', MilestoneTimes::KIND)->value('worked_out_at'));
    }

    /** Both matches' human seat is account 7 on a server with player pages. */
    private function accounts(): void
    {
        $this->assertNull(LobbyServers::create('Main', 'lobby.test', 8200, self::MODERATOR));
        $this->assertNull(LobbyServers::setSlug((int) DB::table('lobby_server')->value('id'), 'main'));
        DB::table('replay')->update(['lobby_host' => 'lobby.test', 'lobby_port' => 8200]);
        DB::table('replay_player')->where('kind', 'player')->update(['account_id' => 7]);
        foreach ([self::SF, self::SECOND] as $id) {
            Players::refresh($id);
        }
    }

    /**
     * The records of one milestone, as "time name replay helped" lines.
     *
     * @return list<string>
     */
    private function records(string $milestone, array $filters = []): array
    {
        $page = MilestoneTimes::page('Tumult', ['width_elmos' => 7168, 'height_elmos' => 7168], ['milestone' => $milestone] + $filters);

        return array_map(fn ($r) => "{$r['seconds']} {$r['name']} ".($r['game_id'] === self::SF ? 'first' : 'second').($r['href'] === null ? '' : " {$r['href']}").($r['helped'] ? ' helped' : ''), $page['records']['rows'] ?? []);
    }

    public function test_records_list_each_player_once_with_their_fastest_replay(): void
    {
        $this->listed();
        $this->catalogue();
        $this->analyse();
        $this->secondAnalysed();

        // With no account, a player is told apart only within one replay.
        $this->assertSame(['24 Player first', '40 Player second'], $this->records('factory'));

        $this->accounts();
        $this->assertSame(['24 Player first /players/main/7'], $this->records('factory'));
        // Narrowed to the second match's team size, its time is the fastest.
        $this->assertSame(['40 Player second /players/main/7'], $this->records('factory', ['size' => '2 v 1']));

        $this->get('/map/tumult?ms_for=factory')->assertOk()
            ->assertSeeInOrder(['Fastest players', 'First factory', '0:24', 'href="/players/main/7"', 'href="/replays/'.self::SF.'"'], false);
        $this->assertSame(1, substr_count($this->get('/map/tumult?ms_for=factory')->getContent(), 'data-record'));
    }

    public function test_removing_a_records_replay_moves_the_player_to_their_next_fastest(): void
    {
        $this->listed();
        $this->catalogue();
        $this->analyse();
        $this->secondAnalysed();
        $this->accounts();
        $this->assertSame(['24 Player first /players/main/7'], $this->records('factory'));

        $this->assertTrue(ReplayModeration::remove(self::SF, array_key_first(ReplayModeration::REASONS), self::USER));
        $this->assertSame(['40 Player second /players/main/7'], $this->records('factory'));

    }

    public function test_removing_a_players_only_record_takes_them_off_the_list(): void
    {
        $this->listed();
        $this->catalogue();
        $this->analyse();
        $this->secondAnalysed();
        $this->accounts();
        // The second match was another player's.
        DB::table('replay_player')->where('game_id', self::SECOND)->where('kind', 'player')->update(['account_id' => 8, 'name' => 'Other']);
        Players::refresh(self::SECOND);
        $this->assertSame(['24 Player first /players/main/7', '40 Other second /players/main/8'], $this->records('factory'));

        $this->assertTrue(ReplayModeration::remove(self::SF, array_key_first(ReplayModeration::REASONS), self::USER));
        $this->assertSame(['40 Other second /players/main/8'], $this->records('factory'));
    }

    public function test_owners_milestones_of_two_games_keep_their_own_records(): void
    {
        $this->listed();
        $this->catalogue();
        $this->analyse();
        $this->secondAnalysed();
        // The second match is another game, whose owner also calls unit9 "Radar".
        $other = 'cccccccc-0000-4000-8000-000000000002';
        DB::table('game')->insert(['id' => $other, 'shortname' => 'OG', 'display_name' => 'Other game'] + (array) DB::table('game')->where('id', self::CATALOGUE_GAME)->first());
        foreach (DB::table('game_unit')->where('game_id', self::CATALOGUE_GAME)->get() as $unit) {
            DB::table('game_unit')->insert(['id' => $unit->id + 50, 'game_id' => $other] + (array) $unit);
        }
        $pick = (array) DB::table('game_milestone_unit')->where('game_id', self::CATALOGUE_GAME)->first();
        unset($pick['id']);
        DB::table('game_milestone_unit')->insert(['game_id' => $other] + $pick);
        DB::table('replay')->where('game_id', self::SECOND)->update(['game' => 'Other game']);
        DB::table('replay_unit_first')->where('game_id', self::SECOND)->where('unit_name', 'unit9')->update(['seconds' => 60]);
        $game = (string) DB::table('replay')->where('game_id', self::SF)->value('game');

        $options = MilestoneTimes::page('Tumult', ['width_elmos' => 7168, 'height_elmos' => 7168], [])['records']['options'];
        $this->assertSame('Radar ('.$game.')', $options['unit:unit9@'.$game]);
        $this->assertSame('Radar (Other game)', $options['unit:unit9@Other game']);
        $this->assertSame(['74 Player first'], $this->records('unit:unit9@'.$game));
        $this->assertSame(['60 Player second'], $this->records('unit:unit9@Other game'));
    }

    public function test_a_record_given_units_or_resources_first_is_marked_and_can_be_hidden(): void
    {
        $this->listed();
        $this->catalogue();
        $this->analyse();
        $this->secondAnalysed();
        $this->accounts();
        DB::table('replay_unit_first')->where('game_id', self::SECOND)->where('unit_name', 'unit60')->update(['seconds' => 50]);
        // An ally gave the first match's team a unit at 0:30, after its factory and before its constructor.
        $facts = json_decode(DB::table('replay_analysis')->where('game_id', self::SF)->value('facts'), true);
        $facts['given'] = [['team' => 0, 'seconds' => 30]];
        DB::table('replay_analysis')->where('game_id', self::SF)->update(['facts' => json_encode($facts)]);
        MilestoneTimes::refresh(self::SF);

        $this->assertSame(['24 Player first /players/main/7'], $this->records('factory'));
        $this->assertSame(['36 Player first /players/main/7 helped'], $this->records('constructor'));
        // Hidden, the player's fastest time reached alone shows instead.
        $this->assertSame(['50 Player second /players/main/7'], $this->records('constructor', ['alone' => '1']));

        // The second match's statistics show metal received by 0:30, so it may have come from 0:15.
        DB::table('replay_team')->where('game_id', self::SECOND)->where('team', 0)
            ->update(['history' => json_encode(['frame' => [0, 450, 900], 'metal_received' => [0, 0, 25.0], 'energy_received' => [0, 0, 0]])]);
        MilestoneTimes::refresh(self::SECOND);
        $this->assertSame(15, (int) DB::table('replay_team_help')->where('game_id', self::SECOND)->value('seconds'));
        $this->assertSame([], $this->records('constructor', ['alone' => '1']));
        $this->assertSame(['24 Player first /players/main/7'], $this->records('factory', ['alone' => '1']));

        $this->get('/map/tumult?ms_for=constructor')->assertOk()->assertSee('Given units or resources');
        $this->get('/map/tumult?ms_for=constructor&ms_alone=1')->assertOk()
            ->assertSee('Nobody reached this milestone without help in these replays.')
            ->assertSee('name="ms_alone" value="1" checked', false);

        $this->assertTrue(ReplayModeration::remove(self::SF, array_key_first(ReplayModeration::REASONS), self::USER));
        $this->assertSame(0, DB::table('replay_team_help')->where('game_id', self::SF)->count());
    }

    /** Puts the first match's teams on one ally team, so a share between them counts. */
    private function allied(): void
    {
        DB::table('replay_team')->where('game_id', self::SF)->update(['ally_team' => 0]);
    }

    private static function transfer(int $frame, string $resource = 'metal', int $team = 0, int $from = 1): array
    {
        return ['kind' => 'resource_transfer', 'frame' => $frame, 'team' => $team, 'from' => $from, 'resource' => $resource, 'amount' => 25.5];
    }

    public function test_a_version_9_log_marks_a_time_helped_only_when_a_transfer_came_before_it(): void
    {
        $this->listed();
        $this->catalogue();
        $this->allied();
        // Team 0 built its factory at 0:24 and its constructor at 0:36. The share was asked for at 0:37.
        $this->analyse(9, [self::transfer(1110)]);

        $this->assertSame(37, (int) DB::table('replay_team_help')->where('game_id', self::SF)->value('seconds'));
        $this->assertSame(['24 Player first'], $this->records('factory'));
        $this->assertSame(['36 Player first'], $this->records('constructor'));

        // The same share asked for at 0:30 comes after the factory and before the constructor.
        DB::table('replay_analysis')->where('game_id', self::SF)->delete();
        DB::table('replay_analysis_submission')->where('game_id', self::SF)->delete();
        $this->analyse(9, [self::transfer(900, 'energy')]);

        $this->assertSame(['24 Player first'], $this->records('factory'));
        $this->assertSame(['36 Player first helped'], $this->records('constructor'));
    }

    public function test_a_version_9_log_ignores_the_statistics_history_for_resources(): void
    {
        $this->listed();
        $this->catalogue();
        $this->allied();
        DB::table('replay_team')->where('game_id', self::SF)->where('team', 0)
            ->update(['history' => json_encode(['frame' => [0, 450, 900], 'metal_received' => [0, 0, 25.0], 'energy_received' => [0, 0, 0]])]);
        // The statistics show metal received, but the log, which writes every gift, has no transfer.
        $this->analyse(9);

        $this->assertSame(0, DB::table('replay_team_help')->where('game_id', self::SF)->count());
        $this->assertSame(['36 Player first'], $this->records('constructor'));
    }

    public function test_a_log_from_before_version_9_still_uses_the_statistics_history(): void
    {
        $this->listed();
        $this->catalogue();
        $this->allied();
        $this->analyse(8);
        DB::table('replay_team')->where('game_id', self::SF)->where('team', 0)
            ->update(['history' => json_encode(['frame' => [0, 450, 900], 'metal_received' => [0, 0, 25.0], 'energy_received' => [0, 0, 0]])]);
        MilestoneTimes::refresh(self::SF);

        // The first total above nothing is at 0:30, so the gift may have come from 0:15.
        $this->assertSame(15, (int) DB::table('replay_team_help')->where('game_id', self::SF)->value('seconds'));
        $this->assertSame(['24 Player first helped'], $this->records('factory'));
        $this->assertSame(['36 Player first helped'], $this->records('constructor'));
    }

    public function test_the_analysis_keeps_when_an_ally_first_sent_each_team_resources(): void
    {
        $teams = [
            (object) ['team' => 0, 'ally_team' => 0, 'history' => null],
            (object) ['team' => 1, 'ally_team' => 0, 'history' => null],
            (object) ['team' => 2, 'ally_team' => 1, 'history' => null],
        ];
        $lines = [
            ['kind' => 'game_start', 'frame' => 0],
            // An enemy team's share, a share to oneself, an empty share and an unknown resource are not help.
            self::transfer(30, 'metal', 1, 2),
            self::transfer(60, 'metal', 0, 0),
            ['amount' => 0] + self::transfer(90),
            ['resource' => 'unobtainium'] + self::transfer(120),
            self::transfer(600, 'energy'),
            self::transfer(300, 'metal'),
            self::transfer(450, 'metal', 1, 0),
        ];
        $log = AnalysisLog::parse(implode("\n", array_map('json_encode', $lines)));

        $facts = AnalysisFacts::of($log, (object) ['game' => null, 'summary' => null], $teams);

        $this->assertSame([['team' => 0, 'seconds' => 10], ['team' => 1, 'seconds' => 15]], $facts['transfers']);
    }

    public function test_the_analysis_keeps_when_an_ally_first_gave_each_team_a_unit(): void
    {
        $teams = [
            (object) ['team' => 0, 'ally_team' => 0, 'history' => null],
            (object) ['team' => 1, 'ally_team' => 0, 'history' => null],
            (object) ['team' => 2, 'ally_team' => 1, 'history' => null],
        ];
        $lines = [
            ['kind' => 'game_start', 'frame' => 0],
            // An enemy's gift and a capture are not help.
            ['kind' => 'unit_given', 'frame' => 90, 'unit' => 5, 'def' => 1, 'team' => 1, 'from' => 2],
            ['kind' => 'unit_given', 'frame' => 150, 'unit' => 6, 'def' => 1, 'team' => 0, 'from' => 2, 'captured' => true],
            ['kind' => 'unit_given', 'frame' => 600, 'unit' => 1, 'def' => 1, 'team' => 0, 'from' => 1],
            ['kind' => 'unit_given', 'frame' => 300, 'unit' => 2, 'def' => 1, 'team' => 0, 'from' => 1],
        ];
        $log = AnalysisLog::parse(implode("\n", array_map('json_encode', $lines)));

        $facts = AnalysisFacts::of($log, (object) ['game' => null, 'summary' => null], $teams);

        $this->assertSame([['team' => 0, 'seconds' => 10]], $facts['given']);
    }

    public function test_the_command_works_out_facts_kept_before_gifts_were(): void
    {
        $this->listed();
        $this->analyse();
        $facts = json_decode(DB::table('replay_analysis')->value('facts'), true);
        unset($facts['given']);
        DB::table('replay_analysis')->update(['facts' => json_encode($facts)]);

        $this->artisan('replays:milestone-times')->expectsOutput(self::SF.' (facts worked out again)')->assertOk();
        $this->assertSame([], ReplayPage::facts(self::SF)['given']);
    }
}
