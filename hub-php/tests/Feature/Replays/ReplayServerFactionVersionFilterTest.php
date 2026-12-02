<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\LobbyServers;
use App\Domain\Replays\ReplayList;
use App\Domain\Replays\ReplayListing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ChecksReplays;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\Concerns\SeedsRecordedFactions;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * The replay list's lobby server, faction and game version filters (#799). The
 * real SplinterFaction replay is put through the real check once, and each
 * match here is its row under another game id, with the seats the test needs.
 */
class ReplayServerFactionVersionFilterTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;
    use SeedsGameCatalogue;
    use SeedsRecordedFactions;

    private const BAR_HOST = 'server4.beyondallreason.info';

    private const SPRING_HOST = 'lobby.springrts.com';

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
        // It is only the row the matches copy, so it stays out of the lists.
        DB::table('replay')->where('game_id', self::SF)->update(['state' => 'checking']);
    }

    private function server(string $label, string $host, ?string $slug, bool $listed = true): int
    {
        $this->assertNull(LobbyServers::create($label, $host, 8200, self::MODERATOR));
        $id = (int) DB::table('lobby_server')->where('label', $label)->value('id');
        if ($slug !== null) {
            $this->assertNull(LobbyServers::setSlug($id, $slug));
        }
        DB::table('lobby_server')->where('id', $id)->update(['listed' => $listed]);

        return $id;
    }

    /** Beyond All Reason and Spring on their own addresses. */
    private function servers(): void
    {
        $this->server('Beyond All Reason', self::BAR_HOST, 'bar');
        $this->server('SpringRTS', self::SPRING_HOST, 'spring');
    }

    /**
     * Lists a match of two teams of one. The first seat plays `faction`, the
     * second plays `second`.
     *
     * @param  array{id: int, host?: string, port?: int, at?: string, game?: string, version?: string, faction?: ?string, second?: ?string}  $match
     */
    private function match(array $match): string
    {
        $match += ['host' => self::BAR_HOST, 'port' => 8200, 'at' => '2026-11-24 18:00:00', 'game' => 'SplinterFaction', 'version' => '1.0',
            'faction' => 'Federation', 'second' => 'Loz'];
        $gameId = str_pad(dechex($match['id']), 32, '0', STR_PAD_LEFT);
        $replay = (array) DB::table('replay')->where('game_id', self::SF)->first();
        DB::table('replay')->insert([
            'game_id' => $gameId, 'state' => 'checking', 'sha256' => hash('sha256', $gameId), 'lobby_host' => $match['host'], 'lobby_port' => $match['port'],
            'started_at' => $match['at'], 'game' => $match['game'], 'game_version' => $match['version'], 'winners' => '[0]',
        ] + $replay);
        foreach ([$match['faction'], $match['second']] as $team => $faction) {
            DB::table('replay_team')->insert(['game_id' => $gameId, 'team' => $team, 'ally_team' => $team, 'won' => $team === 0, 'build_orders' => '[]']);
            DB::table('replay_player')->insert([
                'game_id' => $gameId, 'kind' => 'player', 'number' => $team, 'name' => 'Player'.$team, 'account_id' => 4001 + $team,
                'team' => $team, 'ally_team' => $team, 'faction' => $faction, 'won' => $team === 0,
            ]);
        }
        $this->assertTrue(ReplayListing::publish($gameId));

        return $gameId;
    }

    /** @return list<string> the game ids the page lists, in order */
    private function listed(string $query = ''): array
    {
        $html = $this->get('/replays'.$query)->assertOk()->getContent();
        preg_match_all('#<h2[^>]*><a [^>]*href="/replays/([0-9a-f]{32})"#', $html, $found);

        return $found[1];
    }

    /** @return list<string> the values a select of the filter bar offers, after its empty choice */
    private function offered(string $query, string $name): array
    {
        $html = $this->get('/replays'.$query)->assertOk()->getContent();
        if (! preg_match('#<select name="'.$name.'".*?</select>#s', $html, $select)) {
            return [];
        }
        preg_match_all('#<option value="([^"]+)"#', $select[0], $values);

        return $values[1];
    }

    public function test_the_server_filter_lists_only_that_servers_replays(): void
    {
        $this->servers();
        $bar = $this->match(['id' => 1]);
        $spring = $this->match(['id' => 2, 'host' => self::SPRING_HOST, 'at' => '2026-11-25 18:00:00']);
        $elsewhere = $this->match(['id' => 3, 'host' => 'lobby.example.org', 'at' => '2026-11-26 18:00:00']);

        $this->assertSame([$bar], $this->listed('?server=bar'));
        $this->assertSame([$spring], $this->listed('?server=spring'));
        $this->assertSame([$elsewhere, $spring, $bar], $this->listed());
        $this->assertSame([], $this->listed('?server=nowhere'));
    }

    public function test_the_server_filter_matches_the_host_and_port_together(): void
    {
        $this->servers();
        $bar = $this->match(['id' => 1]);
        // The same host on a port that is not the server's address.
        $this->match(['id' => 2, 'port' => 8201, 'at' => '2026-11-25 18:00:00']);

        $this->assertSame([$bar], $this->listed('?server=bar'));
    }

    public function test_the_server_filter_works_with_a_game_and_keeps_paging(): void
    {
        $this->servers();
        $this->match(['id' => 1, 'game' => 'Metal Factions']);
        foreach (range(2, 26) as $i) {
            $this->match(['id' => $i, 'at' => sprintf('2026-11-01 %02d:%02d:00', intdiv($i, 60), $i % 60)]);
        }
        $this->match(['id' => 30, 'host' => self::SPRING_HOST]);

        $this->assertCount(1, $this->listed('?server=bar&game=Metal+Factions'));
        $this->get('/replays?server=bar&game=SplinterFaction')->assertOk()
            ->assertSeeText('Page 1 of 2, 25 replays')
            ->assertSee('href="/replays?game=SplinterFaction&amp;server=bar&amp;page=2"', false);
        $this->assertCount(1, $this->listed('?server=bar&game=SplinterFaction&page=2'));
    }

    public function test_the_server_list_has_listed_servers_with_replays_and_the_chosen_one(): void
    {
        $this->servers();
        $this->server('Quiet', 'quiet.example.org', 'quiet');
        $this->server('Hidden', 'hidden.example.org', 'hidden', false);
        $this->server('No address name', 'plain.example.org', null);
        $this->match(['id' => 1]);
        $this->match(['id' => 2, 'host' => self::SPRING_HOST]);
        $this->match(['id' => 3, 'host' => 'hidden.example.org']);
        $this->match(['id' => 4, 'host' => 'plain.example.org']);

        $this->assertSame(['bar', 'spring'], $this->offered('', 'server'));
        // A link from an unlisted server's page keeps its server chosen.
        $this->assertSame(['bar', 'hidden', 'spring'], $this->offered('?server=hidden', 'server'));
        $this->assertSame(['bar', 'spring', 'nowhere'], $this->offered('?server=nowhere', 'server'));
        $this->get('/replays?server=spring')->assertSee('<option value="spring" selected>SpringRTS</option>', false);
    }

    public function test_the_faction_filter_matches_any_human_player_of_the_game(): void
    {
        $this->servers();
        $first = $this->match(['id' => 1, 'faction' => 'Federation', 'second' => 'Loz']);
        $second = $this->match(['id' => 2, 'at' => '2026-11-25 18:00:00', 'faction' => 'Loz', 'second' => 'Federation']);
        $neither = $this->match(['id' => 3, 'at' => '2026-11-26 18:00:00', 'faction' => 'Loz', 'second' => 'Loz']);
        $other = $this->match(['id' => 4, 'game' => 'Metal Factions', 'faction' => 'Federation']);
        DB::table('replay_player')->insert([
            'game_id' => $neither, 'kind' => 'ai', 'number' => 5, 'name' => 'Bot', 'account_id' => null, 'team' => 2, 'ally_team' => 2, 'faction' => 'Federation', 'won' => false,
        ]);

        // On its own it takes the faction in any game.
        $this->assertEqualsCanonicalizing([$other, $second, $first], $this->listed('?faction=Federation'));
        // With a game, a side of either seat counts. An AI's faction does not.
        $this->assertSame([$second, $first], $this->listed('?game=SplinterFaction&faction=Federation'));
        $this->assertSame([$other], $this->listed('?game=Metal+Factions&faction=Federation'));
        $this->assertSame([], $this->listed('?faction=Nobody'));
    }

    public function test_the_faction_choices_are_the_chosen_games_factions_and_wait_for_a_game(): void
    {
        $this->servers();
        $this->match(['id' => 1, 'faction' => 'Federation', 'second' => 'Loz']);
        $this->match(['id' => 2, 'faction' => 'Random', 'second' => null]);
        $this->match(['id' => 3, 'game' => 'Metal Factions', 'faction' => 'Order', 'second' => 'Federation']);

        $this->assertSame([], $this->offered('', 'faction'));
        $this->assertSame(['Federation', 'Loz'], $this->offered('?game=SplinterFaction', 'faction'));
        $this->assertSame(['Federation', 'Order'], $this->offered('?game=Metal+Factions', 'faction'));
        // A faction from another game is left over from a game change, so it is not applied.
        $this->assertCount(2, $this->listed('?game=SplinterFaction&faction=Order'));
        // Without a game a linked faction still filters and survives applying the form.
        $this->get('/replays?faction=Order')->assertSee('<input type="hidden" name="faction" value="Order">', false);
    }

    public function test_a_spectator_is_no_faction_and_a_start_unit_is_shown_by_the_games_name_for_it(): void
    {
        $this->servers();
        $this->seedCatalogue();
        DB::table('game')->where('id', self::GAME)->update(['display_name' => 'SplinterFaction']);
        DB::table('game_unit')->where('unit_name', 'armcom')->update(['unit_name' => 'legcom', 'full_name' => 'Legion Commander']);
        $unit = $this->match(['id' => 1, 'faction' => 'legcom', 'second' => 'Loz']);
        $watched = $this->match(['id' => 2, 'at' => '2026-11-25 18:00:00']);
        DB::table('replay_player')->insert([
            'game_id' => $watched, 'kind' => 'spectator', 'number' => 7, 'name' => 'Watcher', 'account_id' => null, 'team' => null, 'ally_team' => null, 'faction' => 'Spectre', 'won' => false,
        ]);

        // A spectator's side is not offered and does not match.
        $this->assertSame(['Federation', 'legcom', 'Loz'], $this->offered('?game=SplinterFaction', 'faction'));
        $this->assertSame([], $this->listed('?faction=Spectre'));
        // The filter takes the unit's name and the list shows the game's name for it.
        $this->assertSame([$unit], $this->listed('?game=SplinterFaction&faction=legcom'));
        $this->assertMatchesRegularExpression('#<option value="legcom"\s*>Legion Commander</option>#', $this->get('/replays?game=SplinterFaction')->getContent());
    }

    public function test_a_start_unit_is_one_choice_with_its_faction_and_the_filter_finds_both_spellings(): void
    {
        $this->servers();
        $this->seedRecordedFactions('SplinterFaction');
        $unit = $this->match(['id' => 1, 'faction' => 'legcom', 'second' => 'Loz']);
        $side = $this->match(['id' => 2, 'at' => '2026-11-25 18:00:00', 'faction' => 'Legion', 'second' => 'Loz']);
        $other = $this->match(['id' => 3, 'at' => '2026-11-26 18:00:00', 'faction' => 'Loz', 'second' => 'Loz']);
        $unknown = $this->match(['id' => 4, 'at' => '2026-11-27 18:00:00', 'faction' => 'mystery', 'second' => 'Loz']);

        // One choice for Legion, and a value nothing places is still offered as recorded.
        $this->assertSame(['legion', 'loz', 'mystery'], $this->offered('?game=SplinterFaction', 'faction'));
        // Choosing the faction, or either spelling in an old link, finds both.
        foreach (['Legion', 'legion', 'legcom'] as $choice) {
            $this->assertSame([$side, $unit], $this->listed('?game=SplinterFaction&faction='.$choice), $choice);
        }
        $this->assertMatchesRegularExpression('#<option value="legion"\s+selected[^>]*>Legion</option>#', $this->get('/replays?game=SplinterFaction&faction=legcom')->getContent());
        $this->assertSame([$unknown], $this->listed('?game=SplinterFaction&faction=mystery'));
        // Without a game nothing says where to place a value, so only that spelling counts.
        $this->assertSame([$unit], $this->listed('?faction=legcom'));
        $this->assertNotContains($other, $this->listed('?game=SplinterFaction&faction=Legion'));
    }

    public function test_with_no_game_there_is_no_faction_select_and_a_linked_faction_is_shown_and_removable(): void
    {
        $this->servers();
        $this->seedRecordedFactions('SplinterFaction');
        $this->match(['id' => 1, 'faction' => 'legcom']);

        $plain = $this->get('/replays')->assertOk()->getContent();
        $this->assertStringNotContainsString('name="faction"', $plain);
        $this->assertStringNotContainsString('Any faction', $plain);

        $linked = $this->get('/replays?faction=legcom')->assertOk();
        $this->assertSame([], $this->offered('?faction=legcom', 'faction'));
        $linked->assertSee('<input type="hidden" name="faction" value="legcom">', false)
            ->assertSee('Faction: legcom', false)
            ->assertSeeInOrder(['Faction: legcom', '(remove)']);
        // Choosing a game brings the select back, with the faction chosen.
        $this->assertSame(['legion', 'loz'], $this->offered('?game=SplinterFaction&faction=legcom', 'faction'));
    }

    public function test_without_a_game_a_faction_matches_exactly(): void
    {
        $this->servers();
        $this->seedRecordedFactions('SplinterFaction');
        $exact = $this->match(['id' => 1, 'faction' => 'Legion']);
        $this->match(['id' => 2, 'at' => '2026-11-25 18:00:00', 'faction' => 'legion']);
        $this->match(['id' => 3, 'at' => '2026-11-26 18:00:00', 'faction' => 'legcom']);

        // No game says which catalogue to place a value in, so the old equality is kept. SQLite compares case sensitively, MariaDB does not.
        $found = $this->listed('?faction=Legion');
        $this->assertContains($exact, $found);
        $this->assertNotContains(str_pad('3', 32, '0', STR_PAD_LEFT), $found);
        $this->assertStringNotContainsString('lower(', implode(' ', array_column($this->queriesFor('/replays?faction=Legion'), 'query')));
    }

    /** @return list<array{query: string}> */
    private function queriesFor(string $uri): array
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get($uri)->assertOk();

        return DB::getQueryLog();
    }

    public function test_the_faction_filter_reads_the_catalogue_once(): void
    {
        $this->servers();
        $this->seedRecordedFactions('SplinterFaction');
        $this->match(['id' => 1, 'faction' => 'legcom']);
        $this->match(['id' => 2, 'at' => '2026-11-25 18:00:00', 'faction' => 'Legion']);

        // With no cache every read of the mapping is a query. A map nobody played gives no cards, which read it for logos.
        config(['cache.default' => 'null']);
        app('cache')->forgetDriver();
        $reads = array_filter($this->queriesFor('/replays?game=SplinterFaction&faction=legcom&map=Nowhere'), fn ($q) => (bool) preg_match('/select [`"]game_id[`"], [`"]key[`"], [`"]name[`"] from [`"]game_faction[`"]/', $q['query']));
        $this->assertCount(1, $reads);
    }

    public function test_the_version_filter_works_alone_and_with_a_game(): void
    {
        $this->servers();
        $old = $this->match(['id' => 1, 'version' => '1.9.0']);
        $new = $this->match(['id' => 2, 'at' => '2026-11-25 18:00:00', 'version' => '1.10.0']);
        $other = $this->match(['id' => 3, 'at' => '2026-11-26 18:00:00', 'game' => 'Metal Factions', 'version' => '1.10.0']);

        $this->assertSame([$other, $new], $this->listed('?version=1.10.0'));
        $this->assertSame([$old], $this->listed('?version=1.9.0'));
        $this->assertSame([$new], $this->listed('?game=SplinterFaction&version=1.10.0'));
        $this->assertSame([], $this->listed('?version=2.0'));
    }

    public function test_the_version_choices_are_newest_first_by_release_number_and_wait_for_a_game(): void
    {
        $this->servers();
        foreach (['1.9.0', '1.10.0', '1.2.0'] as $i => $version) {
            $this->match(['id' => $i + 1, 'version' => $version]);
        }
        $this->match(['id' => 4, 'game' => 'Metal Factions', 'version' => '7']);

        $this->assertSame([], $this->offered('', 'version'));
        $this->assertSame(['1.10.0', '1.9.0', '1.2.0'], $this->offered('?game=SplinterFaction', 'version'));
        $this->assertSame(['7'], $this->offered('?game=Metal+Factions', 'version'));
        $this->assertCount(3, $this->listed('?game=SplinterFaction&version=7'));
    }

    public function test_the_filters_work_together_and_keep_paging(): void
    {
        $this->servers();
        $match = $this->match(['id' => 1, 'version' => '1.10.0', 'faction' => 'Federation']);
        $this->match(['id' => 2, 'version' => '1.9.0', 'faction' => 'Federation']);
        $this->match(['id' => 3, 'version' => '1.10.0', 'faction' => 'Loz', 'second' => 'Loz']);
        $this->match(['id' => 4, 'version' => '1.10.0', 'faction' => 'Federation', 'host' => self::SPRING_HOST]);

        $this->assertSame([$match], $this->listed('?game=SplinterFaction&server=bar&faction=Federation&version=1.10.0'));
        $this->get('/replays?game=SplinterFaction&server=bar&faction=Federation&version=1.10.0&format=1v1')->assertOk()
            ->assertSee('href="/replays?game=SplinterFaction&amp;server=bar&amp;faction=Federation&amp;version=1.10.0"', false);
        $this->assertSame(
            '/replays?game=SplinterFaction&server=bar&faction=Federation&version=1.10.0&page=2',
            urldecode(ReplayList::href(ReplayList::parseFilters(['game' => 'SplinterFaction', 'server' => 'bar', 'faction' => 'Federation', 'version' => '1.10.0']), ['page' => 2])),
        );
    }

    public function test_a_server_works_with_a_player_and_the_player_block_hides_the_server_choice(): void
    {
        $this->servers();
        $bar = $this->match(['id' => 1]);
        $this->match(['id' => 2, 'host' => self::SPRING_HOST]);
        // Seat 0 is account 4001 on the server the match was played on.
        $this->assertTrue(DB::table('player_replay')->where('game_id', $bar)->exists());

        $this->assertSame([$bar], $this->listed('?server=bar&account=4001'));
        $this->assertSame([], $this->listed('?server=spring&account=4001&game=Metal+Factions'));
        $this->get('/replays?server=bar&account=4001')
            ->assertSee('<input type="hidden" name="server" value="bar">', false)
            ->assertDontSee('<select name="server"', false)
            // Clearing the player keeps the server, which then has its own choice.
            ->assertSee('href="/replays?server=bar"', false);
        $this->get('/replays?server=bar')->assertSee('<select name="server"', false)->assertDontSee('name="account"', false);
    }
}
