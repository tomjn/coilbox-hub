<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\LobbyServers;
use App\Domain\Replays\MapTotals;
use App\Domain\Replays\MilestoneTimes;
use App\Domain\Replays\ReplayAnalyses;
use App\Domain\Replays\ReplayListing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ChecksReplays;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * A player's usual milestone times beside everyone's on the map (#806). The
 * real SplinterFaction replay and its analysis log go through the real checks
 * once. Each match here is its row under another game id, with an analysis
 * copied from it, so team 0 (Alice, account 4001) first finished the factory at
 * 0:24, the constructor at 0:36 and the radar at 1:14. Tests change those times
 * where they need different ones.
 */
class PlayerMilestonesTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;

    private const HOST = 'server4.beyondallreason.info';

    private const CATALOGUE_GAME = 'cccccccc-0000-4000-8000-000000000001';

    private string $game;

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
        $this->travelTo('2026-11-30 12:00:00');
        $this->catalogue();
        $this->uploaded(self::SF, 'sf-tumult', self::summary('sf-tumult'), 'Player');
        $this->check(self::SF);
        $this->assertSame('listed', DB::table('replay')->where('game_id', self::SF)->value('state'));
        $this->game = (string) DB::table('replay')->where('game_id', self::SF)->value('game');
        $this->milestones();
        $this->assertNull(LobbyServers::create('Beyond All Reason', self::HOST, 8200, self::MODERATOR));
        $this->assertNull(LobbyServers::setSlug((int) DB::table('lobby_server')->value('id'), 'bar'));
        $analysis = DB::table('replay_analysis_submission')->insertGetId([
            'game_id' => self::SF, 'user_id' => self::USER, 'logger_version' => 6, 'sha256' => hash('sha256', $events = file_get_contents(base_path('tests/Fixtures/replays/sf-tumult.events.jsonl'))),
            'size' => strlen($events), 'events' => $events, 'state' => 'checking', 'sent_at' => '2026-11-26 10:00:00.000000',
        ]);
        $this->assertSame('kept', ReplayAnalyses::check($analysis));
    }

    private function catalogue(): void
    {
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
    private function milestones(): void
    {
        $now = '2026-10-01 10:00:00.000000';
        DB::table('game')->insert([
            'id' => self::CATALOGUE_GAME, 'shortname' => 'SF', 'display_name' => $this->game, 'description' => null, 'links' => '[]',
            'start_units' => null, 'submitted_by' => null, 'created_at' => $now, 'updated_at' => $now, 'owner_user_id' => null,
            'logo_path' => null, 'logo_hash' => null, 'banner_path' => null, 'banner_hash' => null, 'hidden_at' => null,
            'hidden_by' => null, 'logo_staged_tier' => null, 'banner_staged_tier' => null, 'featured_at' => null,
            'featured_by' => null, 'card_path' => null, 'card_hash' => null, 'card_staged_tier' => null,
            'conquest_factions' => '[]', 'base_game' => null,
        ]);
        $units = [
            'unit48' => ['["unit60"]', '{}'],
            'unit60' => ['["unit48"]', '{"maxVelocity":40}'],
            'unitT' => ['[]', '{"canFly":true,"transportCapacity":1}'],
            'unit9' => ['[]', '{"radarDistance":2000}'],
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

    /**
     * Lists a match of two teams of one. Alice is account 4001 on team 0 and
     * Bob account 4002 on team 1. With `analysed` the match has the first
     * match's analysis, so team 0 has its times, and `factory` changes team
     * 0's first factory time.
     *
     * @param  array{id: int, map?: string, game?: string, analysed?: bool, factory?: int}  $match
     */
    private function match(array $match): string
    {
        $match += ['map' => 'Tumult', 'analysed' => true];
        $gameId = str_pad(dechex($match['id']), 32, '0', STR_PAD_LEFT);
        $replay = (array) DB::table('replay')->where('game_id', self::SF)->first();
        $replay['game'] = $match['game'] ?? $replay['game'];
        DB::table('replay')->insert([
            'game_id' => $gameId, 'state' => 'checking', 'sha256' => hash('sha256', $gameId), 'lobby_host' => self::HOST, 'lobby_port' => 8200,
            'started_at' => '2026-11-24 18:00:00', 'map' => $match['map'], 'duration' => 600, 'winners' => '[0]',
        ] + $replay);
        foreach ([['Alice', 4001], ['Bob', 4002]] as $team => [$name, $account]) {
            DB::table('replay_team')->insert([
                'game_id' => $gameId, 'team' => $team, 'ally_team' => $team, 'won' => $team === 0,
                'start_x' => $team === 0 ? 1000 : 6000, 'start_z' => $team === 0 ? 1000 : 6000, 'build_orders' => '[]',
            ]);
            DB::table('replay_player')->insert([
                'game_id' => $gameId, 'kind' => 'player', 'number' => $team, 'name' => $name, 'account_id' => $account,
                'team' => $team, 'ally_team' => $team, 'faction' => 'Federation', 'won' => $team === 0,
            ]);
        }
        $this->assertTrue(ReplayListing::publish($gameId));
        if ($match['analysed']) {
            DB::table('replay_analysis')->insert(['game_id' => $gameId] + (array) DB::table('replay_analysis')->where('game_id', self::SF)->first());
            MilestoneTimes::refresh($gameId);
            MapTotals::refresh($gameId);
            if (isset($match['factory'])) {
                DB::table('replay_unit_first')->where('game_id', $gameId)->where('team', 0)->where('unit_name', 'unit48')->update(['seconds' => $match['factory']]);
            }
        }

        return $gameId;
    }

    /** Bob's team finished its first factory at this time. */
    private function bobFactory(string $gameId, int $seconds): void
    {
        DB::table('replay_unit_first')->insert(['game_id' => $gameId, 'team' => 1, 'unit_name' => 'unit48', 'seconds' => $seconds]);
    }

    public function test_a_player_with_analysed_replays_sees_their_times_beside_the_maps(): void
    {
        $first = $this->match(['id' => 1]);
        $second = $this->match(['id' => 2, 'factory' => 40]);
        $this->bobFactory($first, 100);
        $this->bobFactory($second, 100);

        // Alice's middle of 24 and 40 is 0:32. Everyone's, with the first replay's team 0 at 24 as well, is the middle of 24, 24, 40, 100 and 100.
        $this->get('/players/bar/4001')->assertOk()
            ->assertSeeInOrder(['Usual milestone times', 'SplinterFaction on Tumult', 'First factory', '0:32', '0:40', 'First constructor', '0:36'])
            ->assertSeeText('From 2 analysed of 2 replays.');
    }

    public function test_a_milestone_the_player_never_built_says_not_built_beside_the_maps_time(): void
    {
        $this->match(['id' => 1]);
        $other = $this->match(['id' => 2]);
        // Bob's team built a transport, Alice's never did.
        DB::table('replay_unit_first')->insert(['game_id' => $other, 'team' => 1, 'unit_name' => 'unitT', 'seconds' => 300]);

        $page = $this->get('/players/bar/4001')->assertOk()->assertSeeInOrder(['First transport', 'Not built', '0 of 2 replays', '5:00'])->getContent();
        $this->assertStringContainsString('Usual milestone times', $page);
    }

    public function test_only_analysed_replays_count_and_the_section_says_how_many(): void
    {
        $this->match(['id' => 1]);
        $this->match(['id' => 2, 'analysed' => false]);
        $this->match(['id' => 3, 'analysed' => false]);

        $this->get('/players/bar/4001')->assertOk()
            ->assertSeeInOrder(['Usual milestone times', 'First factory', '0:24'])
            ->assertSeeText('From 1 analysed of 3 replays.');
    }

    public function test_a_player_with_no_analysed_replays_sees_no_data_and_their_replay_count(): void
    {
        $this->match(['id' => 1, 'analysed' => false]);
        $this->match(['id' => 2, 'analysed' => false]);

        $page = $this->get('/players/bar/4001')->assertOk()
            ->assertSeeInOrder(['Usual milestone times', 'No data', 'None of their 2 replays has an analysis.'])
            ->getContent();
        $this->assertStringNotContainsString('First factory', $page);
        $this->get('/players/bar/4002')->assertOk()->assertSeeText('None of their 2 replays has an analysis.');
    }

    public function test_a_player_with_one_unanalysed_replay_says_so_in_the_singular(): void
    {
        $this->match(['id' => 1, 'analysed' => false]);

        $this->get('/players/bar/4001')->assertOk()->assertSeeText('Their 1 replay has no analysis.');
    }

    public function test_a_map_is_compared_only_with_the_times_of_its_own_replays(): void
    {
        // The first replay, also on Tumult, has its team 0 at 0:24, so everyone's middle there is 0:37.
        $this->match(['id' => 1, 'factory' => 50]);
        $this->match(['id' => 2, 'map' => 'Other', 'factory' => 20]);

        $page = $this->get('/players/bar/4001')->assertOk()
            ->assertSeeInOrder(['SplinterFaction on Other', 'First factory', '0:20', '0:20', 'SplinterFaction on Tumult', 'First factory', '0:50', '0:37'])
            ->getContent();
        $this->assertStringNotContainsString('0:35', $page);
    }

    public function test_only_the_five_most_played_maps_are_shown_and_the_section_says_so(): void
    {
        foreach (['A', 'B', 'C', 'D', 'E', 'F'] as $i => $map) {
            $this->match(['id' => 10 + $i, 'map' => $map]);
        }
        $this->match(['id' => 20, 'map' => 'F']);

        $this->get('/players/bar/4001')->assertOk()
            ->assertSeeInOrder(['SplinterFaction on F', 'on A', 'on B', 'on C', 'on D'])
            ->assertDontSee('SplinterFaction on E')
            ->assertSeeText('The 5 most played of 6 combinations of game and map.');
    }

    public function test_everyones_figures_are_the_ones_on_the_map_page(): void
    {
        $first = $this->match(['id' => 1]);
        $this->match(['id' => 2, 'factory' => 40]);
        $this->bobFactory($first, 100);

        $page = MilestoneTimes::page('Tumult', ['width_elmos' => 7168, 'height_elmos' => 7168], []);
        $this->assertSame(array_column($page['milestones'], null, 'key'), array_column(MilestoneTimes::everyone('Tumult'), null, 'key'));
    }

    public function test_everyones_figures_keep_the_map_pages_order_when_games_differ(): void
    {
        // Another game on the map, first in game id order, with an owner's milestone only it has.
        $now = '2026-10-01 10:00:00.000000';
        DB::table('game')->insert(['id' => 'cccccccc-0000-4000-8000-000000000002', 'display_name' => 'Other Game', 'shortname' => 'OG'] + (array) DB::table('game')->where('id', self::CATALOGUE_GAME)->first());
        DB::table('game_unit')->insert([
            'id' => 200, 'game_id' => 'cccccccc-0000-4000-8000-000000000002', 'unit_name' => 'unitZ', 'full_name' => null, 'faction_key' => null,
            'build_options' => '[]', 'stats' => '{}', 'facts_digest' => 'dZ', 'source_version' => '1',
            'removed_at' => null, 'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now, 'snippet' => null, 'morph_targets' => '[]',
        ]);
        DB::table('game_milestone_unit')->insert(['game_id' => 'cccccccc-0000-4000-8000-000000000002', 'unit_name' => 'unitZ', 'label' => 'Zed', 'created_at' => $now, 'updated_at' => $now]);
        $this->match(['id' => 1, 'game' => 'Other Game']);
        $this->match(['id' => 2]);

        $page = MilestoneTimes::page('Tumult', ['width_elmos' => 7168, 'height_elmos' => 7168], []);
        $this->assertSame('Zed', end($page['milestones'])['label']);
        $this->assertSame($page['milestones'], array_values(MilestoneTimes::everyone('Tumult')));
    }

    public function test_the_note_says_a_players_time_is_their_teams(): void
    {
        $this->match(['id' => 1]);

        $this->get('/players/bar/4001')->assertOk()
            ->assertSeeText("A player's time is their team's time, so teammates share it.");
    }
}
