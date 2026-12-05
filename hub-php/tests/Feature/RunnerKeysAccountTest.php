<?php

namespace Tests\Feature;

use App\Domain\Replays\RunnerKeys;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Making and revoking replay runner keys on `/account`. */
class RunnerKeysAccountTest extends TestCase
{
    use RefreshDatabase;

    private const OTHER = 'user-2';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
    }

    private function signedIn(): static
    {
        return $this->signedInAs('user-1');
    }

    private function fakeUser(): void
    {
        $this->hubToken('user-1');
        $now = '2026-01-01 00:00:00.000000';
        foreach ([1, 2] as $i) {
            DB::table('auth_identity')->insert(['id' => "id-$i", 'user_id' => 'user-1', 'provider' => 'discord', 'provider_id' => "d$i", 'identity_data' => '{}', 'created_at' => $now]);
        }
        DB::table('profile')->insert(['user_id' => 'user-1', 'display_name' => 'Tom', 'created_at' => $now, 'updated_at' => $now]);
    }

    public function test_making_a_key_shows_it_once(): void
    {
        $this->fakeUser();

        $this->signedIn()->post('/account/runner-keys', ['label' => 'attic-1'])->assertRedirect('/account#runner-keys');

        $this->signedIn()->get('/account')->assertOk()
            ->assertSee('cbrn_', false)->assertSee('attic-1')
            ->assertSee('Copy this key now. The hub does not keep it and cannot show it again.');
        $this->signedIn()->get('/account')->assertOk()
            ->assertSee('attic-1')->assertDontSee('cbrn_', false);
    }

    public function test_a_blank_or_long_label_makes_no_key(): void
    {
        $this->fakeUser();

        foreach (['', '   ', str_repeat('x', 101)] as $label) {
            $this->signedIn()->post('/account/runner-keys', ['label' => $label])
                ->assertRedirect('/account#runner-keys')->assertSessionMissing('runner_key');
            $this->assertSame(0, DB::table('runner_key')->count());
            $this->signedIn()->get('/account')->assertSee('Give the key a name of up to 100 characters.');
        }
    }

    public function test_revoking_deletes_only_your_own_key(): void
    {
        $this->fakeUser();
        $this->hubToken(self::OTHER);
        RunnerKeys::create(self::OTHER, 'theirs');
        RunnerKeys::create('user-1', 'mine');
        $theirs = (string) DB::table('runner_key')->where('user_id', self::OTHER)->value('id');
        $mine = (string) DB::table('runner_key')->where('user_id', 'user-1')->value('id');

        $this->signedIn()->post('/account/runner-keys/revoke', ['id' => $theirs])->assertRedirect('/account#runner-keys');
        $this->assertSame(2, DB::table('runner_key')->count());

        $this->signedIn()->post('/account/runner-keys/revoke', ['id' => $mine])->assertRedirect('/account#runner-keys');
        $this->assertSame([self::OTHER], DB::table('runner_key')->pluck('user_id')->all());
    }

    public function test_signed_out_visitors_cannot_make_a_key(): void
    {
        $this->post('/account/runner-keys', ['label' => 'attic-1'])->assertRedirect('/publish');

        $this->assertSame(0, DB::table('runner_key')->count());
    }

    public function test_signed_out_visitors_cannot_revoke_a_key(): void
    {
        $this->hubToken(self::OTHER);
        RunnerKeys::create(self::OTHER, 'theirs');

        $this->post('/account/runner-keys/revoke', ['id' => (string) DB::table('runner_key')->value('id')])->assertRedirect('/publish');

        $this->assertSame(1, DB::table('runner_key')->count());
    }

    public function test_deleting_the_account_deletes_its_keys_claims_and_failures(): void
    {
        $this->fakeUser();
        $this->hubToken(self::OTHER);
        $game = ['a' => str_repeat('a', 32), 'b' => str_repeat('b', 32)];
        foreach (['user-1' => 'a', self::OTHER => 'b'] as $user => $letter) {
            RunnerKeys::create($user, 'key');
            DB::table('replay_work_claim')->insert([
                'game_id' => $game[$letter], 'id' => $user === 'user-1' ? '55555555-5555-4555-8555-555555555555' : '66666666-6666-4666-8666-666666666666',
                'user_id' => $user, 'runner' => 'attic-1', 'platform' => 'amd64-linux', 'logger_version' => 9, 'recorder_version' => 5,
                'need' => 'analysis', 'claimed_at' => '2020-01-01 00:00:00.000000', 'expires_at' => '2099-01-01 00:00:00.000000',
            ]);
            DB::table('replay_work_failure')->insert([
                'game_id' => $game[$letter], 'user_id' => $user, 'runner' => 'attic-1', 'platform' => 'amd64-linux', 'logger_version' => 9,
                'recorder_version' => 5, 'reason' => 'crashed', 'detail' => null, 'failed_at' => '2020-01-01 00:00:00.000000',
            ]);
        }

        $this->signedIn()->post('/account/delete', ['confirm' => 'Tom'])->assertRedirect('/?deleted=1');

        foreach (['runner_key', 'replay_work_claim', 'replay_work_failure'] as $table) {
            $this->assertSame([self::OTHER], DB::table($table)->pluck('user_id')->all(), $table);
        }
    }
}
