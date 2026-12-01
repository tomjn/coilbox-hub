<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\LobbyServers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ChecksReplays;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * `replays:guess-lobby-servers` (#847). The Beyond All Reason replay is checked
 * the real way with no sender naming a server, as replays shared before #789 were.
 */
class ReplaysGuessLobbyServersTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;

    private const S4 = 'server4.beyondallreason.info';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.games_store' => 'mariadb', 'hub.maps_store' => 'mariadb', 'hub.pictures_store' => 'mariadb',
            'hub.mirrors_store' => 'mariadb', 'app.url' => 'https://hub.test',
            'hub.mirrors.secret_key' => self::fixtureKeys()['hub_secret_key'], 'hub.mirrors.next_secret_key' => '',
            'hub.mirrors.reservation' => 86400,
        ]);
        $this->replayMirror();
        Queue::fake();
        foreach ([['Beyond All Reason', self::S4], ['Zero-K', 'zero-k.info'], ['Recoil', 'lobby.recoilengine.org'], ['Other', 'other.test']] as [$label, $host]) {
            $this->assertNull(LobbyServers::create($label, $host, 8200, self::MODERATOR));
        }
    }

    /** The Beyond All Reason replay, listed with account numbers and no lobby server. */
    private function listed(): void
    {
        $this->uploaded(self::BAR, 'bar-tangerine', self::summary('bar-tangerine'), 'Charlson');
        $this->check(self::BAR);
        $this->assertSame(['listed', 'Beyond All Reason', null], self::replay());
        $this->assertGreaterThan(0, DB::table('replay_player')->where('game_id', self::BAR)->where('kind', 'player')->whereNotNull('account_id')->count());
        $this->assertSame(0, DB::table('player')->count());
    }

    /** @return array{0: string, 1: ?string, 2: ?string} state, game and `host:port` */
    private static function replay(string $gameId = self::BAR): array
    {
        $row = DB::table('replay')->where('game_id', $gameId)->first();

        return [$row->state, $row->game, $row->lobby_host === null ? null : $row->lobby_host.':'.$row->lobby_port];
    }

    /** The uploader sends the replay again, naming a server. */
    private function sendAgain(string $host): TestResponse
    {
        // After the check, because this fakes every other request as a failure.
        $this->supabase(['/auth/v1/user' => fn (Request $r) => self::reply(['id' => self::USER])]);
        $bytes = self::file('bar-tangerine');

        return $this->call('POST', '/api/v1/replays/uploads', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer alice', 'CONTENT_TYPE' => 'application/json'], json_encode([
            'game_id' => self::BAR, 'sha256' => hash('sha256', $bytes), 'size' => strlen($bytes), 'name' => 'Charlson',
            'summary' => self::summary('bar-tangerine'), 'lobby_host' => $host, 'lobby_port' => 8200,
        ], JSON_PRESERVE_ZERO_FRACTION));
    }

    /** A replay row of another game, listed, with no sender. */
    private function other(string $gameId, ?string $game, string $state = 'listed'): void
    {
        DB::table('replay')->insert([
            'game_id' => $gameId, 'state' => $state, 'uploader' => self::USER, 'sha256' => str_repeat($gameId[0], 64), 'size' => 1,
            'upload_mirror_id' => 'jj-darkstars', 'upload_id' => '33333333-3333-4333-8333-33333333333'.$gameId[0], 'summary' => '{}',
            'game' => $game, 'received_at' => '2026-11-26 09:00:00.000000', 'created_at' => '2026-11-26 09:00:00.000000', 'updated_at' => '2026-11-26 09:00:00.000000',
        ]);
    }

    public function test_a_listed_beyond_all_reason_replay_gets_its_server_and_makes_its_players(): void
    {
        $this->listed();
        $seats = DB::table('replay_player')->where('game_id', self::BAR)->where('kind', 'player')->whereNotNull('account_id')->count();

        $this->artisan('replays:guess-lobby-servers')->expectsOutput(self::BAR.' Beyond All Reason: '.self::S4.':8200')
            ->expectsOutput('Gave 1 replay a lobby server.')->assertSuccessful();

        $this->assertSame(['listed', 'Beyond All Reason', self::S4.':8200'], self::replay());
        $this->assertTrue((bool) DB::table('replay')->where('game_id', self::BAR)->value('lobby_guessed'));
        $this->assertSame('Beyond All Reason', LobbyServers::of(self::BAR)?->label);
        $this->assertSame($seats, DB::table('player_replay')->where('game_id', self::BAR)->count());
    }

    public function test_a_later_send_naming_another_server_replaces_the_guess(): void
    {
        $this->listed();
        $this->artisan('replays:guess-lobby-servers')->assertSuccessful();

        $this->sendAgain('other.test')->assertOk()->assertJsonPath('replay.state', 'listed');

        $this->assertSame(['listed', 'Beyond All Reason', 'other.test:8200'], self::replay());
        $this->assertFalse((bool) DB::table('replay')->where('game_id', self::BAR)->value('lobby_guessed'));
        $this->assertSame('Other', LobbyServers::of(self::BAR)?->label);
        $seats = DB::table('replay_player')->where('game_id', self::BAR)->where('kind', 'player')->whereNotNull('account_id')->count();
        $servers = DB::table('player_replay as r')->join('player as p', 'p.id', '=', 'r.player_id')->join('lobby_server as s', 's.id', '=', 'p.lobby_server_id')
            ->where('r.game_id', self::BAR)->pluck('s.label')->all();
        $this->assertSame(array_fill(0, $seats, 'Other'), $servers);
    }

    public function test_settling_with_no_sender_naming_a_server_keeps_the_guess(): void
    {
        $this->listed();
        $this->artisan('replays:guess-lobby-servers')->assertSuccessful();
        $players = DB::table('player_replay')->where('game_id', self::BAR)->count();

        LobbyServers::settle(self::BAR);

        $this->assertSame(['listed', 'Beyond All Reason', self::S4.':8200'], self::replay());
        $this->assertSame($players, DB::table('player_replay')->where('game_id', self::BAR)->count());
    }

    public function test_running_it_twice_changes_nothing_the_second_time(): void
    {
        $this->listed();
        $this->artisan('replays:guess-lobby-servers')->assertSuccessful();
        $replays = DB::table('replay')->orderBy('game_id')->get()->all();
        $players = DB::table('player')->orderBy('id')->get()->all();

        $this->artisan('replays:guess-lobby-servers')->expectsOutput('Gave 0 replays a lobby server.')->assertSuccessful();

        $this->assertEquals($replays, DB::table('replay')->orderBy('game_id')->get()->all());
        $this->assertEquals($players, DB::table('player')->orderBy('id')->get()->all());
    }

    public function test_each_game_gets_its_server_and_a_removed_replay_or_a_named_server_is_left(): void
    {
        $this->other('a0000000000000000000000000000001', 'Zero-K');
        $this->other('b0000000000000000000000000000002', 'Splinter Faction');
        $this->other('c0000000000000000000000000000003', 'Beyond All Reason', 'removed');
        $this->other('d0000000000000000000000000000004', 'Zero-K');
        DB::table('replay_sender')->insert(['game_id' => 'd0000000000000000000000000000004', 'user_id' => self::USER, 'name' => 'A', 'sent_at' => '2026-11-26 09:00:00.000000', 'lobby_host' => 'unknown.test', 'lobby_port' => 8200]);

        $this->artisan('replays:guess-lobby-servers')->assertSuccessful();

        $this->assertSame('zero-k.info:8200', self::replay('a0000000000000000000000000000001')[2]);
        $this->assertSame('lobby.recoilengine.org:8200', self::replay('b0000000000000000000000000000002')[2]);
        $this->assertNull(self::replay('c0000000000000000000000000000003')[2]);
        $this->assertNull(self::replay('d0000000000000000000000000000004')[2]);
    }

    public function test_a_game_whose_server_is_not_in_the_list_is_skipped(): void
    {
        LobbyServers::delete((int) DB::table('lobby_server')->where('label', 'Zero-K')->value('id'));
        $this->other('a0000000000000000000000000000001', 'Zero-K');

        $this->artisan('replays:guess-lobby-servers')->expectsOutputToContain('skipped')->expectsOutput('Gave 0 replays a lobby server, skipped 1.')->assertSuccessful();

        $this->assertNull(self::replay('a0000000000000000000000000000001')[2]);
    }

    public function test_the_dry_run_lists_each_replay_its_game_and_server_and_writes_nothing(): void
    {
        $this->listed();

        $this->artisan('replays:guess-lobby-servers --dry-run')->expectsOutput(self::BAR.' Beyond All Reason: '.self::S4.':8200')
            ->expectsOutput('Would give 1 replay a lobby server.')->expectsOutput('Dry run: nothing was written.')->assertSuccessful();

        $this->assertNull(self::replay()[2]);
        $this->assertSame(0, DB::table('player')->count());
    }

    public function test_moderators_see_how_many_of_an_address_s_replays_are_guessed(): void
    {
        $this->listed();
        $this->artisan('replays:guess-lobby-servers')->assertSuccessful();

        $this->supabase();

        $this->signedIn()->get('/moderation/lobby-servers')->assertOk()->assertSee('1 replay, 1 of them guessed from the game');
    }
}
