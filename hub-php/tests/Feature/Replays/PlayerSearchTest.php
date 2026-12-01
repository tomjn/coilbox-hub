<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\LobbyServers;
use App\Domain\Replays\ReplayList;
use App\Domain\Replays\ReplayListing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ChecksReplays;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * The player search on `/players` and the links from player names in replays
 * (#795). The real SplinterFaction replay is put through the real check once,
 * and each match here is its row under another game id, with the seats and
 * lobby address the test needs, listed the real way.
 */
class PlayerSearchTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;

    private const BAR_HOST = 'server4.beyondallreason.info';

    private const SFC_HOST = 'lobby.springfightclub.com';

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
        $this->uploaded(self::SF, 'sf-tumult', self::summary('sf-tumult'), 'Player');
        $this->check(self::SF);
        $this->assertSame('listed', DB::table('replay')->where('game_id', self::SF)->value('state'));
    }

    private function server(string $label, string $host, ?string $slug): int
    {
        $this->assertNull(LobbyServers::create($label, $host, 8200, self::MODERATOR));
        $id = (int) DB::table('lobby_server')->where('label', $label)->value('id');
        if ($slug !== null) {
            $this->assertNull(LobbyServers::setSlug($id, $slug));
        }

        return $id;
    }

    private function bar(): int
    {
        return $this->server('Beyond All Reason', self::BAR_HOST, 'bar');
    }

    private function fightClub(): int
    {
        return $this->server('Spring Fight Club', self::SFC_HOST, 'sfc');
    }

    /**
     * Lists a match played on `$host`, each seat on a side of its own.
     *
     * @param  list<array{0: string, 1: string, 2: ?int}>  $seats  kind, name and account number
     */
    private function match(int $id, ?string $host, array $seats, string $at = '2026-11-24 18:00:00'): string
    {
        $gameId = str_pad(dechex($id), 32, '0', STR_PAD_LEFT);
        $replay = (array) DB::table('replay')->where('game_id', self::SF)->first();
        DB::table('replay')->insert([
            'game_id' => $gameId, 'state' => 'checking', 'sha256' => hash('sha256', $gameId),
            'lobby_host' => $host, 'lobby_port' => $host === null ? null : 8200, 'started_at' => $at,
        ] + $replay);
        foreach ($seats as $number => [$kind, $name, $account]) {
            DB::table('replay_player')->insert([
                'game_id' => $gameId, 'kind' => $kind, 'number' => $number, 'name' => $name, 'account_id' => $account,
                'team' => $number, 'ally_team' => $number,
            ]);
        }
        $this->assertTrue(ReplayListing::publish($gameId));

        return $gameId;
    }

    /**
     * The rows of the results table, each as its link and the text of its cells.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string}>
     */
    private static function results(TestResponse $page): array
    {
        preg_match_all('#<tr data-player>(.*?)</tr>#s', (string) $page->assertOk()->getContent(), $rows);

        return array_map(function (string $row) {
            preg_match('#href="([^"]*)"#', $row, $link);
            preg_match_all('#<t[hd][^>]*>(.*?)</t[hd]>#s', $row, $cells);

            return [$link[1], ...array_map(fn (string $cell) => trim(html_entity_decode(strip_tags($cell))), $cells[1])];
        }, $rows[1]);
    }

    public function test_searching_an_old_name_finds_the_player_under_their_current_name(): void
    {
        $this->bar();
        $this->match(1, self::BAR_HOST, [['player', 'OldName', 4001]], '2026-11-01 18:00:00');
        $this->match(2, self::BAR_HOST, [['player', 'NewName', 4001], ['player', 'Bystander', 4002]], '2026-11-20 18:00:00');

        $page = $this->get('/players?q=OldName');

        $this->assertSame([['/players/bar/4001', 'NewName', 'Beyond All Reason', '2 replays']], self::results($page));
        $page->assertSee('Figures last worked out');
    }

    public function test_part_of_a_name_matches_in_any_case_and_wildcards_are_plain_letters(): void
    {
        $this->bar();
        $this->match(1, self::BAR_HOST, [['player', '[ABC]Red_Fox', 1], ['player', 'RedXFox', 2], ['player', '100%Fox', 3], ['player', 'Badger', 4]]);

        $this->assertSame(['100%Fox', '[ABC]Red_Fox', 'RedXFox'], array_column(self::results($this->get('/players?q=fOX')), 1));
        $this->assertSame(['[ABC]Red_Fox'], array_column(self::results($this->get('/players?q=d_f')), 1));
        $this->assertSame(['100%Fox'], array_column(self::results($this->get('/players?q=0%25f')), 1));
        $this->assertSame(['100%Fox'], array_column(self::results($this->get('/players?q=0')), 1));
    }

    public function test_one_name_on_two_servers_is_two_results_each_with_its_server(): void
    {
        $this->bar();
        $this->fightClub();
        $this->match(1, self::BAR_HOST, [['player', 'Alice', 7]]);
        $this->match(2, self::SFC_HOST, [['player', 'Alice', 7]]);

        $this->assertSame([
            ['/players/bar/7', 'Alice', 'Beyond All Reason', '1 replay'],
            ['/players/sfc/7', 'Alice', 'Spring Fight Club', '1 replay'],
        ], self::results($this->get('/players?q=alice')));
    }

    public function test_with_no_search_every_player_is_listed_most_games_first(): void
    {
        $this->bar();
        $this->match(1, self::BAR_HOST, [['player', 'Once', 1], ['player', 'Twice', 2]]);
        $this->match(2, self::BAR_HOST, [['player', 'Twice', 2]]);

        $page = $this->get('/players?q=+');

        $this->assertSame(['Twice', 'Once'], array_column(self::results($page), 1));
        $page->assertSee('<h1', false)->assertSee('name="q"', false);
    }

    public function test_players_on_a_server_with_no_address_name_are_left_out(): void
    {
        $this->server('Unnamed', self::BAR_HOST, null);
        $this->match(1, self::BAR_HOST, [['player', 'Hidden', 1]]);

        $this->assertSame([], self::results($this->get('/players?q=hidden')));
    }

    public function test_the_server_filter_keeps_that_servers_players_only(): void
    {
        $this->bar();
        $this->fightClub();
        $this->match(1, self::BAR_HOST, [['player', 'Alice', 1]]);
        $this->match(2, self::SFC_HOST, [['player', 'Alistair', 2], ['player', 'Bob', 3]]);

        $page = $this->get('/players?server=sfc');
        $this->assertSame(['Alistair', 'Bob'], array_column(self::results($page), 1));
        $page->assertSee('Players on Spring Fight Club')->assertSee('<input type="hidden" name="server" value="sfc">', false)
            ->assertSee('href="/players"', false);
        $this->assertSame(['Alistair'], array_column(self::results($this->get('/players?server=sfc&q=ali')), 1));
        $this->get('/players?server=nowhere')->assertNotFound();
    }

    public function test_a_server_page_links_to_its_players_when_it_has_some(): void
    {
        $this->bar();
        $this->fightClub();
        $this->match(1, self::BAR_HOST, [['player', 'Alice', 1]]);

        $this->get('/servers/bar')->assertOk()->assertSee('href="/players?server=bar"', false);
        $this->get('/servers/sfc')->assertOk()->assertDontSee('/players?server=', false);
    }

    public function test_more_players_than_a_page_are_paged_and_the_search_is_kept(): void
    {
        $this->bar();
        $seats = [];
        for ($i = 0; $i <= ReplayList::PAGE_SIZE; $i++) {
            $seats[] = ['player', sprintf('Fox%02d', $i), $i + 1];
        }
        $this->match(1, self::BAR_HOST, $seats);

        $first = $this->get('/players?q=fox&server=bar');
        $this->assertCount(ReplayList::PAGE_SIZE, self::results($first));
        $first->assertSee('href="/players?q=fox&amp;server=bar&amp;page=2"', false)
            ->assertSee('Page 1 of 2, '.(ReplayList::PAGE_SIZE + 1).' players');
        $this->assertSame(['Fox24'], array_column(self::results($this->get('/players?q=fox&server=bar&page=2')), 1));
        $this->get('/players?q=fox&page=3')->assertOk()->assertSee('That page is past the last player.')
            ->assertSee('href="/players?q=fox"', false);
    }

    public function test_a_search_that_matches_nobody_says_so(): void
    {
        $this->get('/players')->assertOk()->assertSee('No player has appeared in a shared replay yet.');
        $this->bar();
        $this->match(1, self::BAR_HOST, [['player', 'Alice', 1]]);

        $this->get('/players?q=%22nobody')->assertOk()->assertSee('No player has used a name containing "&quot;nobody"', false);
        $this->get('/players?q[]=a&page[]=2')->assertOk()->assertSee('Alice');
        $this->get('/players?q=%FF')->assertOk();
    }

    public function test_the_navigation_has_a_players_entry(): void
    {
        $this->get('/players')->assertOk()->assertSee('href="/players" class="', false)->assertSee('<span>Players</span>', false);
    }

    public function test_a_replay_page_links_a_name_to_its_player_page(): void
    {
        $this->bar();
        $gameId = $this->match(1, self::BAR_HOST, [['player', 'Known', 4001], ['player', 'NoAccount', null], ['ai', 'Bot', null]]);

        $this->get('/replays/'.$gameId)->assertOk()
            ->assertSee('href="/players/bar/4001">Known</a>', false)
            ->assertSee('href="/replays?player=NoAccount">NoAccount</a>', false)
            ->assertDontSee('player=Known', false)
            ->assertDontSee('player=Bot', false);
    }

    public function test_a_replay_on_an_unknown_server_links_names_to_the_name_filter(): void
    {
        $this->bar();
        // The same account has a page from another match, which this one does not point at.
        $this->match(1, self::BAR_HOST, [['player', 'Known', 4001]]);
        $unknown = $this->match(2, 'lobby.example.org', [['player', 'Known', 4001]]);

        $this->get('/replays/'.$unknown)->assertOk()
            ->assertSee('href="/replays?player=Known">Known</a>', false)
            ->assertDontSee('/players/bar/4001', false);
    }

    public function test_a_server_with_no_address_name_links_names_to_the_name_filter(): void
    {
        $this->server('Unnamed', self::BAR_HOST, null);
        $gameId = $this->match(1, self::BAR_HOST, [['player', 'Waiting', 4001]]);

        $this->get('/replays/'.$gameId)->assertOk()->assertSee('href="/replays?player=Waiting">Waiting</a>', false);
        $this->get('/replays')->assertOk()->assertSee('href="/replays?player=Waiting">Waiting</a>', false);
    }

    public function test_replay_cards_link_names_with_one_lookup_for_the_page(): void
    {
        $this->bar();
        $this->fightClub();
        $this->match(1, self::BAR_HOST, [['player', 'Alice', 1], ['player', 'Bob', 2]]);
        $this->match(2, self::SFC_HOST, [['player', 'Carol', 1]]);
        $this->match(3, null, [['player', 'Dan', 3]]);

        DB::enableQueryLog();
        $page = $this->get('/replays');
        $lookups = array_filter(DB::getQueryLog(), fn (array $q) => str_contains($q['query'], 'player_replay'));
        DB::disableQueryLog();

        $page->assertOk()
            ->assertSee('href="/players/bar/1">Alice</a>', false)
            ->assertSee('href="/players/bar/2">Bob</a>', false)
            ->assertSee('href="/players/sfc/1">Carol</a>', false)
            ->assertSee('href="/replays?player=Dan">Dan</a>', false);
        $this->assertCount(1, $lookups);
        $this->get('/players/bar/1')->assertOk()->assertSee('href="/players/bar/2">Bob</a>', false);
    }
}
