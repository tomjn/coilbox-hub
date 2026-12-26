<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\AutohostKeys;
use App\Domain\Replays\ReplayModeration;
use App\Domain\Replays\ReplaySeeders;
use App\Domain\Replays\RunnerKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SeedsRunnerReplays;
use Tests\Feature\Moderation\ModerationTestCase;

/** A runner claims a replay, keeps it with renew, and ends it with done or fail. */
class RunnerWorkTest extends ModerationTestCase
{
    use RefreshDatabase, SeedsRunnerReplays;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRunnerReplays();
        RateLimiter::clear('runner-claim|'.self::ALICE);
        RateLimiter::clear('runner-claim|'.self::BOB);
    }

    protected function tearDown(): void
    {
        RateLimiter::clear('runner-claim|'.self::ALICE);
        RateLimiter::clear('runner-claim|'.self::BOB);
        parent::tearDown();
    }

    /** @param array<string, mixed> $body */
    private function send(string $token, string $path, array|string $body): TestResponse
    {
        return $this->call('POST', '/api/v1/runner/'.$path, [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json',
        ], is_string($body) ? $body : json_encode($body));
    }

    /** @param array<string, mixed> $over */
    private function claim(array $over = [], string $user = self::ALICE): TestResponse
    {
        return $this->claimWith($this->hubToken($user), $over);
    }

    /** @param array<string, mixed> $over */
    private function claimWith(string $token, array $over = []): TestResponse
    {
        return $this->send($token, 'claims', [
            'runner' => 'attic-1', 'platform' => 'amd64-linux', 'logger_version' => 9, 'recorder_version' => 5, 'track_format' => 1,
            ...$over,
        ]);
    }

    /** @param array<string, mixed> $body */
    private function act(string $action, string $id, string $user = self::ALICE, array $body = []): TestResponse
    {
        return $this->send($this->hubToken($user), 'claims/'.$id.'/'.$action, $body);
    }

    private function claimId(TestResponse $response): string
    {
        return (string) $response->assertStatus(201)->json('claim.id');
    }

    public function test_a_claim_answers_the_replay_and_reserves_it(): void
    {
        $this->listed($this->a, ['game_version' => 'test-28000-abc', 'map' => 'Supreme Isthmus v1.8']);

        $response = $this->claim()->assertStatus(201);
        $response->assertJsonPath('claim.need', 'analysis')
            ->assertJsonPath('claim.replay', [
                'game_id' => $this->a, 'url' => 'https://mirror.test/replays/'.$this->a.'.sdfz', 'sha256' => hash('sha256', $this->a),
                'size' => 1000, 'engine' => '2025.04.01', 'game' => 'SplinterFaction', 'game_version' => 'test-28000-abc',
                'map' => 'Supreme Isthmus v1.8', 'duration' => 600,
            ]);
        $this->assertEqualsWithDelta(time() + 900, $response->json('claim.expires_at'), 10);
        $response->assertJsonPath('claim.lease_seconds', 900);
        $this->assertSame(1, DB::table('replay_work_claim')->where('game_id', $this->a)->where('user_id', self::ALICE)->count());

        $this->claim()->assertStatus(204)->assertHeader('Retry-After', '300')->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Access-Control-Allow-Origin', '*');
        $this->assertSame('', $this->claim()->getContent());
    }

    public function test_an_account_is_limited_to_120_claims_in_five_minutes(): void
    {
        $token = $this->hubToken(self::ALICE);
        for ($i = 0; $i < 120; $i++) {
            $this->claimWith($token)->assertStatus(204);
        }

        $response = $this->claimWith($token)->assertStatus(429)->assertJsonPath('reason', 'too_many_requests')
            ->assertJsonStructure(['error'])->assertHeader('Access-Control-Allow-Origin', '*');
        $this->assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->claim([], self::BOB)->assertStatus(204);
        $this->call('POST', '/api/v1/runner/claims', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertStatus(401);
    }

    public function test_a_runner_below_a_minimum_version_is_told_to_update_to_the_minimums(): void
    {
        $this->listed($this->a);

        foreach ([['logger_version' => 8], ['recorder_version' => 4]] as $over) {
            $this->claim($over)->assertStatus(409)->assertExactJson([
                'error' => 'This runner is out of date. Update it to take work.', 'reason' => 'outdated',
                'logger_version' => 9, 'recorder_version' => 5,
            ]);
        }
        $this->claim(['logger_version' => 11, 'recorder_version' => 9])->assertStatus(201);
    }

    public function test_the_released_runner_claims_renews_finishes_and_fails_work_below_the_wanted_versions(): void
    {
        // runner-v0.1.0 is on logger 9 and recorder 5 and sends no stats version. The hub wants 11 and 12.
        $this->assertSame([11, 12, 9, 5], [
            config('hub.runners.logger_version'), config('hub.runners.recorder_version'),
            config('hub.runners.min_logger_version'), config('hub.runners.min_recorder_version'),
        ]);
        $this->listed($this->a);
        $this->listed($this->b);

        $first = $this->claim()->assertStatus(201)->assertJsonPath('claim.need', 'analysis');
        $this->act('renew', $this->claimId($first))->assertStatus(200);
        $this->act('done', $this->claimId($first))->assertStatus(204);

        $second = $this->claim()->assertStatus(201)->assertJsonPath('claim.need', 'analysis');
        $this->act('fail', $this->claimId($second), self::ALICE, ['reason' => 'no_map'])->assertStatus(204);
    }

    public function test_an_account_holds_no_more_than_open_claims_replays(): void
    {
        config(['hub.runners.open_claims' => 2]);
        foreach ([$this->a, $this->b, $this->c] as $gameId) {
            $this->listed($gameId);
        }

        $this->claim()->assertStatus(201);
        $this->claim(['runner' => 'attic-2'])->assertStatus(201);
        $this->claim()->assertStatus(409)->assertJsonPath('reason', 'too_many_claims')->assertHeader('Retry-After', '300');
        $this->claim([], self::BOB)->assertStatus(201);
    }

    public function test_a_claim_that_ran_out_does_not_count_towards_open_claims(): void
    {
        config(['hub.runners.open_claims' => 1]);
        $this->listed($this->a);
        $this->listed($this->b);
        DB::table('replay_work_claim')->insert([
            'game_id' => $this->a, 'id' => '55555555-5555-4555-8555-555555555555', 'user_id' => self::ALICE, 'runner' => 'attic-1',
            'platform' => 'amd64-linux', 'logger_version' => 9, 'recorder_version' => 5, 'need' => 'analysis',
            'claimed_at' => self::PAST, 'expires_at' => self::PAST,
        ]);

        $this->claim()->assertStatus(201);
    }

    public function test_renew_moves_the_expiry_and_a_lapsed_claim_taken_by_another_is_gone(): void
    {
        $this->listed($this->a);
        $id = $this->claimId($this->claim());

        DB::table('replay_work_claim')->where('id', $id)->update(['expires_at' => self::PAST]);
        $response = $this->act('renew', $id)->assertStatus(200)->assertJsonPath('claim.id', $id)->assertJsonPath('claim.need', 'analysis')
            ->assertJsonMissingPath('claim.replay');
        $this->assertSame(['id', 'need', 'expires_at', 'lease_seconds'], array_keys($response->json('claim')));
        $this->assertEqualsWithDelta(time() + 900, $response->json('claim.expires_at'), 10);
        $this->assertGreaterThan(gmdate('Y-m-d H:i:s'), (string) DB::table('replay_work_claim')->where('id', $id)->value('expires_at'));

        DB::table('replay_work_claim')->where('id', $id)->update(['expires_at' => self::PAST]);
        $this->claim([], self::BOB)->assertStatus(201);
        $this->act('renew', $id)->assertStatus(404)->assertJsonPath('reason', 'lapsed');
    }

    public function test_renew_does_not_depend_on_the_mirror(): void
    {
        $this->listed($this->a);
        $id = $this->claimId($this->claim());

        DB::table('mirror')->update(['healthy' => false]);

        $this->act('renew', $id)->assertStatus(200)->assertJsonPath('claim.id', $id);
    }

    public function test_a_claim_takes_over_a_row_whose_claim_ran_out(): void
    {
        $this->listed($this->a);
        $old = '55555555-5555-4555-8555-555555555555';
        DB::table('replay_work_claim')->insert([
            'game_id' => $this->a, 'id' => $old, 'user_id' => self::BOB, 'runner' => 'attic-2',
            'platform' => 'amd64-linux', 'logger_version' => 9, 'recorder_version' => 5, 'need' => 'analysis',
            'claimed_at' => self::PAST, 'expires_at' => self::PAST,
        ]);

        $id = $this->claimId($this->claim());

        $this->assertNotSame($old, $id);
        $rows = DB::table('replay_work_claim')->where('game_id', $this->a)->get();
        $this->assertCount(1, $rows);
        $this->assertSame([self::ALICE, $id, 'attic-1'], [$rows[0]->user_id, $rows[0]->id, $rows[0]->runner]);
        $this->act('renew', $old, self::BOB)->assertStatus(404)->assertJsonPath('reason', 'lapsed');
    }

    public function test_done_frees_the_replay(): void
    {
        $this->listed($this->a);
        $id = $this->claimId($this->claim());

        $this->act('done', $id)->assertStatus(204)->assertHeader('Access-Control-Allow-Origin', '*');
        $this->assertSame(0, DB::table('replay_work_claim')->count());
        $this->act('done', $id)->assertStatus(404)->assertJsonPath('reason', 'lapsed');
    }

    public function test_fail_keeps_the_reason_and_hides_the_replay_from_that_runner(): void
    {
        $this->listed($this->a);
        $id = $this->claimId($this->claim());

        $this->act('fail', $id, self::ALICE, ['reason' => 'no_map', 'detail' => 'x'])->assertStatus(204);

        $failure = DB::table('replay_work_failure')->first();
        $this->assertSame(
            [$this->a, self::ALICE, 'attic-1', 'amd64-linux', 9, 5, 'no_map', 'x'],
            [$failure->game_id, $failure->user_id, $failure->runner, $failure->platform, (int) $failure->logger_version, (int) $failure->recorder_version, $failure->reason, $failure->detail],
        );
        $this->assertSame(0, DB::table('replay_work_claim')->count());
        $this->claim()->assertStatus(204);
        $this->claim(['runner' => 'attic-2'])->assertStatus(201);
    }

    public function test_fail_cuts_a_long_detail_to_2000_characters(): void
    {
        $this->listed($this->a);
        $id = $this->claimId($this->claim());

        $this->act('fail', $id, self::ALICE, ['reason' => 'crashed', 'detail' => str_repeat('é', 3000)])->assertStatus(204);

        $this->assertSame(2000, mb_strlen((string) DB::table('replay_work_failure')->value('detail')));
    }

    public function test_fail_counts_a_line_break_in_the_detail_once(): void
    {
        $this->listed($this->a);
        $id = $this->claimId($this->claim());

        $this->act('fail', $id, self::ALICE, ['reason' => 'crashed', 'detail' => str_repeat("a\r\n", 1000)])->assertStatus(204);

        $this->assertSame(str_repeat("a\n", 1000), DB::table('replay_work_failure')->value('detail'));
    }

    public function test_fail_refuses_an_unknown_reason(): void
    {
        $this->listed($this->a);
        $id = $this->claimId($this->claim());

        $this->act('fail', $id, self::ALICE, ['reason' => 'bored'])->assertStatus(400)->assertJsonPath('reason', 'bad_request');
        $this->act('fail', $id, self::ALICE, ['reason' => 'crashed', 'detail' => 7])->assertStatus(400)->assertJsonPath('reason', 'bad_request');
        $this->assertSame(1, DB::table('replay_work_claim')->count());
        $this->assertSame(0, DB::table('replay_work_failure')->count());
    }

    public function test_another_accounts_claim_answers_lapsed(): void
    {
        $this->listed($this->a);
        $id = $this->claimId($this->claim());
        $before = (array) DB::table('replay_work_claim')->first();

        foreach (['renew' => [], 'done' => [], 'fail' => ['reason' => 'crashed']] as $action => $body) {
            $this->act($action, $id, self::BOB, $body)->assertStatus(404)->assertJsonPath('reason', 'lapsed');
        }
        $this->assertSame($before, (array) DB::table('replay_work_claim')->first());
        $this->assertSame(0, DB::table('replay_work_failure')->count());
    }

    public function test_an_id_that_is_not_a_uuid_answers_lapsed(): void
    {
        $this->act('renew', 'nope')->assertStatus(404)->assertJsonPath('reason', 'lapsed');
    }

    public function test_a_replay_taken_between_the_query_and_the_insert_goes_to_the_next(): void
    {
        $this->listed($this->a, ['started_at' => '2026-11-26 09:00:00']);
        $this->listed($this->b, ['started_at' => '2026-11-01 09:00:00']);
        DB::table('replay_work_claim')->insert([
            'game_id' => $this->a, 'id' => '55555555-5555-4555-8555-555555555555', 'user_id' => self::BOB, 'runner' => 'attic-2',
            'platform' => 'amd64-linux', 'logger_version' => 9, 'recorder_version' => 5, 'need' => 'analysis',
            'claimed_at' => self::PAST, 'expires_at' => self::FUTURE,
        ]);

        $this->claim()->assertStatus(201)->assertJsonPath('claim.replay.game_id', $this->b);

        DB::table('replay')->where('game_id', $this->b)->update(['state' => 'removed']);
        DB::table('replay_work_claim')->where('user_id', self::ALICE)->delete();
        $this->claim()->assertStatus(204);
    }

    public function test_a_replay_taken_after_the_query_but_before_the_insert_goes_to_the_next(): void
    {
        $this->listed($this->a, ['started_at' => '2026-11-26 09:00:00']);
        $this->listed($this->b, ['started_at' => '2026-11-01 09:00:00']);
        $taken = false;
        // The replay is read after the queue chose it and before the insert.
        DB::beforeExecuting(function (string $sql, array $bindings) use (&$taken): void {
            if ($taken || ! self::readsReplay($sql) || $bindings[0] !== $this->a) {
                return;
            }
            $taken = true;
            DB::table('replay_work_claim')->insert([
                'game_id' => $this->a, 'id' => '55555555-5555-4555-8555-555555555555', 'user_id' => self::BOB, 'runner' => 'attic-2',
                'platform' => 'amd64-linux', 'logger_version' => 9, 'recorder_version' => 5, 'need' => 'analysis',
                'claimed_at' => self::PAST, 'expires_at' => self::FUTURE,
            ]);
        });

        $this->claim()->assertStatus(201)->assertJsonPath('claim.replay.game_id', $this->b);
        $this->assertTrue($taken);
        $this->assertSame(self::BOB, DB::table('replay_work_claim')->where('game_id', $this->a)->value('user_id'));
    }

    public function test_a_replay_removed_after_the_query_is_not_claimed_and_the_next_one_is(): void
    {
        $this->listed($this->a, ['started_at' => '2026-11-26 09:00:00']);
        $this->listed($this->b, ['started_at' => '2026-11-01 09:00:00']);
        $removed = false;
        // A moderator removes the replay after the queue chose it and before it is read.
        DB::beforeExecuting(function (string $sql, array $bindings) use (&$removed): void {
            if ($removed || ! self::readsReplay($sql) || $bindings[0] !== $this->a) {
                return;
            }
            $removed = true;
            DB::table('replay')->where('game_id', $this->a)->update(['state' => 'removed']);
        });

        $this->claim()->assertStatus(201)->assertJsonPath('claim.replay.game_id', $this->b);
        $this->assertTrue($removed);
        $this->assertDatabaseMissing('replay_work_claim', ['game_id' => $this->a]);
    }

    /** Whether the query is the claim's read of one replay, on SQLite or MariaDB, which quote names differently. */
    private static function readsReplay(string $sql): bool
    {
        return str_contains(str_replace(['"', '`'], '', $sql), 'from replay where game_id = ?');
    }

    public function test_bad_requests_and_missing_keys_are_refused(): void
    {
        $this->call('POST', '/api/v1/runner/claims', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertStatus(401);

        $this->send($this->hubToken(self::ALICE), 'claims', '[]')->assertStatus(400)
            ->assertJsonPath('reason', 'bad_request')->assertJsonStructure(['error']);
    }

    public function test_a_runner_key_and_an_autohost_key_can_claim(): void
    {
        $this->listed($this->a);
        $this->listed($this->b);
        $this->hubToken(self::ALICE);
        $this->hubToken(self::BOB);
        $this->hubToken(self::MODERATOR);
        ReplaySeeders::grant(self::BOB, self::MODERATOR);

        $this->claimWith(RunnerKeys::create(self::ALICE, 'attic-1'))->assertStatus(201);
        $this->claimWith(AutohostKeys::create(self::BOB, 'SF autohost 1', self::MODERATOR))->assertStatus(201);

        $this->assertEqualsCanonicalizing(
            [self::ALICE, self::BOB],
            DB::table('replay_work_claim')->pluck('user_id')->all(),
        );
    }

    public function test_removing_a_replay_ends_its_claim_and_drops_its_failures(): void
    {
        $this->listed($this->a);
        $this->listed($this->b);
        $id = $this->claimId($this->claim());
        DB::table('replay_work_failure')->insert([
            ['game_id' => $this->a, 'user_id' => self::BOB, 'runner' => 'attic-2', 'platform' => 'amd64-linux', 'logger_version' => 9,
                'recorder_version' => 5, 'reason' => 'crashed', 'detail' => null, 'failed_at' => self::PAST],
            ['game_id' => $this->b, 'user_id' => self::BOB, 'runner' => 'attic-2', 'platform' => 'amd64-linux', 'logger_version' => 9,
                'recorder_version' => 5, 'reason' => 'crashed', 'detail' => null, 'failed_at' => self::PAST],
        ]);

        $this->assertTrue(ReplayModeration::remove($this->a, 'other', self::MODERATOR));

        $this->assertSame(0, DB::table('replay_work_claim')->where('game_id', $this->a)->count());
        $this->assertSame(0, DB::table('replay_work_failure')->where('game_id', $this->a)->count());
        $this->assertSame(1, DB::table('replay_work_failure')->where('game_id', $this->b)->count());
        $this->act('renew', $id)->assertStatus(404)->assertJsonPath('reason', 'lapsed');
        $this->act('done', $id)->assertStatus(404)->assertJsonPath('reason', 'lapsed');
    }

    public function test_the_claim_routes_answer_preflights(): void
    {
        $this->call('OPTIONS', '/api/v1/runner/claims')->assertStatus(204)->assertHeader('Access-Control-Allow-Origin', '*');
        $this->call('OPTIONS', '/api/v1/runner/claims/x/renew')->assertStatus(204);
        $this->call('OPTIONS', '/api/v1/runner/claims/x/done')->assertStatus(204);
        $this->call('OPTIONS', '/api/v1/runner/claims/x/fail')->assertStatus(204);
        $this->call('OPTIONS', '/api/v1/runner/claims/x/log')->assertStatus(204);
    }

    /** A replay with a kept analysis and a recorder 6 track, with the hub on recorder 6. */
    private function readyForStats(string $gameId): void
    {
        config(['hub.runners.recorder_version' => 6]);
        $this->listed($gameId);
        $this->analysed($gameId, 9);
        DB::table('replay_analysis')->where('game_id', $gameId)->update(['events' => "{\"t\":\"start\"}\n{\"t\":\"end\"}\n"]);
        $this->tracked($gameId, 6, 'listed', ['sha256' => hash('sha256', 'track '.$gameId), 'size' => 4321]);
    }

    /** @param array<string, mixed> $over */
    private function claimStats(array $over = [], string $user = self::ALICE): TestResponse
    {
        // A runner on stats version 2 is one behind the hub's 3, so these tests keep working when the hub learns a newer version.
        config(['hub.runners.stats_version' => 3]);

        return $this->claim(['recorder_version' => 6, 'stats_version' => 2, ...$over], $user);
    }

    private function log(string $id, string $user = self::ALICE): TestResponse
    {
        return $this->call('GET', '/api/v1/runner/claims/'.$id.'/log', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->hubToken($user)]);
    }

    public function test_a_stats_claim_gives_the_track_and_the_kept_log(): void
    {
        $this->readyForStats($this->a);

        $response = $this->claimStats()->assertStatus(201)->assertJsonPath('claim.need', 'stats');
        $id = (string) $response->json('claim.id');
        $response->assertJsonPath('claim.track', [
            'url' => 'https://mirror.test/tracks/'.$this->a.'.cbtrack', 'sha256' => hash('sha256', 'track '.$this->a), 'size' => 4321,
        ])->assertJsonPath('claim.log', [
            'url' => rtrim((string) config('app.url'), '/').'/api/v1/runner/claims/'.$id.'/log', 'logger_version' => 9,
        ]);
        $this->assertSame(
            [2, hash('sha256', 'track '.$this->a)],
            [(int) DB::table('replay_work_claim')->value('stats_version'), DB::table('replay_work_claim')->value('track_sha256')],
        );

        $log = $this->log($id)->assertStatus(200)->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame("{\"t\":\"start\"}\n{\"t\":\"end\"}\n", $log->getContent());
        $this->assertStringStartsWith('application/x-ndjson', (string) $log->headers->get('Content-Type'));
    }

    public function test_a_stats_claim_gives_the_logger_version_of_the_kept_log_not_the_runners(): void
    {
        // The kept log is from 10 and the runner on 9, so the runner cannot improve the analysis and is offered the stats.
        $this->readyForStats($this->a);
        DB::table('replay_analysis')->where('game_id', $this->a)->update(['logger_version' => 10]);

        $this->claimStats()->assertStatus(201)->assertJsonPath('claim.need', 'stats')
            ->assertJsonPath('claim.log.logger_version', 10);
    }

    public function test_a_claim_for_another_need_has_no_track_or_log(): void
    {
        $this->listed($this->a);

        $this->claimStats()->assertStatus(201)->assertJsonPath('claim.need', 'analysis')
            ->assertJsonMissingPath('claim.track')->assertJsonMissingPath('claim.log');
        $this->assertSame(['analysis' => 1], DB::table('replay_work_claim')->pluck('need')->countBy()->all());
        $this->assertNull(DB::table('replay_work_claim')->value('track_sha256'));
    }

    public function test_a_runner_that_sends_no_stats_version_is_handed_no_stats_work(): void
    {
        $this->readyForStats($this->a);

        $this->claim(['recorder_version' => 6])->assertStatus(204);
        $this->assertNull(DB::table('replay_work_claim')->first());
    }

    public function test_the_log_route_refuses_a_runner_with_no_claim(): void
    {
        $this->readyForStats($this->a);
        $id = $this->claimId($this->claimStats());

        $this->log($id, self::BOB)->assertStatus(404)->assertJsonPath('reason', 'lapsed');
        $this->log('55555555-5555-4555-8555-555555555555')->assertStatus(404)->assertJsonPath('reason', 'lapsed');
        $this->log('not-a-uuid')->assertStatus(404)->assertJsonPath('reason', 'lapsed');
        $this->call('GET', '/api/v1/runner/claims/'.$id.'/log')->assertStatus(401);

        $this->act('done', $id)->assertStatus(204);
        $this->log($id)->assertStatus(404)->assertJsonPath('reason', 'lapsed');
    }

    public function test_the_log_route_says_when_the_replay_has_no_kept_log(): void
    {
        $this->listed($this->a);
        $id = $this->claimId($this->claim());

        $this->log($id)->assertStatus(404)->assertJsonPath('reason', 'no_log');
    }

    public function test_a_track_the_runner_cannot_use_is_not_handed_out_for_stats_again(): void
    {
        $this->readyForStats($this->a);
        $id = $this->claimId($this->claimStats());

        $this->act('fail', $id, self::ALICE, ['reason' => 'track_unusable', 'detail' => 'No unit types in the info chunk.'])->assertStatus(204);

        $failure = DB::table('replay_work_failure')->first();
        $this->assertSame(['track_unusable', 2, hash('sha256', 'track '.$this->a)], [$failure->reason, (int) $failure->stats_version, $failure->track_sha256]);
        // Another runner on the same versions is not handed it for stats either.
        $this->claimStats([], self::BOB)->assertStatus(204);
        // A runner on a newer recorder is asked for a track that replaces it.
        $this->claimStats(['recorder_version' => 7], self::BOB)->assertStatus(201)->assertJsonPath('claim.need', 'newer_track');
    }

    public function test_track_unusable_is_refused_for_a_claim_that_is_not_for_stats(): void
    {
        $this->listed($this->a);
        $id = $this->claimId($this->claim());

        $this->act('fail', $id, self::ALICE, ['reason' => 'track_unusable'])->assertStatus(400)->assertJsonPath('reason', 'bad_request');
        $this->assertSame(1, DB::table('replay_work_claim')->count());
    }

    public function test_a_runner_two_stats_versions_behind_is_told_to_update(): void
    {
        config(['hub.runners.stats_version' => 3]);
        $this->listed($this->a);

        $this->claim(['stats_version' => 1])->assertStatus(409)->assertExactJson([
            'error' => 'This runner is out of date. Update it to take work.', 'reason' => 'outdated',
            'logger_version' => 9, 'recorder_version' => 5, 'stats_version' => 3,
        ]);
        $this->claim(['stats_version' => 2])->assertStatus(201);
    }

    public function test_a_bad_stats_version_is_refused(): void
    {
        foreach ([0, '2', 1.5] as $bad) {
            $this->claim(['stats_version' => $bad])->assertStatus(400)->assertJsonPath('reason', 'bad_request');
        }
    }
}
