<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\RunnerKeys;
use App\Domain\Replays\RunnerLogins;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** A runner signs in from its terminal and its owner approves it on `/add-runner` (#892). */
class RunnerLoginTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 'user-1';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        config(['app.url' => 'https://hub.test']);
    }

    /** @param array<string, mixed>|string $body */
    private function api(string $path, array|string $body, string $ip = '203.0.113.7'): TestResponse
    {
        return $this->call('POST', '/api/v1/runner/'.$path, [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $ip,
        ], is_string($body) ? $body : json_encode($body));
    }

    /** @param array<string, mixed> $over */
    private function start(array $over = []): TestResponse
    {
        return $this->api('logins', ['runner' => 'attic-1', 'platform' => 'arm64-linux', 'logger_version' => 9, 'recorder_version' => 5, ...$over]);
    }

    /** @return array{device_code: string, user_code: string} */
    private function started(array $over = []): array
    {
        return $this->start($over)->assertStatus(201)->json('login');
    }

    private function token(string $deviceCode): TestResponse
    {
        return $this->api('logins/token', ['device_code' => $deviceCode]);
    }

    private function owner(string $userId = self::OWNER): static
    {
        return $this->signedInAs($userId);
    }

    /** Types the code on the page, then answers. */
    private function answer(string $userCode, string $answer, string $userId = self::OWNER): TestResponse
    {
        $this->owner($userId)->post('/add-runner', ['code' => $userCode])->assertRedirect('/add-runner');

        return $this->owner($userId)->post('/add-runner/answer', ['answer' => $answer]);
    }

    public function test_starting_a_login_answers_the_codes(): void
    {
        $response = $this->start()->assertStatus(201)->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Access-Control-Allow-Origin', '*');

        $login = $response->json('login');
        $this->assertSame(['device_code', 'user_code', 'verification_url', 'expires_in', 'interval'], array_keys($login));
        $this->assertMatchesRegularExpression('/^[BCDFGHJKLMNPQRSTVWXZ]{4}-[BCDFGHJKLMNPQRSTVWXZ]{4}$/', $login['user_code']);
        $this->assertSame('https://hub.test/add-runner', $login['verification_url']);
        $this->assertSame(900, $login['expires_in']);
        $this->assertSame(5, $login['interval']);

        $row = DB::table('runner_login')->first();
        $this->assertSame(hash('sha256', $login['device_code']), $row->device_hash);
        $this->assertSame(str_replace('-', '', $login['user_code']), $row->user_code);
        $this->assertSame(['attic-1', 'arm64-linux', 9, 5], [$row->runner, $row->platform, (int) $row->logger_version, (int) $row->recorder_version]);
    }

    public function test_a_bad_body_is_refused_with_the_claim_rules(): void
    {
        $this->api('logins', '[1]')->assertStatus(400)->assertJsonPath('reason', 'bad_request');
        $this->start(['runner' => ''])->assertStatus(400)
            ->assertJson(['error' => 'runner must be text of 1 to 100 characters, with no control characters.', 'reason' => 'bad_request']);
        $this->start(['platform' => 'amd64-amiga'])->assertStatus(400)->assertJsonPath('reason', 'bad_request');
        $this->start(['logger_version' => '9'])->assertStatus(400)->assertJsonPath('error', 'logger_version must be a whole number, at least 1.');
        $this->start(['recorder_version' => 4294967296])->assertStatus(400)->assertJsonPath('reason', 'bad_request');
        $this->assertSame(0, DB::table('runner_login')->count());
    }

    public function test_an_outdated_runner_is_turned_away_before_any_login(): void
    {
        foreach ([['logger_version' => 8], ['recorder_version' => 4]] as $over) {
            $this->start($over)->assertStatus(409)->assertExactJson([
                'error' => 'This runner is out of date. Update it to take work.', 'reason' => 'outdated',
                'logger_version' => 9, 'recorder_version' => 5,
            ]);
        }
        $this->assertSame(0, DB::table('runner_login')->count());
        // The released runner-v0.1.0 is on the minimums.
        $this->start(['logger_version' => 9, 'recorder_version' => 5])->assertStatus(201);
    }

    public function test_one_address_starts_at_most_30_logins_in_five_minutes(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->start()->assertStatus(201);
        }

        $this->start()->assertStatus(429)->assertJsonPath('reason', 'too_many_requests')
            ->assertHeader('Retry-After')->assertHeader('Access-Control-Allow-Origin', '*');
        $this->api('logins', ['runner' => 'x', 'platform' => 'arm64-linux', 'logger_version' => 9, 'recorder_version' => 5], '198.51.100.1')
            ->assertStatus(201);
    }

    public function test_asking_without_a_device_code_is_a_bad_request(): void
    {
        $this->api('logins/token', '{}')->assertStatus(400)->assertJsonPath('reason', 'bad_request');
        $this->api('logins/token', ['device_code' => 12])->assertStatus(400)->assertJsonPath('reason', 'bad_request');
        $this->api('logins/token', 'not json')->assertStatus(400)->assertJsonPath('reason', 'bad_request');
    }

    public function test_an_unknown_or_expired_device_code_is_expired(): void
    {
        $this->token('nothing')->assertStatus(404)->assertJsonPath('reason', 'expired');

        $login = $this->started();
        $this->travel(901)->seconds();
        $this->token($login['device_code'])->assertStatus(404)->assertJsonPath('reason', 'expired');
    }

    public function test_a_waiting_login_is_pending_and_asking_too_soon_is_refused(): void
    {
        $login = $this->started();

        $this->token($login['device_code'])->assertStatus(202)->assertExactJson(['state' => 'pending'])
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->token($login['device_code'])->assertStatus(429)->assertJsonPath('reason', 'too_many_requests')->assertHeader('Retry-After');

        $this->travel(5)->seconds();
        $this->token($login['device_code'])->assertStatus(202);
    }

    public function test_an_approved_login_hands_over_one_key_once(): void
    {
        $login = $this->started();

        $this->answer(strtolower($login['user_code']), 'approve')->assertRedirect('/add-runner');
        $this->owner()->get('/add-runner')->assertOk()->assertSee('Runner attic-1 is added to your account.');

        $key = $this->token($login['device_code'])->assertStatus(200)->json('key');
        $this->assertStringStartsWith('cbrn_', $key);
        $this->token($login['device_code'])->assertStatus(404)->assertJsonPath('reason', 'expired');

        $row = RunnerKeys::use($key);
        $this->assertSame([self::OWNER, 'attic-1'], [$row->user_id, $row->label]);
        $this->assertSame(0, DB::table('runner_login')->count());
        $this->travel(5)->seconds();
        $this->token($login['device_code'])->assertStatus(404)->assertJsonPath('reason', 'expired');
    }

    public function test_only_one_of_two_requests_for_the_same_key_wins(): void
    {
        $login = $this->started();
        $this->answer($login['user_code'], 'approve');

        $this->assertNotNull(RunnerLogins::handOver($login['device_code']));
        $this->assertNull(RunnerLogins::handOver($login['device_code']));
        $this->assertSame(1, DB::table('runner_key')->count());
    }

    public function test_a_refused_login_is_denied(): void
    {
        $login = $this->started();

        $this->answer($login['user_code'], 'refuse')->assertRedirect('/add-runner');
        $this->owner()->get('/add-runner')->assertOk()->assertSee('You refused runner attic-1.');

        $this->token($login['device_code'])->assertStatus(403)->assertJsonPath('reason', 'denied');
        $this->assertSame(0, DB::table('runner_key')->count());
    }

    public function test_a_login_is_answered_once(): void
    {
        $login = $this->started();
        $this->answer($login['user_code'], 'refuse');

        $this->owner()->post('/add-runner/answer', ['answer' => 'approve'])->assertRedirect('/add-runner');
        $this->owner()->post('/add-runner', ['code' => $login['user_code']])->assertRedirect('/add-runner');
        $this->owner()->post('/add-runner/answer', ['answer' => 'approve'])->assertRedirect('/add-runner');

        $this->assertSame('denied', DB::table('runner_login')->value('state'));
        $this->token($login['device_code'])->assertStatus(403);
    }

    public function test_only_an_active_account_can_approve(): void
    {
        $login = $this->started();
        $this->hubToken('banned');
        DB::table('auth_user')->where('id', 'banned')->update(['banned_until' => '2099-01-01 00:00:00.000000']);
        $id = (string) DB::table('runner_login')->value('id');

        $this->assertFalse(RunnerLogins::answer($id, 'banned', true));
        $this->assertSame('pending', DB::table('runner_login')->value('state'));
        $this->token($login['device_code'])->assertStatus(202);
    }

    public function test_a_deleted_account_gets_no_key(): void
    {
        $login = $this->started();
        $this->answer($login['user_code'], 'approve');
        DB::table('auth_user')->where('id', self::OWNER)->delete();

        $this->token($login['device_code'])->assertStatus(404)->assertJsonPath('reason', 'expired');
        $this->assertSame(0, DB::table('runner_key')->count());
    }

    public function test_deleting_the_account_deletes_its_logins(): void
    {
        $mine = $this->started();
        $theirs = $this->started(['runner' => 'cellar']);
        $this->answer($mine['user_code'], 'approve');
        $this->answer($theirs['user_code'], 'approve', 'user-2');

        RunnerLogins::forgetAccount(self::OWNER);

        $this->assertSame(['user-2'], DB::table('runner_login')->pluck('user_id')->all());
    }

    public function test_pruning_deletes_only_logins_that_ran_out(): void
    {
        $this->started();
        $this->travel(600)->seconds();
        $this->started(['runner' => 'newer']);
        $this->travel(301)->seconds();

        RunnerLogins::prune();

        $this->assertSame(['newer'], DB::table('runner_login')->pluck('runner')->all());
    }

    public function test_both_routes_answer_options(): void
    {
        foreach (['logins', 'logins/token'] as $path) {
            $this->call('OPTIONS', '/api/v1/runner/'.$path)->assertStatus(204)->assertHeader('Access-Control-Allow-Origin', '*');
        }
    }

    public function test_a_signed_out_visitor_is_sent_to_sign_in_and_back(): void
    {
        $this->get('/add-runner')->assertRedirect('/sign-in?next=%2Fadd-runner');
        $this->post('/add-runner', ['code' => 'BCDF-GHJK'])->assertRedirect('/sign-in?next=%2Fadd-runner');
        $this->post('/add-runner/answer', ['answer' => 'approve'])->assertRedirect('/sign-in?next=%2Fadd-runner');
    }

    public function test_the_page_asks_for_the_code_then_shows_the_runner(): void
    {
        $login = $this->started(['runner' => '<b>attic</b>', 'platform' => 'amd64-windows', 'logger_version' => 11, 'recorder_version' => 6]);

        $this->owner()->get('/add-runner')->assertOk()->assertSee('Enter the code your runner shows');
        $typed = ' '.strtolower(substr($login['user_code'], 0, 2)).' '.substr($login['user_code'], 2);
        $this->owner()->post('/add-runner', ['code' => $typed])->assertRedirect('/add-runner');

        $this->owner()->get('/add-runner')->assertOk()
            ->assertSee('Add runner &lt;b&gt;attic&lt;/b&gt; to your account?', false)
            ->assertDontSee('<b>attic</b>', false)
            ->assertSee('amd64-windows')->assertSee('Logger version 11')->assertSee('recorder version 6')
            ->assertSee('Approve only a runner you started yourself')
            ->assertSee('Approve')->assertSee('Refuse');
    }

    public function test_a_wrong_code_and_a_code_that_ran_out_get_the_same_message(): void
    {
        $login = $this->started();
        $message = 'That code is wrong or has run out.';

        $this->owner()->post('/add-runner', ['code' => 'BCDF-GHJK'])->assertRedirect('/add-runner');
        $this->owner()->get('/add-runner')->assertSee($message);

        $this->travel(901)->seconds();
        $this->owner()->post('/add-runner', ['code' => $login['user_code']])->assertRedirect('/add-runner');
        $this->owner()->get('/add-runner')->assertSee($message)->assertDontSee('Add runner attic-1');
    }

    public function test_a_code_that_ran_out_after_it_was_typed_cannot_be_approved(): void
    {
        $login = $this->started();
        $this->owner()->post('/add-runner', ['code' => $login['user_code']]);
        $this->travel(901)->seconds();

        $this->owner()->post('/add-runner/answer', ['answer' => 'approve'])->assertRedirect('/add-runner');
        $this->owner()->get('/add-runner')->assertSee('That code is wrong or has run out.');
        $this->assertSame('pending', DB::table('runner_login')->value('state'));
    }

    public function test_one_account_tries_at_most_30_codes_in_five_minutes(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->owner()->post('/add-runner', ['code' => 'BCDF-GHJK'])->assertRedirect('/add-runner');
        }

        $this->owner()->post('/add-runner', ['code' => 'BCDF-GHJK'])->assertStatus(429);
    }

    public function test_the_account_page_points_to_login(): void
    {
        $this->hubToken(self::OWNER);
        $now = '2026-01-01 00:00:00.000000';
        DB::table('auth_identity')->insert(['id' => 'id-1', 'user_id' => self::OWNER, 'provider' => 'discord', 'provider_id' => 'd1', 'identity_data' => '{}', 'created_at' => $now]);
        DB::table('profile')->insert(['user_id' => self::OWNER, 'display_name' => 'Tom', 'created_at' => $now, 'updated_at' => $now]);

        $this->owner()->get('/account')->assertOk()->assertSee('coilbox-runner login')->assertSee('Make a key');
    }
}
