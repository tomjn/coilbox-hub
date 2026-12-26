<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\LobbyServers;
use App\Domain\Replays\PlayerClaims;
use App\Domain\Replays\Players;
use App\Domain\Replays\ReplayListing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ChecksReplays;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * Claiming a player page from Coilbox, what the claimant hides, and what
 * moderators decide and remove (#797). Account 4001 is Alice and 4002 is Bob,
 * in matches listed the real way, as in {@see PlayerPageTest}.
 */
class PlayerClaimsTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;

    private const HOST = 'server4.beyondallreason.info';

    private const ALICE = 'dddddddd-0000-4000-8000-00000000000a';

    private const STRANGER = 'dddddddd-0000-4000-8000-00000000000b';

    private const PAGE = '/players/bar/4001';

    private int $serverId;

    private string $game;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'https://hub.test',
            'hub.mirrors.secret_key' => self::fixtureKeys()['hub_secret_key'], 'hub.mirrors.next_secret_key' => '',
        ]);
        $this->replayMirror();
        Queue::fake();
        $this->travelTo('2026-11-30 12:00:00');
        $this->uploaded(self::SF, 'sf-tumult', self::summary('sf-tumult'), 'Player');
        $this->check(self::SF);
        $this->assertSame([], LobbyServers::add(['label' => 'Beyond All Reason', 'host' => self::HOST, 'port' => 8200], self::MODERATOR)['errors']);
        $this->serverId = (int) DB::table('lobby_server')->value('id');
        $this->assertNull(LobbyServers::setSlug($this->serverId, 'bar'));
        $this->game = $this->match(1, 'OldName', '2026-10-02 18:00:00');
        $this->match(2, 'Alice', '2026-11-24 18:00:00');

        foreach ([self::ALICE => 'Alice H', self::STRANGER => 'Stranger', self::MODERATOR => 'Moddy'] as $id => $name) {
            DB::table('profile')->insert(['user_id' => $id, 'display_name' => $name, 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000']);
        }
        DB::table('user_capability')->insert(['user_id' => self::MODERATOR, 'capability' => 'can_moderate', 'granted_at' => '2026-10-01 10:00:00.000000']);
    }

    /** Lists a match of Alice (4001) on team 0 against Bob (4002) on team 1. */
    private function match(int $id, string $name, string $at): string
    {
        $gameId = str_pad(dechex($id), 32, '0', STR_PAD_LEFT);
        $replay = (array) DB::table('replay')->where('game_id', self::SF)->first();
        DB::table('replay')->insert([
            'game_id' => $gameId, 'state' => 'checking', 'sha256' => hash('sha256', $gameId), 'lobby_host' => self::HOST, 'lobby_port' => 8200,
            'started_at' => $at, 'game' => 'SplinterFaction', 'map' => 'Tumult', 'duration' => 600, 'winners' => json_encode([0]),
        ] + $replay);
        foreach ([[$name, 4001], ['Bob', 4002]] as $team => [$seat, $account]) {
            DB::table('replay_team')->insert(['game_id' => $gameId, 'team' => $team, 'ally_team' => $team, 'won' => $team === 0, 'build_orders' => '[]']);
            DB::table('replay_player')->insert([
                'game_id' => $gameId, 'kind' => 'player', 'number' => $team, 'name' => $seat, 'account_id' => $account,
                'team' => $team, 'ally_team' => $team, 'faction' => 'Federation', 'won' => $team === 0,
            ]);
        }
        $this->assertTrue(ReplayListing::publish($gameId));

        return $gameId;
    }

    /** @param array<string, mixed>|string $body */
    private function claim(?string $userId, array|string $body = ['host' => self::HOST, 'port' => 8200, 'account' => 4001]): TestResponse
    {
        $headers = ['CONTENT_TYPE' => 'application/json'] + ($userId === null ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$this->hubToken($userId, ['email' => 'x@example.test'])]);

        return $this->call('POST', '/api/v1/players/claims', [], [], [], $headers, is_string($body) ? $body : json_encode($body));
    }

    /** Signed in in the browser as this account. */
    private function as(string $userId): static
    {
        $this->hubToken($userId);

        return $this->withSession(['hub' => ['user_id' => $userId, 'aal' => 'aal1']]);
    }

    /** @param array<string, string> $settings */
    private function save(string $userId, array $settings): TestResponse
    {
        return $this->as($userId)->post(self::PAGE.'/claim', $settings);
    }

    private function decide(string $userId, bool $approve, string $as = self::MODERATOR): void
    {
        $id = (int) DB::table('player_claim')->where('user_id', $userId)->where('state', 'open')->value('id');
        $this->as($as)->post('/moderation/ownership/decide', ['kind' => 'player', 'request_id' => (string) $id, 'approve' => $approve ? 'true' : 'false'])
            ->assertRedirect('/moderation/ownership');
    }

    /** @return list<array{string, string}> each claim's account holder and state, oldest first */
    private function claims(): array
    {
        return DB::table('player_claim')->orderBy('id')->get(['user_id', 'state'])->map(fn ($c) => [$c->user_id, $c->state])->all();
    }

    private function settings(): array
    {
        $c = DB::table('player_claim')->where('state', 'approved')->first();

        return [(bool) $c->hide_page, (bool) $c->hide_names, (bool) $c->show_owner];
    }

    public function test_a_claim_needs_a_hub_sign_in(): void
    {
        $this->claim(null)->assertStatus(401)->assertJson(['error' => 'Send an access token as "Authorization: Bearer <token>".']);

        $this->assertSame(0, DB::table('player_claim')->count());
    }

    public function test_bad_requests_and_unknown_servers_say_what_is_wrong(): void
    {
        foreach (['nope', ['host' => self::HOST, 'port' => 8200], ['host' => self::HOST, 'port' => 0, 'account' => 4001],
            ['host' => self::HOST, 'port' => 8200, 'account' => -1], ['host' => self::HOST, 'port' => 8200, 'account' => 0],
            ['host' => 'bad host', 'port' => 8200, 'account' => 4001]] as $body) {
            $this->claim(self::ALICE, $body)->assertStatus(400)->assertJsonPath('error', fn ($e) => str_contains($e, '"host", "port" and "account"'));
        }
        $this->claim(self::ALICE, ['host' => 'elsewhere.example', 'port' => 8200, 'account' => 4001])
            ->assertNotFound()->assertJson(['error' => 'The hub does not know a lobby server at that address.']);

        $this->assertSame(0, DB::table('player_claim')->count());
    }

    public function test_a_claim_from_coilbox_marks_the_page_as_claimed(): void
    {
        $this->claim(self::ALICE, ['host' => 'SERVER4.BeyondAllReason.info.', 'port' => '8200', 'account' => '4001'])->assertOk()
            ->assertExactJson(['state' => 'claimed', 'page' => 'https://hub.test/players/bar/4001'])
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->claim(self::ALICE)->assertOk()->assertJson(['state' => 'claimed']);

        $this->assertSame([[self::ALICE, 'approved']], $this->claims());
        $this->flushSession()->get(self::PAGE)->assertOk()->assertSee('Claimed by <a', false)->assertSee('href="/profile/'.self::ALICE.'"', false)
            ->assertSeeText('Alice H')->assertDontSee('Save settings');
        $this->flushSession()->get('/players/bar/4002')->assertOk()->assertDontSeeText('Claimed by');
        // Listed for moderators, with nothing to decide.
        $this->as(self::MODERATOR)->get('/moderation/ownership?kind=player&state=approved')->assertOk()
            ->assertSeeText('Player page: Alice on Beyond All Reason')->assertSee('href="'.self::PAGE.'"', false);
    }

    public function test_saving_the_same_settings_again_is_not_refused(): void
    {
        $this->claim(self::ALICE);

        $this->save(self::ALICE, ['show_owner' => '1'])->assertRedirect(self::PAGE);
        $this->save(self::ALICE, ['show_owner' => '1'])->assertRedirect(self::PAGE)->assertSessionHas('playerClaim', 'saved');
    }

    public function test_a_claim_before_any_replay_is_managed_on_its_page(): void
    {
        $page = '/players/bar/7777';
        $this->claim(self::ALICE, ['host' => self::HOST, 'port' => 8200, 'account' => 7777])->assertJson(['state' => 'claimed']);

        $this->as(self::ALICE)->get($page)->assertNotFound()->assertSeeText('The hub has no replays of that player.')->assertSee('Save settings');
        $this->flushSession()->get($page)->assertNotFound()->assertDontSee('Save settings')->assertDontSee('Remove');
        $this->as(self::ALICE)->post($page.'/claim', ['hide_page' => '1'])->assertRedirect($page);
        $this->as(self::STRANGER)->get($page)->assertOk()->assertSeeText('This player hid their page.')->assertDontSee('Remove the claim');
        $this->as(self::MODERATOR)->get($page)->assertSee('Remove the claim');
        $this->as(self::MODERATOR)->post($page.'/claim/remove')->assertRedirect($page);

        $this->assertSame(0, DB::table('player_claim')->where('state', 'approved')->count());
        $this->as(self::MODERATOR)->get($page)->assertNotFound()->assertSeeText('The claim is removed.');
    }

    public function test_a_claim_a_moderator_removed_waits_for_one_when_made_again(): void
    {
        $this->claim(self::ALICE);
        $this->as(self::MODERATOR)->post(self::PAGE.'/claim/remove')->assertRedirect(self::PAGE);

        $this->claim(self::ALICE)->assertJson(['state' => 'waiting']);
        // Removing it yourself does not.
        $this->claim(self::STRANGER, ['host' => self::HOST, 'port' => 8200, 'account' => 4002])->assertJson(['state' => 'claimed']);
        $this->as(self::STRANGER)->post('/players/bar/4002/claim/remove')->assertRedirect('/players/bar/4002');
        $this->claim(self::STRANGER, ['host' => self::HOST, 'port' => 8200, 'account' => 4002])->assertJson(['state' => 'claimed']);
        // Once a moderator approves it again, only the latest decision counts.
        $this->decide(self::ALICE, true);
        $this->as(self::ALICE)->post(self::PAGE.'/claim/remove');
        $this->claim(self::ALICE)->assertJson(['state' => 'claimed']);
    }

    public function test_a_declined_claim_does_not_clear_an_earlier_removal_by_a_moderator(): void
    {
        $this->claim(self::ALICE);
        $this->as(self::MODERATOR)->post(self::PAGE.'/claim/remove')->assertRedirect(self::PAGE);
        $this->claim(self::ALICE)->assertJson(['state' => 'waiting']);
        $this->decide(self::ALICE, false);

        $this->claim(self::ALICE)->assertJson(['state' => 'waiting']);
        $this->assertSame([[self::ALICE, 'removed'], [self::ALICE, 'declined'], [self::ALICE, 'open']], $this->claims());
    }

    public function test_a_removal_by_the_old_owner_after_a_handoff_removes_nothing(): void
    {
        $this->claim(self::ALICE);
        $this->claim(self::STRANGER);
        $this->decide(self::STRANGER, true);

        // The race the controller's own check cannot close: Alice was the holder when it looked.
        $this->assertFalse(PlayerClaims::remove(self::ALICE, $this->serverId, 4001, self::ALICE));
        $this->assertSame([[self::ALICE, 'removed'], [self::STRANGER, 'approved']], $this->claims());
        $this->as(self::ALICE)->post(self::PAGE.'/claim/remove')->assertForbidden();
    }

    public function test_an_owner_removes_only_their_own_claim(): void
    {
        $this->claim(self::ALICE);

        $this->assertFalse(PlayerClaims::remove(self::STRANGER, $this->serverId, 4001, self::STRANGER));
        $this->assertSame([[self::ALICE, 'approved']], $this->claims());
        $this->assertTrue(PlayerClaims::remove(self::ALICE, $this->serverId, 4001, self::ALICE));
    }

    public function test_a_claim_on_an_account_with_no_replays_yet_stands(): void
    {
        $this->claim(self::ALICE, ['host' => self::HOST, 'port' => 8200, 'account' => 7777])->assertOk()
            ->assertExactJson(['state' => 'claimed', 'page' => 'https://hub.test/players/bar/7777']);

        $this->assertSame(1, DB::table('player_claim')->where('account_id', 7777)->where('state', 'approved')->count());
        $this->as(self::MODERATOR)->get('/moderation/ownership?kind=player&state=approved')->assertSeeText('Player page: account 7777 on Beyond All Reason');
    }

    public function test_a_server_with_no_address_name_answers_with_no_page(): void
    {
        DB::table('lobby_server')->where('id', $this->serverId)->update(['slug' => null]);

        $this->claim(self::ALICE)->assertOk()->assertExactJson(['state' => 'claimed', 'page' => null]);
    }

    public function test_a_second_claim_by_another_user_waits_for_a_moderator(): void
    {
        $this->claim(self::ALICE)->assertJson(['state' => 'claimed']);
        $this->claim(self::STRANGER)->assertOk()->assertExactJson(['state' => 'waiting', 'page' => 'https://hub.test/players/bar/4001']);
        $this->claim(self::STRANGER)->assertJson(['state' => 'waiting']);

        $this->assertSame([[self::ALICE, 'approved'], [self::STRANGER, 'open']], $this->claims());
        $this->flushSession()->get(self::PAGE)->assertSeeText('Alice H');
        $this->as(self::MODERATOR)->get('/moderation/ownership?kind=player')->assertOk()
            ->assertSeeText('Asked by Stranger')->assertSeeText('Owned by Alice H. Approving takes it from them.')
            ->assertSeeText('Approve and replace Alice H');

        $this->decide(self::STRANGER, true);

        $this->assertSame([[self::ALICE, 'removed'], [self::STRANGER, 'approved']], $this->claims());
        $this->flushSession()->get(self::PAGE)->assertSee('href="/profile/'.self::STRANGER.'"', false);
        $this->claim(self::ALICE)->assertJson(['state' => 'waiting']);
    }

    public function test_the_replace_warning_compares_accounts_not_names(): void
    {
        $this->claim(self::ALICE);
        $this->claim(self::STRANGER);
        // The asker's name is kept from when they asked, so the holder can since have taken it.
        DB::table('profile')->where('user_id', self::STRANGER)->update(['display_name' => 'Somebody']);
        DB::table('profile')->where('user_id', self::ALICE)->update(['display_name' => 'Stranger']);

        $this->as(self::MODERATOR)->get('/moderation/ownership?kind=player')->assertSeeText('Asked by Stranger')
            ->assertSeeText('Approve and replace Stranger');
    }

    public function test_a_declined_claim_changes_nothing_and_only_moderators_decide(): void
    {
        $this->claim(self::ALICE);
        $this->claim(self::STRANGER);

        $this->decide(self::STRANGER, true, self::STRANGER);
        $this->decide(self::STRANGER, true, self::ALICE);
        $this->assertSame([[self::ALICE, 'approved'], [self::STRANGER, 'open']], $this->claims());

        $this->decide(self::STRANGER, false);
        $this->assertSame([[self::ALICE, 'approved'], [self::STRANGER, 'declined']], $this->claims());
        $this->flushSession()->get(self::PAGE)->assertSee('href="/profile/'.self::ALICE.'"', false);
    }

    public function test_a_hidden_page_shows_nothing_but_that_it_is_hidden(): void
    {
        $this->claim(self::ALICE);
        $this->save(self::ALICE, ['hide_page' => '1', 'show_owner' => '1'])->assertRedirect(self::PAGE);
        $this->assertSame([true, false, true], $this->settings());

        $hidden = $this->flushSession()->get(self::PAGE)->assertOk()->assertSeeText('This player hid their page.')
            ->assertSee('<meta name="robots" content="noindex">', false);
        foreach (['Alice', 'OldName', 'Beyond All Reason', self::ALICE, '/replays/'] as $secret) {
            $hidden->assertDontSee($secret, false);
        }
        $this->as(self::STRANGER)->get(self::PAGE)->assertSeeText('This player hid their page.')->assertDontSee('Remove the claim');
        $this->flushSession()->get('/players/lookup?host='.self::HOST.'&port=8200&account=4001')->assertRedirect(self::PAGE);
        // The owner still sees it all, and can show it again.
        $this->as(self::ALICE)->get(self::PAGE)->assertOk()->assertSeeText('Your page is hidden.')->assertSeeText('OldName');
    }

    public function test_a_hidden_player_drops_out_of_links_lists_and_search_but_not_out_of_replays(): void
    {
        $this->claim(self::ALICE);
        $this->save(self::ALICE, ['hide_page' => '1']);

        // Teammate and opponent lists: names stay, only the hidden page's link goes.
        $this->assertSame([$this->game => [1 => '/players/bar/4002']], Players::links([$this->game]));
        $this->flushSession()->get('/replays/'.$this->game)->assertOk()->assertSeeText('OldName')
            ->assertDontSee('href="'.self::PAGE.'"', false)->assertSee('href="/players/bar/4002"', false);
        $this->flushSession()->get('/replays')->assertOk()->assertSeeText('OldName')->assertDontSee('href="'.self::PAGE.'"', false);
        $this->flushSession()->get('/players')->assertOk()->assertSeeText('Bob')->assertDontSeeText('Alice')->assertDontSee('href="'.self::PAGE.'"', false);
        $this->flushSession()->get('/players?q=alice')->assertOk()->assertSeeText('No player has used a name containing "alice".');
        $this->flushSession()->get('/replays?server=bar&account=4001')->assertOk()->assertSeeText('This player hid their page')
            ->assertDontSee('href="/replays/'.$this->game.'"', false);
    }

    public function test_hidden_old_names_leave_the_page_and_the_search(): void
    {
        $this->claim(self::ALICE);
        $this->flushSession()->get(self::PAGE)->assertSeeText('Other names')->assertSeeText('OldName');
        $this->flushSession()->get('/players?q=oldname')->assertSee('href="'.self::PAGE.'"', false);

        $this->save(self::ALICE, ['hide_names' => '1', 'show_owner' => '1'])->assertRedirect(self::PAGE);

        $this->flushSession()->get(self::PAGE)->assertOk()->assertSeeText('Alice')->assertDontSeeText('Other names');
        $this->flushSession()->get('/players?q=oldname')->assertDontSee('href="'.self::PAGE.'"', false);
        $this->flushSession()->get('/players?q=alice')->assertSee('href="'.self::PAGE.'"', false);
        $this->as(self::ALICE)->get(self::PAGE)->assertSeeText('Other names');
    }

    public function test_the_claimant_can_turn_off_the_profile_link(): void
    {
        $this->claim(self::ALICE);
        $this->save(self::ALICE, [])->assertRedirect(self::PAGE);

        $this->assertSame([false, false, false], $this->settings());
        $this->flushSession()->get(self::PAGE)->assertSeeText('Claimed by its player')->assertDontSee('/profile/'.self::ALICE, false)->assertDontSeeText('Alice H');
    }

    public function test_only_the_claimant_changes_the_settings(): void
    {
        $this->claim(self::ALICE);
        $this->claim(self::STRANGER);
        $before = $this->settings();

        $this->flushSession()->post(self::PAGE.'/claim', ['hide_page' => '1'])->assertRedirect('/sign-in?next='.rawurlencode(self::PAGE));
        $this->save(self::STRANGER, ['hide_page' => '1'])->assertForbidden();
        $this->save(self::MODERATOR, ['hide_page' => '1'])->assertForbidden();
        $this->as(self::ALICE)->post('/players/bar/4002/claim', ['hide_page' => '1'])->assertForbidden();
        $this->as(self::ALICE)->post('/players/nope/4001/claim', ['hide_page' => '1'])->assertNotFound();

        $this->assertSame($before, $this->settings());
        $this->as(self::STRANGER)->get(self::PAGE)->assertDontSee('Save settings')->assertDontSee('Remove');
    }

    public function test_the_claimant_removes_their_claim_and_nobody_else_but_a_moderator_can(): void
    {
        $this->claim(self::ALICE);
        $this->save(self::ALICE, ['hide_page' => '1']);

        $this->flushSession()->post(self::PAGE.'/claim/remove')->assertRedirect('/sign-in?next='.rawurlencode(self::PAGE));
        $this->as(self::STRANGER)->post(self::PAGE.'/claim/remove')->assertForbidden();
        $this->assertSame([[self::ALICE, 'approved']], $this->claims());

        $this->as(self::ALICE)->get(self::PAGE)->assertSee('Remove my claim');
        $this->as(self::ALICE)->post(self::PAGE.'/claim/remove')->assertRedirect(self::PAGE);

        $this->assertSame([[self::ALICE, 'removed']], $this->claims());
        $this->flushSession()->get(self::PAGE)->assertOk()->assertSeeText('Alice')->assertDontSeeText('Claimed by');
        $this->as(self::ALICE)->post(self::PAGE.'/claim/remove')->assertNotFound();
    }

    public function test_a_moderator_removes_a_claim_from_the_hidden_page(): void
    {
        $this->claim(self::ALICE);
        $this->save(self::ALICE, ['hide_page' => '1']);

        $this->as(self::MODERATOR)->get(self::PAGE)->assertSeeText('This player hid their page.')->assertSee('Remove the claim');
        $this->as(self::MODERATOR)->post(self::PAGE.'/claim/remove')->assertRedirect(self::PAGE);

        $this->assertSame([[self::ALICE, 'removed']], $this->claims());
        $this->assertSame(self::MODERATOR, DB::table('player_claim')->value('decided_by'));
        $this->flushSession()->get(self::PAGE)->assertOk()->assertSeeText('OldName');
        $this->assertSame([0 => self::PAGE, 1 => '/players/bar/4002'], Players::links([$this->game])[$this->game]);
    }

    public function test_a_waiting_claim_counts_on_the_moderation_bar_and_the_claim_routes_answer_a_preflight(): void
    {
        $this->claim(self::ALICE);
        $this->claim(self::STRANGER);

        // The first claim is approved at once, so one waits.
        $page = $this->as(self::MODERATOR)->get('/moderation/ownership')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('#>Ownership<span[^>]*>1<span#', $page);
        $this->call('OPTIONS', '/api/v1/players/claims')->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
    }

    public function test_the_developers_page_describes_the_claim(): void
    {
        $this->flushSession()->get('/developers')->assertOk()->assertSee('id="player-claims"', false)
            ->assertSeeText('POST /api/v1/players/claims')->assertSeeText('The hub does not know a lobby server at that address.');
    }

    public function test_removing_the_server_removes_its_claims(): void
    {
        $this->claim(self::ALICE);
        $this->save(self::ALICE, ['hide_page' => '1']);

        $this->assertTrue(LobbyServers::delete($this->serverId));

        $this->assertSame(0, DB::table('player_claim')->count());
    }
}
