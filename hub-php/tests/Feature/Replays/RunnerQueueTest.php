<?php

namespace Tests\Feature\Replays;

use App\Data\Values;
use App\Domain\Replays\RunnerQueue;
use App\Domain\Replays\RunnerRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsRunnerReplays;
use Tests\TestCase;

/**
 * The next replay a runner should take, worked out from the replay tables.
 * Game ids are 32 repeated letters, so `a` sorts before `b`.
 */
class RunnerQueueTest extends TestCase
{
    use RefreshDatabase, SeedsRunnerReplays;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRunnerReplays();
    }

    /** @param array<string, mixed> $over */
    private function request(array $over = []): RunnerRequest
    {
        return new RunnerRequest(...[
            'runner' => 'attic-1', 'platform' => 'amd64-linux', 'loggerVersion' => 9, 'recorderVersion' => 5, 'trackFormat' => 1,
            ...$over,
        ]);
    }

    /** @param array<string, mixed> $over */
    private function next(array $over = [], string $user = self::ALICE): ?object
    {
        return RunnerQueue::next($this->request($over), $user);
    }

    private function four(): void
    {
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, 4);
        $this->listed($this->b);
        $this->analysed($this->b, 8);
        $this->tracked($this->b, 5);
        $this->listed($this->c);
        $this->analysed($this->c, 9);
        $this->listed($this->d);
    }

    private function assertNext(string $gameId, string $need, ?object $found): void
    {
        $this->assertNotNull($found);
        $this->assertSame([$gameId, $need], [$found->game_id, $found->need]);
    }

    public function test_needs_come_in_order(): void
    {
        $this->four();

        $this->assertNext($this->d, 'analysis', $this->next());

        $this->analysed($this->d, 9);
        $this->tracked($this->d, 5);
        $this->assertNext($this->c, 'track', $this->next());

        $this->tracked($this->c, 5);
        $this->assertNext($this->b, 'newer_analysis', $this->next());

        DB::table('replay_analysis')->where('game_id', $this->b)->update(['logger_version' => 9]);
        $this->assertNext($this->a, 'newer_track', $this->next());

        DB::table('replay_track')->where('game_id', $this->a)->update(['recorder_version' => 5]);
        $this->assertNull($this->next());
    }

    public function test_the_newest_match_comes_first_within_a_need(): void
    {
        $this->listed($this->a, ['started_at' => '2026-11-01 09:00:00']);
        $this->listed($this->b, ['started_at' => '2026-11-20 09:00:00']);

        $this->assertNext($this->b, 'analysis', $this->next());
    }

    public function test_a_replay_at_the_runners_version_is_not_offered(): void
    {
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, 5);

        $this->assertNull($this->next());
        $this->assertNext($this->a, 'newer_analysis', $this->next(['loggerVersion' => 10]));
    }

    public function test_a_runner_one_version_behind_gets_only_the_first_two_needs(): void
    {
        $this->listed($this->a);
        $this->analysed($this->a, 7);
        $this->tracked($this->a, 3);
        $behind = ['loggerVersion' => 8, 'recorderVersion' => 4];

        $this->assertNull($this->next($behind));

        $this->listed($this->b);
        $this->assertNext($this->b, 'analysis', $this->next($behind));

        $this->analysed($this->b, 8);
        $this->assertNext($this->b, 'track', $this->next($behind));

        $this->tracked($this->b, 4);
        $this->assertNull($this->next($behind));
    }

    public function test_a_runner_on_a_track_format_the_hub_does_not_take_is_offered_no_tracks(): void
    {
        // The track route refuses any format but the one the hub reads, so the run would be wasted.
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        $this->assertNext($this->a, 'track', $this->next());
        $this->assertNull($this->next(['trackFormat' => 2]));

        $this->tracked($this->a, 4);
        $this->assertNext($this->a, 'newer_track', $this->next());
        $this->assertNull($this->next(['trackFormat' => 2]));

        $this->listed($this->b);
        $this->assertNext($this->b, 'analysis', $this->next(['trackFormat' => 2]));
    }

    public function test_replays_named_as_already_tried_are_left_out(): void
    {
        $this->listed($this->a, ['started_at' => '2026-11-26 09:00:00']);
        $this->listed($this->b, ['started_at' => '2026-11-01 09:00:00']);

        $this->assertSame($this->b, RunnerQueue::next($this->request(), self::ALICE, [$this->a])?->game_id);
        $this->assertNull(RunnerQueue::next($this->request(), self::ALICE, [$this->a, $this->b]));
    }

    public function test_each_restriction_leaves_replays_out(): void
    {
        $this->listed($this->a);
        $this->listed($this->b, ['game' => 'Other', 'engine' => '2024.01.01', 'duration' => 5000]);

        $this->assertNext($this->a, 'analysis', $this->next(['gamesOnly' => ['SplinterFaction']]));
        $this->assertNext($this->b, 'analysis', $this->next(['gamesOnly' => ['Other']]));
        $this->assertNull($this->next(['gamesOnly' => ['Nothing']]));

        $this->assertNext($this->a, 'analysis', $this->next(['gamesExcept' => ['Other']]));
        $this->assertNext($this->b, 'analysis', $this->next(['gamesExcept' => ['SplinterFaction']]));

        $this->assertNext($this->a, 'analysis', $this->next(['enginesOnly' => ['2025.04.01']]));
        $this->assertNext($this->b, 'analysis', $this->next(['enginesOnly' => ['2024.01.01']]));
        $this->assertNext($this->a, 'analysis', $this->next(['enginesExcept' => ['2024.01.01']]));
        $this->assertNext($this->b, 'analysis', $this->next(['enginesExcept' => ['2025.04.01']]));

        $this->assertNext($this->a, 'analysis', $this->next(['maxDuration' => 600]));
        DB::table('replay')->where('game_id', $this->a)->update(['duration' => 601]);
        $this->assertNull($this->next(['maxDuration' => 600]));
        $this->assertNext($this->a, 'analysis', $this->next(['maxDuration' => 601]));
    }

    public function test_max_players_counts_ais_and_not_spectators(): void
    {
        $this->listed($this->a);
        $this->seats($this->a, 2, 6, 3);

        $this->assertNull($this->next(['maxPlayers' => 7]));
        $this->assertNext($this->a, 'analysis', $this->next(['maxPlayers' => 8]));
    }

    public function test_a_replay_with_no_seats_passes_any_max_players(): void
    {
        $this->listed($this->a);

        $this->assertNext($this->a, 'analysis', $this->next(['maxPlayers' => 1]));
    }

    public function test_a_claimed_replay_is_offered_again_once_its_claim_runs_out(): void
    {
        $this->listed($this->a);
        DB::table('replay_work_claim')->insert([
            'game_id' => $this->a, 'id' => '55555555-5555-4555-8555-555555555555', 'user_id' => self::BOB, 'runner' => 'attic-2',
            'platform' => 'amd64-linux', 'logger_version' => 9, 'recorder_version' => 5, 'need' => 'analysis',
            'claimed_at' => self::PAST, 'expires_at' => self::FUTURE,
        ]);

        $this->assertNull($this->next());

        DB::table('replay_work_claim')->where('game_id', $this->a)->update(['expires_at' => self::PAST]);
        $this->assertNext($this->a, 'analysis', $this->next());
    }

    public function test_a_failure_hides_the_replay_from_that_runner_at_those_versions_only(): void
    {
        $this->listed($this->a);
        DB::table('replay_work_failure')->insert([
            'game_id' => $this->a, 'user_id' => self::ALICE, 'runner' => 'attic-1', 'platform' => 'amd64-linux',
            'logger_version' => 9, 'recorder_version' => 5, 'reason' => 'crashed', 'failed_at' => self::PAST,
        ]);

        $this->assertNull($this->next());
        $this->assertNext($this->a, 'analysis', $this->next(['runner' => 'attic-2']));
        $this->assertNext($this->a, 'analysis', $this->next([], self::BOB));
        $this->assertNext($this->a, 'analysis', $this->next(['loggerVersion' => 10]));
        $this->assertNext($this->a, 'analysis', $this->next(['recorderVersion' => 6]));
    }

    public function test_a_replay_that_is_not_listed_is_not_offered(): void
    {
        $this->listed($this->a);

        DB::table('replay')->where('game_id', $this->a)->update(['state' => 'removed']);
        $this->assertNull($this->next());

        DB::table('replay')->where('game_id', $this->a)->update(['state' => 'checking']);
        $this->assertNull($this->next());
    }

    public function test_a_replay_on_an_unhealthy_mirror_is_not_offered(): void
    {
        $this->listed($this->a);
        DB::table('mirror')->update(['healthy' => false]);

        $this->assertNull($this->next());
    }

    public function test_a_replay_on_a_mirror_that_is_switched_off_is_not_offered(): void
    {
        $this->listed($this->a);
        DB::table('mirror')->update(['enabled' => false]);

        $this->assertNull($this->next());
    }

    public function test_restrictions_apply_together(): void
    {
        $this->listed($this->a, ['game' => 'Other', 'duration' => 100, 'started_at' => '2026-11-26 09:00:00']);
        $this->listed($this->b, ['game' => 'SplinterFaction', 'duration' => 5000, 'started_at' => '2026-11-25 09:00:00']);
        $this->listed($this->c, ['game' => 'SplinterFaction', 'duration' => 100, 'started_at' => '2026-11-01 09:00:00']);

        $this->assertNext($this->c, 'analysis', $this->next(['gamesOnly' => ['SplinterFaction'], 'maxDuration' => 600]));
    }

    public function test_a_track_upload_that_lapsed_does_not_hide_the_replay(): void
    {
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, null, 'uploading', ['reserved_until' => self::FUTURE]);

        $this->assertNull($this->next());

        DB::table('replay_track')->where('game_id', $this->a)->update(['reserved_until' => self::PAST]);
        $this->assertNext($this->a, 'track', $this->next());
    }

    public function test_no_track_is_asked_for_while_no_mirror_takes_tracks(): void
    {
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        DB::table('mirror')->update(['takes_tracks' => false]);

        $this->assertNull($this->next());

        $this->listed($this->b);
        $this->assertNext($this->b, 'analysis', $this->next());
    }

    public function test_a_track_with_no_recorder_version_is_never_replaced(): void
    {
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, null);

        $this->assertNull($this->next());
    }

    public function test_no_replacement_is_asked_for_while_no_mirror_replaces_tracks(): void
    {
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, 4);
        $this->assertNext($this->a, 'newer_track', $this->next());

        DB::table('mirror')->update(['replaces_tracks' => false]);
        $this->assertNull($this->next());
    }

    public function test_a_track_already_waiting_to_replace_another_is_left_alone(): void
    {
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, 4);
        $this->tracked($this->a, 5, 'checking', ['replacing' => true]);

        $this->assertNull($this->next());
    }

    public function test_a_replacement_upload_that_lapsed_does_not_hide_the_replay(): void
    {
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, 4);
        $this->tracked($this->a, null, 'uploading', ['replacing' => true, 'reserved_until' => self::FUTURE]);

        $this->assertNull($this->next());

        DB::table('replay_track')->where('game_id', $this->a)->where('replacing', true)->update(['reserved_until' => self::PAST]);
        $this->assertNext($this->a, 'newer_track', $this->next());
    }

    public function test_counts_give_each_need_for_a_current_runner(): void
    {
        $this->four();

        $this->assertSame(['analysis' => 1, 'track' => 1, 'newer_analysis' => 1, 'newer_track' => 1], RunnerQueue::counts());
    }

    public function test_counts_ignore_claims_and_failures_and_count_each_replay_once(): void
    {
        $this->four();
        DB::table('replay_work_claim')->insert([
            'game_id' => $this->d, 'id' => '55555555-5555-4555-8555-555555555555', 'user_id' => self::BOB, 'runner' => 'attic-2',
            'platform' => 'amd64-linux', 'logger_version' => 9, 'recorder_version' => 5, 'need' => 'analysis',
            'claimed_at' => Values::now(), 'expires_at' => self::FUTURE,
        ]);
        DB::table('replay_work_failure')->insert([
            'game_id' => $this->c, 'user_id' => self::ALICE, 'runner' => 'attic-1', 'platform' => 'amd64-linux',
            'logger_version' => 9, 'recorder_version' => 5, 'reason' => 'no_map', 'failed_at' => self::PAST,
        ]);
        // Replay b is behind on both versions, but counts only under its first need.
        DB::table('replay_track')->where('game_id', $this->b)->update(['recorder_version' => 4]);

        $this->assertSame(['analysis' => 1, 'track' => 1, 'newer_analysis' => 1, 'newer_track' => 1], RunnerQueue::counts());
    }

    public function test_counts_give_no_tracks_while_no_mirror_takes_them(): void
    {
        $this->four();
        DB::table('mirror')->update(['takes_tracks' => false]);

        $this->assertSame(['analysis' => 1, 'track' => 0, 'newer_analysis' => 1, 'newer_track' => 1], RunnerQueue::counts());
    }
}
