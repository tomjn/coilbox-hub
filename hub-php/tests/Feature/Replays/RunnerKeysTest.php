<?php

namespace Tests\Feature\Replays;

use App\Auth\HubAccounts;
use App\Domain\Replays\AutohostKeys;
use App\Domain\Replays\ReplaySeeders;
use App\Domain\Replays\RunnerKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Moderation\ModerationTestCase;

/** A runner key lets a replay runner take work and send its results (replay runner queue). */
class RunnerKeysTest extends ModerationTestCase
{
    use RefreshDatabase;

    private const GAME_ID = '9cf5d76a4468b019403831ac99faf0f7';

    private const USER = '11111111-1111-1111-1111-111111111111';

    private const OTHER_USER = '33333333-3333-4333-8333-333333333333';

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        DB::table('auth_user')->whereIn('id', [self::USER, self::OTHER_USER])->delete();
        foreach ([self::USER, self::OTHER_USER] as $id) {
            DB::table('auth_user')->insert([
                'id' => $id, 'email' => $id.'@example.test', 'email_confirmed_at' => '2026-01-01 00:00:00.000000',
                'app_metadata' => '{}', 'user_metadata' => '{}', 'is_anonymous' => false,
                'created_at' => '2026-01-01 00:00:00.000000', 'copied_at' => '2026-11-19 00:00:00.000000', 'copy_hash' => str_repeat('0', 40),
            ]);
        }
    }

    /** @param array<string, mixed> $body */
    private function send(string $key, string $path, array $body): TestResponse
    {
        return $this->call('POST', $path, [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$key, 'CONTENT_TYPE' => 'application/json'], json_encode($body));
    }

    private function analysis(string $key): TestResponse
    {
        return $this->send($key, '/api/v1/replays/'.self::GAME_ID.'/analyses', ['logger_version' => 9, 'events' => '{"t":1}']);
    }

    private function track(string $key): TestResponse
    {
        return $this->send($key, '/api/v1/replays/'.self::GAME_ID.'/tracks/uploads', [
            'format_version' => 1, 'sha256' => str_repeat('a', 64), 'size' => 100, 'recorder_version' => 5,
        ]);
    }

    public function test_a_runner_key_is_shown_once_and_only_its_hash_is_kept(): void
    {
        $key = RunnerKeys::create(self::USER, 'attic-1');

        $this->assertStringStartsWith('cbrn_', $key);
        $this->assertTrue(RunnerKeys::isKey($key));
        $this->assertSame(1, DB::table('runner_key')->count());
        $row = (array) DB::table('runner_key')->first();
        $this->assertSame(hash('sha256', $key), $row['key_hash']);
        $this->assertNotContains($key, array_values($row));
        $this->assertSame(['attic-1'], array_column(RunnerKeys::of(self::USER), 'label'));
    }

    public function test_a_runner_key_is_taken_on_the_analysis_and_track_routes(): void
    {
        $key = RunnerKeys::create(self::USER, 'attic-1');

        $this->analysis($key)->assertStatus(404)->assertJsonPath('reason', 'not_listed');
        $this->track($key)->assertStatus(404)->assertJsonPath('reason', 'not_listed');
        $this->assertNotNull(DB::table('runner_key')->value('last_used_at'));
    }

    public function test_an_autohost_key_is_taken_on_the_analysis_and_track_routes(): void
    {
        ReplaySeeders::grant(self::USER, self::MODERATOR);
        $key = AutohostKeys::create(self::USER, 'SF autohost 1', self::MODERATOR);

        $this->analysis($key)->assertStatus(404)->assertJsonPath('reason', 'not_listed');
        $this->track($key)->assertStatus(404)->assertJsonPath('reason', 'not_listed');
    }

    public function test_a_runner_key_is_refused_on_a_route_outside_runner_work(): void
    {
        $key = RunnerKeys::create(self::USER, 'attic-1');

        $this->send($key, '/api/v1/replays/uploads', ['game_id' => self::GAME_ID, 'sha256' => str_repeat('a', 64), 'size' => 100])
            ->assertStatus(401);
        $this->call('GET', '/api/v1/profile', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$key])->assertStatus(401);
    }

    public function test_a_revoked_key_and_another_accounts_revoke_are_refused(): void
    {
        $key = RunnerKeys::create(self::USER, 'attic-1');
        $id = (string) DB::table('runner_key')->value('id');

        $this->assertFalse(RunnerKeys::revoke(self::OTHER_USER, $id));
        $this->analysis($key)->assertStatus(404);

        $this->assertTrue(RunnerKeys::revoke(self::USER, $id));
        $this->analysis($key)->assertStatus(401);
    }

    public function test_a_banned_accounts_runner_key_stops_working(): void
    {
        $key = RunnerKeys::create(self::USER, 'attic-1');

        HubAccounts::ban(self::USER, HubAccounts::banEnd(null));

        $this->analysis($key)->assertStatus(401);
        $this->assertNull(RunnerKeys::use($key));
    }
}
