<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\AutohostKeys;
use App\Domain\Replays\LobbyServers;
use App\Domain\Replays\Players;
use App\Domain\Replays\ReplaySeeders;
use App\Domain\Replays\ReplaySummary;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ChecksReplays;
use Tests\Feature\Moderation\ModerationTestCase;

/** Which lobby server a replay was played on, and each player's account number there (#789). */
class LobbyServersTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;

    private const BOB = '22222222-2222-2222-2222-222222222222';

    private const HOST = '44444444-4444-4444-4444-444444444444';

    private const GAME_ID = '9f2c4b1ad07e5386c1f4a92b6e8d0375';

    private const SHA = '77ab12c4d0e9f8a7b6c5d4e3f2a1b0c9d8e7f6a5b4c3d2e1f0a9b8c7d6e5f4a3';

    private const S4 = 'server4.beyondallreason.info';

    private const S5 = 'server5.beyondallreason.info';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.games_store' => 'mariadb',
            'hub.maps_store' => 'mariadb',
            'hub.pictures_store' => 'mariadb',
            'hub.mirrors_store' => 'mariadb',
            'hub.mirrors.secret_key' => self::fixtureKeys()['hub_secret_key'],
            'hub.mirrors.next_secret_key' => '',
            'hub.mirrors.reservation' => 86400,
            'app.url' => 'https://hub.test',
        ]);
        $this->replayMirror();
        Queue::fake();
        $this->supabase();
    }

    private function bearer(string $token): string
    {
        return str_starts_with($token, AutohostKeys::PREFIX) ? $token : $this->hubToken($token === 'bob' ? self::BOB : self::USER);
    }

    /** @param array<string, mixed> $over */
    private function send(string $token, array $over = []): TestResponse
    {
        $totals = array_fill_keys(ReplaySummary::TOTALS, 0);
        $body = str_starts_with($token, AutohostKeys::PREFIX) ? [] : [
            'name' => $token === 'bob' ? 'Bob' : 'Alice',
            'summary' => [
                'v' => 1, 'engine' => '2025.04.08', 'game' => 'Beyond All Reason test-27000-abc', 'map' => 'Supreme Isthmus v2.1',
                'started_at' => 1794787260, 'duration' => 1312,
                'players' => [['name' => 'Alice', 'team' => 0, 'ally_team' => 0, 'faction' => null], ['name' => 'Bob', 'team' => 1, 'ally_team' => 1, 'faction' => null]],
                'spectators' => [], 'winners' => [0],
                'totals' => [['team' => 0] + $totals, ['team' => 1] + $totals],
                'start_positions' => [], 'build_orders' => [['team' => 0, 'orders' => []], ['team' => 1, 'orders' => []]], 'units' => [],
            ],
        ];

        return $this->call('POST', '/api/v1/replays/uploads', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->bearer($token), 'CONTENT_TYPE' => 'application/json'],
            json_encode($over + $body + ['game_id' => self::GAME_ID, 'sha256' => self::SHA, 'size' => 684112]));
    }

    /** The first sender's upload has arrived, so later senders are recorded rather than turned away. */
    private function arrived(): void
    {
        DB::table('replay')->update(['state' => 'checking', 'reserved_until' => null]);
    }

    private function autohostKey(): string
    {
        DB::table('auth_user')->insert([
            'id' => self::HOST, 'email' => 'host@example.test', 'email_confirmed_at' => '2026-01-01 00:00:00.000000',
            'app_metadata' => '{}', 'user_metadata' => '{}', 'is_anonymous' => false,
            'created_at' => '2026-01-01 00:00:00.000000', 'copied_at' => '2026-11-19 00:00:00.000000', 'copy_hash' => str_repeat('0', 40),
        ]);
        ReplaySeeders::grant(self::HOST, self::MODERATOR);

        return AutohostKeys::create(self::HOST, 'BAR autohost', self::MODERATOR);
    }

    /** @return array{0: ?string, 1: ?int, 2: bool} */
    private static function stood(): array
    {
        $row = DB::table('replay')->where('game_id', self::GAME_ID)->first();

        return [$row->lobby_host, $row->lobby_port === null ? null : (int) $row->lobby_port, (bool) $row->lobby_conflict];
    }

    private function bar(string ...$hosts): void
    {
        $this->assertNull(LobbyServers::create('Beyond All Reason', array_shift($hosts), 8200, self::MODERATOR));
        $id = (int) DB::table('lobby_server')->value('id');
        foreach ($hosts as $host) {
            $this->assertNull(LobbyServers::addAddress($id, $host, 8200));
        }
    }

    public function test_a_replay_sent_with_a_known_server_records_it_ignoring_case(): void
    {
        $this->bar(self::S4, self::S5);

        $this->send('alice', ['lobby_host' => 'Server5.BeyondAllReason.info.', 'lobby_port' => 8200])->assertCreated();

        $this->assertSame([self::S5, 8200, false], self::stood());
        $this->assertSame('Beyond All Reason', LobbyServers::of(self::GAME_ID)?->label);
    }

    public function test_an_unknown_host_is_kept_and_links_once_a_moderator_adds_it(): void
    {
        $this->send('alice', ['lobby_host' => 'lobby.springfightclub.com', 'lobby_port' => 8200])->assertCreated();

        $this->assertSame(['lobby.springfightclub.com', 8200, false], self::stood());
        $this->assertNull(LobbyServers::of(self::GAME_ID));
        $this->assertSame([['host' => 'lobby.springfightclub.com', 'port' => 8200, 'replays' => 1]], LobbyServers::unknown());

        $this->assertNull(LobbyServers::create('Spring', 'lobby.springfightclub.com', 8200, self::MODERATOR));

        $this->assertSame('Spring', LobbyServers::of(self::GAME_ID)?->label);
        $this->assertSame([], LobbyServers::unknown());
    }

    public function test_a_replay_sent_with_no_server_has_none(): void
    {
        $this->bar(self::S4);

        $this->send('alice')->assertCreated();

        $this->assertSame([null, null, false], self::stood());
        $this->assertNull(LobbyServers::of(self::GAME_ID));
    }

    public function test_a_lobby_server_must_be_a_host_name_and_a_port_sent_together(): void
    {
        foreach ([
            ['lobby_host' => self::S4],
            ['lobby_port' => 8200],
            ['lobby_host' => self::S4, 'lobby_port' => '8200'],
            ['lobby_host' => self::S4, 'lobby_port' => 0],
            ['lobby_host' => self::S4, 'lobby_port' => 65536],
            ['lobby_host' => 'not a host', 'lobby_port' => 8200],
            ['lobby_host' => '', 'lobby_port' => 8200],
            ['lobby_host' => self::S4.'..', 'lobby_port' => 8200],
        ] as $lobby) {
            $this->send('alice', $lobby)->assertStatus(400)->assertJsonPath('reason', 'bad_request');
        }
        $this->assertSame(0, DB::table('replay')->count());
    }

    public function test_a_retry_with_no_server_keeps_the_one_sent_before(): void
    {
        $this->send('alice', ['lobby_host' => self::S4, 'lobby_port' => 8200])->assertCreated();
        $this->send('alice')->assertOk();

        $this->assertSame([self::S4, 8200, false], self::stood());
    }

    /** The match is listed, as after a check, with two seats that have account numbers (#832). */
    private function listed(): void
    {
        DB::table('replay')->update(['state' => 'listed', 'reserved_until' => null]);
        foreach ([['Alice', 4001], ['Bob', 4002]] as $number => [$name, $account]) {
            DB::table('replay_player')->insert(['game_id' => self::GAME_ID, 'kind' => 'player', 'number' => $number, 'name' => $name, 'account_id' => $account]);
        }
    }

    public function test_a_listed_replay_sent_again_with_a_server_belongs_to_it_and_makes_its_players(): void
    {
        $this->bar(self::S4);
        $this->send('alice')->assertCreated();
        $this->listed();
        $this->assertSame([null, null, false], self::stood());
        $this->assertSame(0, DB::table('player')->count());

        $this->send('alice', ['lobby_host' => self::S4, 'lobby_port' => 8200])->assertOk()
            ->assertJsonPath('replay.game_id', self::GAME_ID)->assertJsonPath('replay.state', 'listed')
            ->assertJsonPath('replay.url', 'https://hub.test/replays/'.self::GAME_ID);

        $this->assertSame([self::S4, 8200, false], self::stood());
        $this->assertSame('Beyond All Reason', LobbyServers::of(self::GAME_ID)?->label);
        $this->assertSame([4001, 4002], DB::table('player')->orderBy('account_id')->pluck('account_id')->map(fn ($a) => (int) $a)->all());
        $this->assertSame(1, DB::table('replay_sender')->count());
    }

    private function ask(string $token = 'alice'): TestResponse
    {
        return $this->call('GET', '/api/v1/replays/'.self::GAME_ID.'/uploads/status', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->bearer($token)]);
    }

    public function test_a_listed_replay_with_a_settled_server_says_where_it_was_played_in_its_status_and_its_resend(): void
    {
        $this->bar(self::S4);
        $this->send('alice', ['lobby_host' => self::S4, 'lobby_port' => 8200])->assertCreated();
        $this->listed();

        $this->ask()->assertOk()->assertJsonPath('replay.state', 'listed')
            ->assertJsonPath('replay.lobby', ['host' => self::S4, 'port' => 8200]);
        $this->send('bob')->assertOk()->assertJsonPath('replay.lobby', ['host' => self::S4, 'port' => 8200]);
    }

    public function test_a_listed_replay_with_no_server_has_a_null_lobby(): void
    {
        $this->bar(self::S4);
        $this->send('alice')->assertCreated();
        $this->listed();

        $this->ask()->assertOk()->assertJsonPath('replay.state', 'listed')->assertJsonStructure(['replay' => ['lobby']])->assertJsonPath('replay.lobby', null);
        $this->send('bob')->assertOk()->assertJsonStructure(['replay' => ['lobby']])->assertJsonPath('replay.lobby', null);
    }

    public function test_a_listed_replay_on_an_address_no_server_holds_has_a_null_lobby(): void
    {
        $this->send('alice', ['lobby_host' => 'lobby.springfightclub.com', 'lobby_port' => 8200])->assertCreated();
        $this->listed();

        $this->ask()->assertOk()->assertJsonStructure(['replay' => ['lobby']])->assertJsonPath('replay.lobby', null);
    }

    public function test_a_replay_that_is_not_listed_has_a_null_lobby_even_with_a_server(): void
    {
        $this->bar(self::S4);
        $this->send('alice', ['lobby_host' => self::S4, 'lobby_port' => 8200])->assertCreated();

        $this->ask()->assertOk()->assertJsonPath('replay.state', 'uploading')->assertJsonStructure(['replay' => ['lobby']])->assertJsonPath('replay.lobby', null);
        $this->arrived();
        $this->ask()->assertOk()->assertJsonPath('replay.state', 'checking')->assertJsonStructure(['replay' => ['lobby']])->assertJsonPath('replay.lobby', null);
        $this->send('bob')->assertOk()->assertJsonStructure(['replay' => ['lobby']])->assertJsonPath('replay.lobby', null);
    }

    public function test_a_guessed_server_counts_as_the_replay_s_server(): void
    {
        $this->assertNull(LobbyServers::create('Zero-K', 'zero-k.info', 8200, self::MODERATOR));
        $this->send('alice')->assertCreated();
        $this->listed();
        DB::table('replay')->update(['game' => 'Zero-K']);
        $this->assertSame(['zero-k.info', 8200], array_values(LobbyServers::guess(self::GAME_ID) ?? []));

        $this->ask()->assertOk()->assertJsonPath('replay.lobby', ['host' => 'zero-k.info', 'port' => 8200]);
    }

    public function test_a_listed_replay_sent_again_with_no_server_keeps_the_one_sent_before(): void
    {
        $this->bar(self::S4);
        $this->send('alice', ['lobby_host' => self::S4, 'lobby_port' => 8200])->assertCreated();
        $this->listed();
        Players::refresh(self::GAME_ID);

        $this->send('alice')->assertOk()->assertJsonPath('replay.state', 'listed');

        $this->assertSame([self::S4, 8200, false], self::stood());
        $this->assertSame(2, DB::table('player')->count());
    }

    public function test_a_listed_replay_sent_again_with_another_server_replaces_that_senders_server(): void
    {
        $this->bar(self::S4, self::S5);
        $this->send('alice', ['lobby_host' => self::S4, 'lobby_port' => 8200])->assertCreated();
        $this->listed();

        $this->send('alice', ['lobby_host' => self::S5, 'lobby_port' => 8200])->assertOk();

        $this->assertSame([self::S5, 8200, false], self::stood());
        $this->assertSame(self::S5, DB::table('replay_sender')->where('user_id', self::USER)->value('lobby_host'));
    }

    public function test_a_listed_replay_sent_again_with_a_server_that_disagrees_with_another_sender_is_a_conflict(): void
    {
        $this->send('alice')->assertCreated();
        $this->listed();
        $this->send('bob', ['lobby_host' => self::S4, 'lobby_port' => 8200])->assertOk();
        $this->assertSame([self::S4, 8200, false], self::stood());

        $this->send('alice', ['lobby_host' => self::S5, 'lobby_port' => 8200])->assertOk();

        $this->assertSame([null, null, true], self::stood());
    }

    public function test_an_autohost_s_server_stands_over_coilbox_s(): void
    {
        $key = $this->autohostKey();
        $this->send('alice', ['lobby_host' => 'lobby.springfightclub.com', 'lobby_port' => 8200])->assertCreated();
        $this->arrived();

        $this->send($key, ['lobby_host' => self::S4, 'lobby_port' => 8200])->assertOk();
        $this->send('bob', ['lobby_host' => 'lobby.springfightclub.com', 'lobby_port' => 8200])->assertOk();

        $this->assertSame([self::S4, 8200, false], self::stood());
        $this->assertTrue((bool) DB::table('replay_sender')->where('user_id', self::HOST)->value('autohost'));
    }

    public function test_two_coilbox_senders_who_disagree_leave_the_server_unknown_until_both_hosts_are_one_server(): void
    {
        $this->send('alice', ['lobby_host' => self::S4, 'lobby_port' => 8200])->assertCreated();
        $this->arrived();
        $this->send('bob', ['lobby_host' => self::S5, 'lobby_port' => 8200])->assertOk();

        $this->assertSame([null, null, true], self::stood());
        $conflicts = LobbyServers::conflicts();
        $this->assertSame(self::GAME_ID, $conflicts[0]['game_id']);
        $this->assertSame([self::S4, self::S5], array_column($conflicts[0]['senders'], 'host'));

        $this->bar(self::S4);
        $this->assertSame([null, null, true], self::stood(), 'one host listed, the other unknown');

        $this->assertNull(LobbyServers::addAddress((int) DB::table('lobby_server')->value('id'), self::S5, 8200));
        $this->assertSame([self::S4, 8200, false], self::stood());
        $this->assertSame('Beyond All Reason', LobbyServers::of(self::GAME_ID)?->label);

        LobbyServers::removeAddress((int) DB::table('lobby_server_address')->where('host', self::S5)->value('id'));
        $this->assertSame([null, null, true], self::stood(), 'back to a conflict');
    }

    public function test_moderators_manage_the_list_and_see_unknown_hosts_and_conflicts(): void
    {
        $this->send('alice', ['lobby_host' => self::S4, 'lobby_port' => 8200])->assertCreated();
        $this->arrived();
        $this->send('bob', ['lobby_host' => self::S5, 'lobby_port' => 8200])->assertOk();

        $this->signedIn()->get('/moderation/lobby-servers')->assertOk()
            ->assertSeeText('Senders who disagree')->assertSee(self::GAME_ID)
            ->assertSeeText(self::S4.':8200')->assertSeeText('Addresses no server has')
            ->assertSee('href="/moderation/lobby-servers"', false);

        $this->signedIn()->post('/moderation/lobby-servers', ['label' => 'Beyond All Reason', 'host' => self::S4, 'port' => '8200'])
            ->assertSessionHas('lobbyServersState.ok', true);
        $id = (int) DB::table('lobby_server')->value('id');
        $this->signedIn()->post('/moderation/lobby-servers/addresses', ['id' => $id, 'host' => self::S5, 'port' => '8200'])
            ->assertSessionHas('lobbyServersState.ok', true);
        $this->signedIn()->post('/moderation/lobby-servers/addresses', ['id' => $id, 'host' => self::S5, 'port' => '8200'])
            ->assertSessionHas('lobbyServersState.message', self::S5.':8200 already belongs to Beyond All Reason.');
        $this->assertSame([self::S4, 8200, false], self::stood());

        $this->signedIn()->get('/moderation/lobby-servers')->assertOk()
            ->assertSeeText('No replay has senders who disagree.')->assertSeeText('Remove Beyond All Reason');

        $this->signedIn()->post('/moderation/lobby-servers/delete', ['id' => $id])->assertSessionHas('lobbyServersState.ok', true);
        $this->assertSame(0, DB::table('lobby_server_address')->count());
        $this->assertSame([null, null, true], self::stood());
    }

    public function test_a_stranger_cannot_see_or_change_the_list(): void
    {
        $this->supabase(moderator: false);

        $this->signedIn()->get('/moderation/lobby-servers')->assertNotFound();
        $this->signedIn()->from('/elsewhere')->post('/moderation/lobby-servers', ['label' => 'Mine', 'host' => self::S4, 'port' => '8200'])
            ->assertRedirect('/elsewhere')->assertSessionMissing('lobbyServersState');

        $this->assertSame(0, DB::table('lobby_server')->count());
    }
}
