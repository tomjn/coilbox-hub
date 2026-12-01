<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\LobbyServers;
use App\Domain\Replays\Players;
use App\Domain\Replays\ReplayListing;
use App\Domain\Replays\ReplayModeration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ChecksReplays;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * Players worked out from listed replays (#792). The real SplinterFaction
 * replay is put through the real check once, and each match here is its row
 * under another game id, with the seats and lobby address the test needs,
 * listed the real way.
 */
class PlayersTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;

    private const ONE = '11111111111111111111111111111111';

    private const TWO = '22222222222222222222222222222222';

    private const THREE = '33333333333333333333333333333333';

    private const S4 = 'server4.beyondallreason.info';

    private const SFC = 'lobby.springfightclub.com';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.games_store' => 'mariadb', 'hub.maps_store' => 'mariadb', 'hub.pictures_store' => 'mariadb',
            'hub.mirrors_store' => 'mariadb', 'app.url' => 'https://hub.test',
            'hub.mirrors.secret_key' => self::fixtureKeys()['hub_secret_key'], 'hub.mirrors.next_secret_key' => '',
        ]);
        $this->replayMirror();
        Queue::fake();
        $this->uploaded(self::SF, 'sf-tumult', self::summary('sf-tumult'), 'Player');
        $this->check(self::SF);
        $this->assertSame('listed', DB::table('replay')->where('game_id', self::SF)->value('state'));
    }

    private function server(string $label, string $host, string $slug): int
    {
        $this->assertNull(LobbyServers::create($label, $host, 8200, self::MODERATOR));
        $id = (int) DB::table('lobby_server')->where('label', $label)->value('id');
        $this->assertNull(LobbyServers::setSlug($id, $slug));

        return $id;
    }

    /**
     * Lists a match played on `$host`, with these seats.
     *
     * @param  list<array{0: string, 1: string, 2: ?int}>  $seats  kind, name and account number
     */
    private function match(string $gameId, ?string $host, ?string $startedAt, array $seats): void
    {
        $replay = (array) DB::table('replay')->where('game_id', self::SF)->first();
        DB::table('replay')->insert([
            'game_id' => $gameId, 'state' => 'checking', 'sha256' => str_repeat(substr($gameId, 0, 1), 64),
            'lobby_host' => $host, 'lobby_port' => $host === null ? null : 8200, 'started_at' => $startedAt,
            'created_at' => '2026-11-30 12:00:00.123456',
        ] + $replay);
        foreach ($seats as $number => [$kind, $name, $account]) {
            DB::table('replay_player')->insert(['game_id' => $gameId, 'kind' => $kind, 'number' => $number, 'name' => $name, 'account_id' => $account]);
        }
        $this->assertTrue(ReplayListing::publish($gameId));
    }

    /** @return list<array{server: string, account: int, name: string, first: string, last: string, replays: int}> */
    private static function players(): array
    {
        return DB::table('player as p')->join('lobby_server as s', 's.id', '=', 'p.lobby_server_id')
            ->orderBy('s.label')->orderBy('p.account_id')->get(['s.label', 'p.account_id', 'p.name', 'p.first_seen', 'p.last_seen', 'p.replays'])
            ->map(fn ($p) => [
                'server' => $p->label, 'account' => (int) $p->account_id, 'name' => $p->name,
                'first' => substr((string) $p->first_seen, 0, 19), 'last' => substr((string) $p->last_seen, 0, 19), 'replays' => (int) $p->replays,
            ])->all();
    }

    /** @return list<array{name: string, first_seen: string, last_seen: string, replays: int}> */
    private static function names(string $slug, int $account): array
    {
        $player = Players::find($slug, $account);

        return $player === null ? [] : array_map(fn ($n) => array_merge($n, ['first_seen' => substr($n['first_seen'], 0, 19), 'last_seen' => substr($n['last_seen'], 0, 19)]),
            Players::names((int) $player->id));
    }

    public function test_two_replays_of_one_account_under_two_names_make_one_player_with_both_names(): void
    {
        $this->server('Beyond All Reason', self::S4, 'bar');

        $this->match(self::ONE, self::S4, '2026-11-01 18:00:00', [['player', 'OldName', 4001], ['player', 'Other', 4002]]);
        $this->match(self::TWO, self::S4, '2026-11-20 18:00:00', [['player', 'NewName', 4001]]);
        $this->match(self::THREE, self::S4, '2026-11-10 18:00:00', [['player', 'OldName', 4001]]);

        $this->assertSame([
            ['server' => 'Beyond All Reason', 'account' => 4001, 'name' => 'NewName', 'first' => '2026-11-01 18:00:00', 'last' => '2026-11-20 18:00:00', 'replays' => 3],
            ['server' => 'Beyond All Reason', 'account' => 4002, 'name' => 'Other', 'first' => '2026-11-01 18:00:00', 'last' => '2026-11-01 18:00:00', 'replays' => 1],
        ], self::players());
        $this->assertSame([
            ['name' => 'NewName', 'first_seen' => '2026-11-20 18:00:00', 'last_seen' => '2026-11-20 18:00:00', 'replays' => 1],
            ['name' => 'OldName', 'first_seen' => '2026-11-01 18:00:00', 'last_seen' => '2026-11-10 18:00:00', 'replays' => 2],
        ], self::names('bar', 4001));
    }

    public function test_the_same_account_number_on_two_servers_makes_two_players(): void
    {
        $this->server('Beyond All Reason', self::S4, 'bar');
        $this->server('Spring', self::SFC, 'spring');

        $this->match(self::ONE, self::S4, '2026-11-01 18:00:00', [['player', 'Alice', 7]]);
        $this->match(self::TWO, self::SFC, '2026-11-02 18:00:00', [['player', 'Bob', 7]]);

        $this->assertSame(['Beyond All Reason', 'Spring'], array_column(self::players(), 'server'));
        $this->assertSame('Alice', Players::find('bar', 7)?->name);
        $this->assertSame('Bob', Players::find('spring', 7)?->name);
        $this->assertNull(Players::find('bar', 8));
    }

    public function test_removing_a_players_only_replay_removes_the_player(): void
    {
        $this->server('Beyond All Reason', self::S4, 'bar');
        $this->match(self::ONE, self::S4, '2026-11-01 18:00:00', [['player', 'OldName', 4001], ['player', 'Other', 4002]]);
        $this->match(self::TWO, self::S4, '2026-11-20 18:00:00', [['player', 'NewName', 4001]]);

        $this->assertTrue(ReplayListing::remove(self::TWO, 'rights'));
        $this->assertSame([
            ['server' => 'Beyond All Reason', 'account' => 4001, 'name' => 'OldName', 'first' => '2026-11-01 18:00:00', 'last' => '2026-11-01 18:00:00', 'replays' => 1],
            ['server' => 'Beyond All Reason', 'account' => 4002, 'name' => 'Other', 'first' => '2026-11-01 18:00:00', 'last' => '2026-11-01 18:00:00', 'replays' => 1],
        ], self::players());
        $this->assertSame(['OldName'], array_column(self::names('bar', 4001), 'name'));

        // A moderator's take down goes through the same removal.
        $this->assertTrue(ReplayModeration::remove(self::ONE, 'privacy', self::MODERATOR));
        $this->assertSame([], self::players());
        $this->assertSame(0, DB::table('player_name')->count());
        $this->assertSame(0, DB::table('player_replay')->count());
    }

    public function test_no_account_number_or_no_known_server_makes_no_player(): void
    {
        $this->server('Beyond All Reason', self::S4, 'bar');

        $this->match(self::ONE, self::S4, '2026-11-01 18:00:00', [['player', 'Nobody', null], ['spectator', 'Watcher', 5], ['ai', 'BARb', null]]);
        $this->match(self::TWO, self::SFC, '2026-11-01 18:00:00', [['player', 'Alice', 7]]);
        $this->match(self::THREE, null, '2026-11-01 18:00:00', [['player', 'Alice', 7]]);

        $this->assertSame([], self::players());
    }

    public function test_a_replay_with_no_match_date_uses_when_it_was_sent(): void
    {
        $this->server('Beyond All Reason', self::S4, 'bar');

        $this->match(self::ONE, self::S4, null, [['player', 'Alice', 7]]);

        $this->assertSame('2026-11-30 12:00:00', self::players()[0]['first']);
    }

    public function test_players_follow_the_server_their_replays_address_belongs_to(): void
    {
        $this->match(self::ONE, self::SFC, '2026-11-01 18:00:00', [['player', 'Alice', 7]]);
        $this->assertSame([], self::players());

        // A moderator adds the address, and the replay's players appear.
        $this->server('Spring', self::SFC, 'spring');
        $this->assertSame([['server' => 'Spring', 'account' => 7, 'name' => 'Alice', 'first' => '2026-11-01 18:00:00', 'last' => '2026-11-01 18:00:00', 'replays' => 1]], self::players());

        // Moved to another server, the replay's players move with it.
        $address = (int) DB::table('lobby_server_address')->where('host', self::SFC)->value('id');
        $this->assertTrue(LobbyServers::removeAddress($address));
        $this->assertSame([], self::players());
        $bar = $this->server('Beyond All Reason', self::S4, 'bar');
        $this->assertNull(LobbyServers::addAddress($bar, self::SFC, 8200));
        $this->assertSame(['Beyond All Reason'], array_column(self::players(), 'server'));

        $this->assertTrue(LobbyServers::delete($bar));
        $this->assertSame([], self::players());
        $this->assertSame(0, DB::table('player_replay')->count());
    }

    public function test_counting_a_replay_again_changes_nothing(): void
    {
        $this->server('Beyond All Reason', self::S4, 'bar');
        $this->match(self::ONE, self::S4, '2026-11-01 18:00:00', [['player', 'Alice', 7]]);
        $once = [self::players(), self::names('bar', 7)];

        Players::refresh(self::ONE);
        Players::refresh(self::ONE);

        $this->assertSame($once, [self::players(), self::names('bar', 7)]);
    }

    public function test_the_command_builds_players_from_replays_listed_before_and_drops_removed_ones(): void
    {
        $this->server('Beyond All Reason', self::S4, 'bar');
        $this->match(self::ONE, self::S4, '2026-11-01 18:00:00', [['player', 'Alice', 7]]);
        $this->match(self::TWO, self::S4, '2026-11-02 18:00:00', [['player', 'Bob', 8]]);
        $built = self::players();
        DB::table('player_replay')->delete();
        DB::table('player_name')->delete();
        DB::table('player')->delete();

        $this->artisan('replays:players --dry-run')->expectsOutput(self::ONE)->expectsOutput('Would count 2 replays.')->assertOk();
        $this->assertSame([], self::players());

        $this->artisan('replays:players')->expectsOutput('Counted 2 replays.')->expectsOutput('Players: 2.')->assertOk();
        $this->assertSame($built, self::players());

        // A replay that stopped being listed without being taken out.
        DB::table('replay')->where('game_id', self::TWO)->update(['state' => 'removed']);
        $this->artisan('replays:players')->expectsOutput('Counted 2 replays.')->expectsOutput('Players: 1.')->assertOk();
        $this->assertSame(['Alice'], array_column(self::players(), 'name'));
    }

    public function test_moderators_set_a_servers_address_name(): void
    {
        $this->assertNull(LobbyServers::create('Beyond All Reason', self::S4, 8200, self::MODERATOR));
        $this->assertNull(LobbyServers::create('Spring', self::SFC, 8200, self::MODERATOR));
        $this->supabase();
        $bar = (int) DB::table('lobby_server')->where('label', 'Beyond All Reason')->value('id');
        $spring = (int) DB::table('lobby_server')->where('label', 'Spring')->value('id');

        $this->signedIn()->get('/moderation/lobby-servers')->assertOk()
            ->assertSeeText('Address name for Beyond All Reason')->assertSeeText('Player pages on this server need an address name.');

        $this->signedIn()->post('/moderation/lobby-servers/slug', ['id' => $bar, 'slug' => ' BAR '])
            ->assertSessionHas('lobbyServersState.ok', true);
        $this->assertSame('bar', DB::table('lobby_server')->where('id', $bar)->value('slug'));

        foreach (['-bar', 'bar-', 'b--r', 'b r', 'bär', str_repeat('a', 41)] as $bad) {
            $this->signedIn()->post('/moderation/lobby-servers/slug', ['id' => $spring, 'slug' => $bad])
                ->assertSessionHas('lobbyServersState.ok', false);
        }
        $this->signedIn()->post('/moderation/lobby-servers/slug', ['id' => $spring, 'slug' => 'bar'])
            ->assertSessionHas('lobbyServersState.message', 'bar already belongs to Beyond All Reason.');
        $this->assertNull(DB::table('lobby_server')->where('id', $spring)->value('slug'));

        $this->signedIn()->post('/moderation/lobby-servers/slug', ['id' => $bar, 'slug' => ''])
            ->assertSessionHas('lobbyServersState.ok', true);
        $this->assertNull(DB::table('lobby_server')->where('id', $bar)->value('slug'));
    }

    public function test_a_stranger_cannot_set_an_address_name(): void
    {
        $this->assertNull(LobbyServers::create('Beyond All Reason', self::S4, 8200, self::MODERATOR));
        $this->supabase(moderator: false);

        $this->signedIn()->from('/elsewhere')->post('/moderation/lobby-servers/slug', ['id' => DB::table('lobby_server')->value('id'), 'slug' => 'bar'])
            ->assertRedirect('/elsewhere')->assertSessionMissing('lobbyServersState');
        $this->assertNull(DB::table('lobby_server')->value('slug'));
    }
}
