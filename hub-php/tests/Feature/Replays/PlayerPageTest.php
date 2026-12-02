<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\LobbyServers;
use App\Domain\Replays\PlayerClaims;
use App\Domain\Replays\PlayerPage;
use App\Domain\Replays\Players;
use App\Domain\Replays\ReplayListing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ChecksReplays;
use Tests\Concerns\SeedsRecordedFactions;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * A player's page and the lookup address (#793). The real SplinterFaction
 * replay is put through the real check once, and each match here is its row
 * under another game id, with the seats and teams the test needs, listed the
 * real way.
 */
class PlayerPageTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;
    use SeedsRecordedFactions;

    private const HOST = 'server4.beyondallreason.info';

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
    }

    /** The catalogue's Tumult, 7168 elmos square, with a licence to show it. */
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

    private function server(?string $slug = 'bar'): int
    {
        $this->assertNull(LobbyServers::create('Beyond All Reason', self::HOST, 8200, self::MODERATOR));
        $id = (int) DB::table('lobby_server')->value('id');
        if ($slug !== null) {
            $this->assertNull(LobbyServers::setSlug($id, $slug));
        }

        return $id;
    }

    /**
     * Lists a match of two teams of one. The first seat is account 4001 on
     * team 0, the second account 4002 on team 1.
     *
     * @param  array{id: int, seats?: list<array{0: string, 1: int, 2: int, 3?: ?int}>, host?: string, at?: string, name?: string, game?: string, map?: string, duration?: int, winner?: ?int, faction?: ?string, start?: ?array{0: int, 1: int}}  $match
     */
    private function match(array $match): string
    {
        $match += ['at' => '2026-11-24 18:00:00', 'name' => 'Alice', 'game' => 'SplinterFaction', 'map' => 'Tumult',
            'duration' => 600, 'winner' => 0, 'faction' => 'Federation', 'start' => [1000, 1000], 'host' => self::HOST];
        $gameId = str_pad(dechex($match['id']), 32, '0', STR_PAD_LEFT);
        $replay = (array) DB::table('replay')->where('game_id', self::SF)->first();
        DB::table('replay')->insert([
            'game_id' => $gameId, 'state' => 'checking', 'sha256' => hash('sha256', $gameId), 'lobby_host' => $match['host'], 'lobby_port' => 8200,
            'started_at' => $match['at'], 'game' => $match['game'], 'map' => $match['map'], 'duration' => $match['duration'],
            'winners' => json_encode($match['winner'] === null ? [] : [$match['winner']]),
        ] + $replay);
        // Each seat is a name, an account number, the team it plays on and, unless it is the same number, its ally team. Only the first seat takes the faction and start.
        $seats = $match['seats'] ?? [[$match['name'], 4001, 0], ['Bob', 4002, 1]];
        foreach ($seats as $number => $seat) {
            [$name, $account, $team] = $seat;
            $ally = array_key_exists(3, $seat) ? $seat[3] : $team;
            $faction = $number === 0 ? $match['faction'] : 'Loz';
            $start = $number === 0 ? $match['start'] : [6000, 6000];
            if (! DB::table('replay_team')->where('game_id', $gameId)->where('team', $team)->exists()) {
                DB::table('replay_team')->insert([
                    'game_id' => $gameId, 'team' => $team, 'ally_team' => $ally, 'won' => $match['winner'] === $ally,
                    'start_x' => $start[0] ?? null, 'start_z' => $start[1] ?? null, 'build_orders' => '[]',
                ]);
            }
            DB::table('replay_player')->insert([
                'game_id' => $gameId, 'kind' => 'player', 'number' => $number, 'name' => $name, 'account_id' => $account,
                'team' => $team, 'ally_team' => $ally, 'faction' => $faction, 'won' => $match['winner'] === $ally,
            ]);
        }
        $this->assertTrue(ReplayListing::publish($gameId));

        return $gameId;
    }

    public function test_a_player_with_one_replay_has_a_page(): void
    {
        $this->server();
        $game = $this->match(['id' => 1, 'duration' => 3723]);

        $this->get('/players/bar/4001')->assertOk()
            ->assertSeeInOrder(['Alice', 'Beyond All Reason'])
            ->assertSeeInOrder(['Games', '1', 'Time played', '1:02:03', 'First game', '24 Nov 2026', 'Last game'])
            ->assertSeeText('From 1 replay.')
            ->assertSeeText('Figures last worked out')
            ->assertSeeInOrder(['By game', 'SplinterFaction', '100% (1 of 1)'])
            ->assertSeeInOrder(['By team size', '1 v 1', '100% (1 of 1)'])
            ->assertSeeInOrder(['By faction', 'Federation', '100% (1 of 1)'])
            ->assertSeeInOrder(['Most played maps', 'Tumult', 'won 1 of 1'])
            ->assertSee('href="/replays/'.$game.'"', false)
            ->assertSee('href="/replays?server=bar&amp;account=4001"', false)
            ->assertDontSeeText('Other names')
            ->assertDontSee('aria-label="Pages"', false);
    }

    public function test_a_player_with_replays_in_two_games_shows_both_games(): void
    {
        $this->server();
        $this->match(['id' => 1]);
        $this->match(['id' => 2, 'winner' => 1]);
        $this->match(['id' => 3, 'game' => 'Metal Factions', 'winner' => null, 'faction' => 'Federation']);

        $this->get('/players/bar/4001')->assertOk()
            ->assertSeeInOrder(['By game', 'SplinterFaction', '2', '50% (1 of 2)', 'Metal Factions', '1', 'No data'])
            // One faction name in two games is two rows.
            ->assertSeeInOrder(['By faction', 'Federation', 'SplinterFaction', 'Federation', 'Metal Factions'])
            ->assertSeeText('A match nobody won is not counted in a win rate.');
    }

    public function test_a_start_unit_counts_under_its_faction_and_an_unknown_value_still_shows(): void
    {
        $this->server();
        $this->seedRecordedFactions('SplinterFaction');
        $this->match(['id' => 1, 'faction' => 'legcom']);
        $this->match(['id' => 2, 'faction' => 'Legion', 'winner' => 1]);
        $this->match(['id' => 3, 'faction' => 'Legion']);
        $this->match(['id' => 4, 'faction' => 'mystery']);

        $figures = PlayerPage::figures(Players::find('bar', 4001));
        $this->assertSame(
            [['Legion', 3, 3, 2], ['mystery', 1, 1, 1]],
            array_map(fn ($f) => [$f['name'], $f['replays'], $f['decided'], $f['won']], $figures['factions']),
        );
        $this->get('/players/bar/4001')->assertOk()->assertSeeInOrder(['By faction', 'Legion', 'mystery', 'Most played maps']);
    }

    public function test_the_factions_are_read_once_for_a_player_page(): void
    {
        $this->server();
        $this->seedRecordedFactions('SplinterFaction');
        $this->match(['id' => 1, 'faction' => 'legcom']);
        $this->match(['id' => 2, 'faction' => 'Legion']);
        $this->match(['id' => 3, 'faction' => 'Legion', 'game' => 'Metal Factions']);

        $this->assertSame(1, $this->factionReads(fn () => PlayerPage::figures(Players::find('bar', 4001))));
    }

    public function test_a_match_nobody_won_is_no_loss_wherever_it_comes(): void
    {
        $this->server();
        $this->match(['id' => 1, 'winner' => null]);
        $this->match(['id' => 2]);

        $this->get('/players/bar/4001')->assertOk()->assertSeeInOrder(['By game', 'SplinterFaction', '2', '100% (1 of 1)']);
    }

    public function test_unknown_factions_are_left_out_and_said(): void
    {
        $this->server();
        $this->match(['id' => 1, 'faction' => null]);

        $this->get('/players/bar/4001')->assertOk()
            ->assertSeeInOrder(['By faction', 'No data', '1 replay had no known faction and is left out.']);
    }

    public function test_other_names_are_shown_with_their_dates(): void
    {
        $this->server();
        $this->match(['id' => 1, 'at' => '2026-10-02 18:00:00', 'name' => 'OldName']);
        $this->match(['id' => 2, 'at' => '2026-10-09 18:00:00', 'name' => 'OldName']);
        $this->match(['id' => 3, 'name' => 'NewName']);

        $this->get('/players/bar/4001')->assertOk()
            ->assertSee('<h1', false)
            ->assertSeeInOrder(['NewName', 'Other names', 'OldName', '2 Oct 2026', '9 Oct 2026', '2 replays']);
    }

    public function test_the_last_twelve_weeks_are_counted_and_an_empty_week_says_no_data(): void
    {
        $this->server();
        // This week, the week before last, and one too old to chart.
        $this->match(['id' => 1, 'at' => '2026-11-30 01:00:00']);
        $this->match(['id' => 2, 'at' => '2026-11-22 23:00:00']);
        $this->match(['id' => 3, 'at' => '2026-11-16 00:00:00']);
        $this->match(['id' => 4, 'at' => '2026-09-13 23:00:00']);

        $this->get('/players/bar/4001')->assertOk()
            ->assertSeeInOrder(['Games per week', '14 Sept', 'No data', '9 Nov', 'No data', '16 Nov', '2', '23 Nov', 'No data', '30 Nov', '1', 'From 3 replays.'])
            ->assertDontSeeText('7 Sept');
    }

    public function test_a_player_with_no_recent_replay_has_no_weekly_data(): void
    {
        $this->server();
        $this->match(['id' => 1, 'at' => '2026-01-05 18:00:00']);

        $this->get('/players/bar/4001')->assertOk()->assertSeeInOrder(['Games per week', 'No data', 'By game']);
    }

    public function test_starts_are_counted_in_the_map_pages_start_areas(): void
    {
        $this->server();
        // Only the checked replay's own starts are on the map besides these.
        DB::table('replay_map_share')->where('game_id', self::SF)->update(['starts' => '[]']);
        $this->match(['id' => 1]);
        $this->match(['id' => 2, 'winner' => 1]);
        $this->match(['id' => 3, 'start' => null]);

        // Bob's area was taken three times, and Alice's twice.
        $this->get('/players/bar/4002')->assertOk()
            ->assertSeeInOrder(['Most played maps', 'Tumult', '3', 'Start area 1', 'won 1 of 3', 'From 3 replays.']);
        $this->get('/players/bar/4001')->assertOk()
            ->assertSeeInOrder(['Most played maps', 'Tumult', '3', 'Start area 2', 'won 1 of 2', 'From 2 replays.'])
            ->assertDontSeeText('Start area 1');
    }

    public function test_a_map_the_catalogue_lacks_has_games_and_no_start_areas(): void
    {
        $this->server();
        $this->match(['id' => 1, 'map' => 'Nowhere Flats']);

        $this->get('/players/bar/4001')->assertOk()
            ->assertSeeInOrder(['Most played maps', 'Nowhere Flats', '100% (1 of 1)', 'The hub cannot show start areas for this map.']);
    }

    public function test_only_the_five_most_played_maps_are_shown(): void
    {
        $this->server();
        foreach (range(1, 6) as $i) {
            $this->match(['id' => $i, 'map' => 'Map '.$i]);
        }
        $this->match(['id' => 7, 'map' => 'Map 6']);

        $this->get('/players/bar/4001')->assertOk()
            ->assertSeeText('The 5 most played of 6 maps.')
            ->assertViewHas('figures', fn (array $figures) => array_column($figures['maps'], 'name') === ['Map 6', 'Map 1', 'Map 2', 'Map 3', 'Map 4']);
    }

    public function test_more_replays_than_a_page_are_paged_newest_first(): void
    {
        $this->server();
        $ids = [];
        foreach (range(1, 13) as $i) {
            $ids[$i] = $this->match(['id' => $i, 'at' => sprintf('2026-11-%02d 18:00:00', $i)]);
        }

        $this->get('/players/bar/4001')->assertOk()
            ->assertSeeInOrder(['/replays/'.$ids[13], '/replays/'.$ids[2]], false)
            ->assertDontSee('href="/replays/'.$ids[1].'"', false)
            ->assertSee('href="/players/bar/4001?page=2#player-replays"', false)
            ->assertSeeText('Page 1 of 2, 13 replays');
        $this->get('/players/bar/4001?page=2')->assertOk()
            ->assertSee('href="/replays/'.$ids[1].'"', false)
            ->assertDontSee('href="/replays/'.$ids[2].'"', false)
            // The figures stay about every replay.
            ->assertSeeText('From 13 replays.');
        $this->get('/players/bar/4001?page=3')->assertOk()->assertSeeText('That page is past the last replay.');
        $this->get('/players/bar/4001?page[]=x')->assertOk()->assertSee('href="/replays/'.$ids[13].'"', false);
    }

    public function test_the_figures_say_when_the_players_replays_last_changed(): void
    {
        $this->server();
        $this->travelTo('2026-11-20 10:00:00');
        $this->match(['id' => 1]);
        $second = $this->match(['id' => 2]);
        $this->travelTo('2026-11-25 10:00:00');
        $this->assertTrue(ReplayListing::remove($second, 'rights'));

        $this->get('/players/bar/4001')->assertOk()->assertSee('2026-11-25T10:00:00Z')->assertDontSee('2026-11-20T10:00:00Z');

        $this->assertTrue(ReplayListing::remove(str_pad('1', 32, '0', STR_PAD_LEFT), 'rights'));
        $this->get('/players/bar/4001')->assertNotFound();
        $this->assertSame(0, DB::table('replay_figures_time')->where('kind', 'player')->count());
    }

    public function test_counting_an_unchanged_replay_again_keeps_the_time(): void
    {
        $this->server();
        $this->travelTo('2026-11-20 10:00:00');
        $game = $this->match(['id' => 1]);
        $this->travelTo('2026-11-25 10:00:00');
        // As a second sender of a listed replay does, through LobbyServers::settle.
        Players::refresh($game);

        $this->get('/players/bar/4001')->assertOk()->assertSee('2026-11-20T10:00:00Z')->assertDontSee('2026-11-25T10:00:00Z');

        // A player counted before the times were kept gets one.
        DB::table('replay_figures_time')->where('kind', 'player')->delete();
        Players::refresh($game);
        $this->get('/players/bar/4001')->assertOk()->assertSee('2026-11-25T10:00:00Z');
    }

    public function test_a_replay_that_stopped_being_listed_is_not_in_the_list(): void
    {
        $this->server();
        $this->match(['id' => 1]);
        $hidden = $this->match(['id' => 2]);
        // Changed without being taken out of the players.
        DB::table('replay')->where('game_id', $hidden)->update(['state' => 'removed']);

        $this->get('/players/bar/4001')->assertOk()->assertDontSee('href="/replays/'.$hidden.'"', false);
    }

    /** Alice and Carol on one team against Bob, in three replays Alice's team wins twice. */
    private function threeTogether(): void
    {
        $seats = [['Alice', 4001, 0], ['Carol', 4003, 0], ['Bob', 4002, 1]];
        $this->match(['id' => 1, 'seats' => $seats]);
        $this->match(['id' => 2, 'seats' => $seats]);
        $this->match(['id' => 3, 'seats' => $seats, 'winner' => 1]);
    }

    public function test_players_who_shared_three_replays_on_one_team_show_each_other_with_three_games(): void
    {
        $this->server();
        $this->threeTogether();

        $this->get('/players/bar/4001')->assertOk()
            ->assertSeeInOrder(['Played with', 'Carol', '3', '67% (2 of 3)', 'Played against', 'Bob', '3', '67% (2 of 3)'])
            ->assertSee('href="/players/bar/4003"', false)
            ->assertSee('href="/players/bar/4002"', false);
        $this->get('/players/bar/4003')->assertOk()->assertSeeInOrder(['Played with', 'Alice', '3', '67% (2 of 3)', 'Played against', 'Bob']);
        $this->get('/players/bar/4002')->assertOk()
            ->assertSeeInOrder(['Played with', 'No data', 'Played against', 'Alice', '3', '33% (1 of 3)', 'Carol', '3']);
    }

    public function test_the_ally_team_decides_who_is_with_and_against_not_the_team_number(): void
    {
        $this->server();
        $this->match(['id' => 1, 'seats' => [['Alice', 4001, 0], ['Carol', 4003, 1, 0], ['Bob', 4002, 2, 1]]]);

        $this->get('/players/bar/4001')->assertOk()->assertSeeInOrder(['Played with', 'Carol', '1', 'Played against', 'Bob', '1']);
    }

    public function test_a_player_whose_first_seat_has_no_ally_team_is_not_listed_by_a_later_seat(): void
    {
        $this->server();
        $this->match(['id' => 1, 'seats' => [['Alice', 4001, 0], ['Carol', 4003, 1, null], ['Carol', 4003, 2, 0]]]);

        $this->get('/players/bar/4001')->assertOk()->assertSeeInOrder(['Played with', 'No data', 'Played against', 'No data']);
    }

    public function test_a_replay_nobody_won_counts_as_a_game_together_and_not_in_the_win_rate(): void
    {
        $this->server();
        $seats = [['Alice', 4001, 0], ['Carol', 4003, 0]];
        $this->match(['id' => 1, 'seats' => $seats]);
        $this->match(['id' => 2, 'seats' => $seats, 'winner' => null]);

        $this->get('/players/bar/4001')->assertOk()->assertSeeInOrder(['Played with', 'Carol', '2', '100% (1 of 1)', 'Played against', 'No data']);
    }

    public function test_a_hidden_player_is_not_listed(): void
    {
        $server = $this->server();
        $this->threeTogether();
        PlayerClaims::claim('00000000-0000-4000-8000-000000000002', $server, 4002);
        $this->assertTrue(PlayerClaims::save('00000000-0000-4000-8000-000000000002', $server, 4002, ['hide_page' => true, 'hide_names' => false, 'show_owner' => false]));

        $this->get('/players/bar/4001')->assertOk()
            ->assertSeeInOrder(['Played with', 'Carol', 'Played against', 'No data'])
            ->assertDontSee('href="/players/bar/4002"', false);
    }

    public function test_only_the_most_often_played_with_are_listed_and_the_page_says_how_many_there_are(): void
    {
        $this->server();
        $seats = [['Alice', 4001, 0]];
        for ($i = 1; $i <= 11; $i++) {
            $seats[] = [sprintf('P%02d', $i), 5000 + $i, 0];
        }
        $this->match(['id' => 1, 'seats' => $seats]);

        $page = $this->get('/players/bar/4001')->assertOk()->assertSeeText('Showing 10 of 11 players.')->getContent();
        // The replay's own cards link every seat, so look at this section only.
        $this->assertSame(1, preg_match('~id="player-company".*?</section>~s', $page, $section));
        $this->assertStringContainsString('href="/players/bar/5010"', $section[0]);
        $this->assertStringNotContainsString('href="/players/bar/5011"', $section[0]);
    }

    public function test_the_largest_account_number_a_replay_can_hold_has_a_page(): void
    {
        $this->server();
        $game = $this->match(['id' => 1]);
        DB::table('replay_player')->where('game_id', $game)->where('number', 0)->update(['account_id' => PHP_INT_MAX]);
        Players::refresh($game);

        $this->get('/players/lookup?host='.self::HOST.'&port=8200&account='.PHP_INT_MAX)->assertRedirect('/players/bar/'.PHP_INT_MAX);
        $this->get('/players/bar/'.PHP_INT_MAX)->assertOk()->assertSee('Alice');
    }

    public function test_the_lookup_address_reaches_the_players_page(): void
    {
        $this->server();
        $this->match(['id' => 1]);

        $this->get('/players/lookup?host='.self::HOST.'&port=8200&account=4001')->assertRedirect('/players/bar/4001')->assertStatus(302);
        $this->get('/players/lookup?host=SERVER4.BeyondAllReason.info.&port=8200&account=4001')->assertRedirect('/players/bar/4001');
    }

    public function test_an_unknown_address_or_account_says_the_hub_has_no_replays_of_that_player(): void
    {
        $this->server();
        $this->match(['id' => 1]);
        $host = 'host='.self::HOST;

        foreach ([
            'host=elsewhere.example.org&port=8200&account=4001', $host.'&port=8201&account=4001', $host.'&port=8200&account=9',
            $host.'&port=8200', $host.'&account=4001', 'port=8200&account=4001', $host.'&port=x&account=4001',
            $host.'&port=8200&account=-1', $host.'&port=8200&account=9223372036854775808', $host.'&port=8200&account=99999999999999999999', 'host[]=a&port[]=1&account[]=2',
        ] as $query) {
            $this->get('/players/lookup?'.$query)->assertNotFound()->assertSeeText('The hub has no replays of that player.');
        }
        foreach (['/players/bar/9', '/players/nowhere/4001', '/players/bar/99999999999999999999'] as $path) {
            $this->get($path)->assertNotFound()->assertSeeText('The hub has no replays of that player.');
        }
    }

    public function test_a_server_with_no_address_name_has_no_player_pages(): void
    {
        $this->server(null);
        $this->match(['id' => 1]);

        $this->get('/players/lookup?host='.self::HOST.'&port=8200&account=4001')->assertNotFound()
            ->assertSeeText('The hub has replays of that player, but no page for them yet.');
    }

    // The replay list filtered by one player (#798).

    private function otherServer(): void
    {
        $this->assertNull(LobbyServers::create('SpringRTS', 'lobby.springrts.com', 8200, self::MODERATOR));
        $this->assertNull(LobbyServers::setSlug((int) DB::table('lobby_server')->where('label', 'SpringRTS')->value('id'), 'spring'));
    }

    /** @return list<string> the game ids the page lists, in order */
    private function listed(string $query): array
    {
        $html = $this->get('/replays'.$query)->assertOk()->getContent();
        preg_match_all('#<h2[^>]*><a [^>]*href="/replays/([0-9a-f]{32})"#', $html, $found);

        return $found[1];
    }

    public function test_a_players_replays_under_every_name_appear_and_nobody_elses(): void
    {
        $this->server();
        $this->otherServer();
        $old = $this->match(['id' => 1, 'at' => '2026-10-02 18:00:00', 'name' => 'OldName']);
        $new = $this->match(['id' => 2, 'name' => 'NewName']);
        // The same account number and one of the names, on another server.
        $elsewhere = $this->match(['id' => 3, 'name' => 'NewName', 'host' => 'lobby.springrts.com']);

        $this->assertSame([$new, $old], $this->listed('?server=bar&account=4001'));
        $this->assertSame([$elsewhere], $this->listed('?server=spring&account=4001'));
        // The name filter still goes by name alone.
        $this->assertSame([$new, $elsewhere], $this->listed('?player=newname'));
    }

    public function test_the_filter_works_with_the_other_filters(): void
    {
        $this->server();
        $old = $this->match(['id' => 1, 'at' => '2026-10-02 18:00:00', 'name' => 'OldName']);
        $new = $this->match(['id' => 2, 'name' => 'NewName', 'duration' => 3600]);

        $this->assertSame([$old], $this->listed('?server=bar&account=4001&player=OldName'));
        $this->assertSame([$new], $this->listed('?server=bar&account=4001&min_length=30'));
    }

    public function test_the_filter_bar_shows_the_current_name_and_server_and_clears_only_the_player(): void
    {
        $this->server();
        $this->match(['id' => 1, 'at' => '2026-10-02 18:00:00', 'name' => 'OldName']);
        $this->match(['id' => 2, 'name' => 'NewName']);

        $this->get('/replays?server=bar&account=4001&format=1v1')->assertOk()
            ->assertSeeTextInOrder(['Replays of', 'NewName', 'on Beyond All Reason'])
            ->assertSee('href="/players/bar/4001"', false)
            // Clearing the player keeps the other filters, and the server.
            ->assertSee('href="/replays?server=bar&amp;format=1v1"', false)
            ->assertSeeText('Show every player')
            // Applying the form and the quick links keep the player.
            ->assertSee('<input type="hidden" name="server" value="bar">', false)
            ->assertSee('<input type="hidden" name="account" value="4001">', false)
            ->assertSee('href="/replays?server=bar&amp;account=4001&amp;min_length=30&amp;format=1v1"', false);
        $this->get('/replays')->assertOk()->assertDontSeeText('Show every player')->assertDontSee('name="account"', false);
    }

    public function test_paging_keeps_the_player(): void
    {
        $this->server();
        foreach (range(1, 25) as $i) {
            $this->match(['id' => $i, 'at' => sprintf('2026-11-01 %02d:%02d:00', intdiv($i, 60), $i % 60)]);
        }

        $this->get('/replays?server=bar&account=4001')->assertOk()
            ->assertSeeText('Page 1 of 2, 25 replays')
            ->assertSee('href="/replays?server=bar&amp;account=4001&amp;page=2"', false);
    }

    public function test_an_unknown_server_or_account_lists_nothing_and_says_so(): void
    {
        $this->server();
        $this->match(['id' => 1]);

        foreach (['?server=bar&account=9', '?server=nowhere&account=4001'] as $query) {
            $this->assertSame([], $this->listed($query), $query);
            $this->get('/replays'.$query)
                ->assertSeeText('No shared replay has this player')
                ->assertSeeText('Show every player')
                ->assertSeeText('No replay matches that.');
        }
    }

    public function test_an_account_without_a_server_or_a_number_that_is_not_one_is_not_applied(): void
    {
        $this->server();
        $game = $this->match(['id' => 1]);

        $this->assertSame([$game, self::SF], $this->listed('?account=4001'));
        $this->get('/replays?account=4001')->assertDontSeeText('Show every player')->assertDontSee('>Clear</a>', false);
        // The server still filters the list, but there is no player.
        foreach (['?server=bar&account=alice', '?server=bar&account=-1', '?server=bar&account=99999999999999999999'] as $query) {
            $this->assertSame([$game], $this->listed($query), $query);
            $this->get('/replays'.$query)->assertDontSeeText('Show every player');
        }
    }
}
