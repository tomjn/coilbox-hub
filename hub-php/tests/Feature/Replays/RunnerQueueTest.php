<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\MatchStats;
use App\Domain\Replays\RunnerQueue;
use App\Domain\Replays\RunnerRequest;
use App\Support\Values;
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

    /** Four replays with one need each, for a runner and a hub both on logger 9 and recorder 5. */
    private function four(): void
    {
        config(['hub.runners.logger_version' => 9, 'hub.runners.recorder_version' => 5]);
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

    public function test_a_runner_below_the_wanted_versions_improves_only_replays_older_than_its_own(): void
    {
        // The hub wants logger 11 and recorder 11. The released runner is on 9 and 5.
        $this->assertSame([11, 11], [config('hub.runners.logger_version'), config('hub.runners.recorder_version')]);
        $this->listed($this->a);
        $this->analysed($this->a, 8);
        $this->tracked($this->a, 4);

        $this->assertNext($this->a, 'newer_analysis', $this->next());
        DB::table('replay_analysis')->where('game_id', $this->a)->update(['logger_version' => 9]);
        $this->assertNext($this->a, 'newer_track', $this->next());
        DB::table('replay_track')->where('game_id', $this->a)->update(['recorder_version' => 5]);
        $this->assertNull($this->next());
    }

    public function test_newer_analysis_goes_only_to_a_logger_above_the_kept_one(): void
    {
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, 8);

        $this->assertNull($this->next(['loggerVersion' => 9, 'recorderVersion' => 8]));
        $this->assertNext($this->a, 'newer_analysis', $this->next(['loggerVersion' => 10, 'recorderVersion' => 8]));
    }

    public function test_newer_track_goes_only_to_a_recorder_above_the_listed_one(): void
    {
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, 5);

        $this->assertNull($this->next(['recorderVersion' => 5]));
        $this->assertNext($this->a, 'newer_track', $this->next(['recorderVersion' => 8]));
    }

    public function test_a_logger_11_runner_is_offered_a_newer_analysis_for_a_logger_10_one(): void
    {
        // Logger 11 credits damage to the right unit on games that reorder `UnitDamaged`'s arguments.
        $this->listed($this->a);
        $this->analysed($this->a, 10);
        $this->tracked($this->a, 10);

        $this->assertNull($this->next(['loggerVersion' => 10, 'recorderVersion' => 10]));
        $this->assertNext($this->a, 'newer_analysis', $this->next(['loggerVersion' => 11, 'recorderVersion' => 10]));
    }

    public function test_a_recorder_10_runner_is_offered_a_newer_track_for_a_recorder_9_one(): void
    {
        // Recorder 10 keeps unit rules parameters, so a recorder 9 track is worth replacing.
        $this->listed($this->a);
        $this->analysed($this->a, 10);
        $this->tracked($this->a, 9);

        $this->assertNull($this->next(['loggerVersion' => 10, 'recorderVersion' => 9]));
        $this->assertNext($this->a, 'newer_track', $this->next(['loggerVersion' => 10, 'recorderVersion' => 10]));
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

        $this->assertSame(['analysis' => 1, 'track' => 1, 'newer_analysis' => 1, 'newer_track' => 1, 'stats' => 0, 'newer_stats' => 0], RunnerQueue::counts());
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

        $this->assertSame(['analysis' => 1, 'track' => 1, 'newer_analysis' => 1, 'newer_track' => 1, 'stats' => 0, 'newer_stats' => 0], RunnerQueue::counts());
    }

    public function test_counts_give_no_tracks_while_no_mirror_takes_them(): void
    {
        $this->four();
        DB::table('mirror')->update(['takes_tracks' => false]);

        $this->assertSame(['analysis' => 1, 'track' => 0, 'newer_analysis' => 1, 'newer_track' => 1, 'stats' => 0, 'newer_stats' => 0], RunnerQueue::counts());
    }

    /** Hub and runner on logger 9 and recorder 6, so tracks from recorder 6 carry what a stats file is made from. */
    private function statsRunner(): array
    {
        config(['hub.runners.logger_version' => 9, 'hub.runners.recorder_version' => 6, 'hub.runners.stats_version' => 2]);

        return ['recorderVersion' => 6, 'statsVersion' => 2];
    }

    public function test_the_stats_needs_come_after_the_other_four(): void
    {
        $runner = $this->statsRunner();
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, 6);
        $this->listed($this->b);
        $this->analysed($this->b, 9);
        $this->tracked($this->b, 6);
        $this->statted($this->b, 1);
        $this->listed($this->c);
        $this->analysed($this->c, 9);
        $this->tracked($this->c, 5);

        // Replay c's track is from before recorder 6, so it is replaced before a stats file is made from it.
        $this->assertNext($this->c, 'newer_track', $this->next($runner));

        DB::table('replay_track')->where('game_id', $this->c)->update(['recorder_version' => 6]);
        $this->assertNext($this->a, 'stats', $this->next($runner));

        $this->statted($this->a, 2);
        $this->assertNext($this->c, 'stats', $this->next($runner));

        $this->statted($this->c, 2);
        $this->assertNext($this->b, 'newer_stats', $this->next($runner));

        DB::table('replay_stats')->where('game_id', $this->b)->update(['stats_version' => 2]);
        $this->assertNull($this->next($runner));

        $this->listed($this->d);
        $this->assertNext($this->d, 'analysis', $this->next($runner));
    }

    public function test_a_runner_on_recorder_11_and_stats_version_9_is_offered_newer_track_then_newer_stats(): void
    {
        // The hub's own wanted versions, not ones this test sets (#968).
        $this->assertSame([11, 9, 9], [config('hub.runners.recorder_version'), config('hub.runners.stats_version'), MatchStats::VERSION]);
        $this->listed($this->a);
        $this->analysed($this->a, 11);
        $this->tracked($this->a, 10);
        $this->statted($this->a, 8);
        $runner = ['loggerVersion' => 11, 'recorderVersion' => 11, 'statsVersion' => 9];

        // A recorder 10 track has no sight, so it is replaced first.
        $this->assertNext($this->a, 'newer_track', $this->next($runner));
        DB::table('replay_track')->where('game_id', $this->a)->update(['recorder_version' => 11]);
        $this->assertNext($this->a, 'newer_stats', $this->next($runner));
    }

    public function test_a_runner_that_sends_no_stats_version_is_offered_no_stats_needs(): void
    {
        $runner = $this->statsRunner();
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, 6);
        $this->listed($this->b);
        $this->analysed($this->b, 9);
        $this->tracked($this->b, 6);
        $this->statted($this->b, 1);

        $this->assertNull($this->next(['statsVersion' => null] + $runner));
        $this->assertNext($this->a, 'stats', $this->next($runner));
    }

    public function test_a_runner_one_stats_version_behind_makes_missing_files_but_replaces_none(): void
    {
        $runner = $this->statsRunner();
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, 6);
        $this->statted($this->a, 1);
        $behind = ['statsVersion' => 1] + $runner;

        $this->assertNull($this->next($behind));
        $this->assertNext($this->a, 'newer_stats', $this->next(['statsVersion' => 3] + $runner));

        $this->listed($this->b);
        $this->analysed($this->b, 9);
        $this->tracked($this->b, 6);
        $this->assertNext($this->b, 'stats', $this->next($behind));
    }

    public function test_no_stats_file_is_asked_for_from_a_track_before_the_stats_recorder_version(): void
    {
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, 5);

        // Hub and runner on recorder 5: no newer track to be had, and the listed one lacks the unit type facts.
        $this->assertNull($this->next(['statsVersion' => 2]));
    }

    public function test_no_stats_file_is_asked_for_without_a_kept_analysis_or_a_listed_track(): void
    {
        $runner = $this->statsRunner();
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, 6, 'checking');

        $this->assertNull($this->next($runner));
    }

    public function test_a_stats_file_waiting_for_its_check_hides_the_replay(): void
    {
        $runner = $this->statsRunner();
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, 6);
        $this->statted($this->a, 2, 'checking');

        $this->assertNull($this->next($runner));

        DB::table('replay_stats_submission')->update(['state' => 'refused']);
        $this->assertNext($this->a, 'stats', $this->next($runner));
    }

    public function test_a_track_a_runner_could_not_use_is_not_offered_for_stats_again(): void
    {
        $runner = $this->statsRunner();
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, 6, 'listed', ['sha256' => hash('sha256', 'old track')]);
        DB::table('replay_work_failure')->insert([
            'game_id' => $this->a, 'user_id' => self::BOB, 'runner' => 'attic-2', 'platform' => 'amd64-linux',
            'logger_version' => 9, 'recorder_version' => 6, 'stats_version' => 2, 'track_sha256' => hash('sha256', 'old track'),
            'reason' => 'track_unusable', 'failed_at' => self::PAST,
        ]);

        $this->assertNull($this->next($runner));
        // A runner on a newer recorder replaces the track first.
        $this->assertNext($this->a, 'newer_track', $this->next(['recorderVersion' => 7] + $runner));

        DB::table('replay_track')->where('game_id', $this->a)->update(['sha256' => hash('sha256', 'new track'), 'recorder_version' => 7]);
        $this->assertNext($this->a, 'stats', $this->next($runner));
    }

    public function test_a_runner_that_updates_its_stats_version_is_offered_a_replay_it_failed_again(): void
    {
        $runner = $this->statsRunner();
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, 6);
        DB::table('replay_work_failure')->insert([
            'game_id' => $this->a, 'user_id' => self::ALICE, 'runner' => 'attic-1', 'platform' => 'amd64-linux',
            'logger_version' => 9, 'recorder_version' => 6, 'stats_version' => 2, 'reason' => 'refused', 'failed_at' => self::PAST,
        ]);

        $this->assertNull($this->next($runner));
        $this->assertNext($this->a, 'stats', $this->next(['statsVersion' => 3] + $runner));
    }

    public function test_a_long_match_is_offered_for_stats_but_not_for_an_engine_run(): void
    {
        $runner = $this->statsRunner();
        $this->listed($this->a, ['duration' => 5000]);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, 6);
        $this->listed($this->b, ['duration' => 5000]);
        $short = ['maxDuration' => 600] + $runner;

        $this->assertNext($this->b, 'analysis', $this->next($runner));
        $this->assertNext($this->a, 'stats', $this->next($short));

        $this->statted($this->a, 1);
        $this->assertNext($this->a, 'newer_stats', $this->next($short));
    }

    public function test_a_crowded_match_is_offered_for_stats_but_not_for_an_engine_run(): void
    {
        $runner = $this->statsRunner();
        $this->listed($this->a);
        $this->seats($this->a, 2, 6, 0);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, 6);
        $this->listed($this->b);
        $this->seats($this->b, 2, 6, 0);
        $few = ['maxPlayers' => 4] + $runner;

        $this->assertNext($this->b, 'analysis', $this->next($runner));
        $this->assertNext($this->a, 'stats', $this->next($few));

        $this->statted($this->a, 1);
        $this->assertNext($this->a, 'newer_stats', $this->next($few));
    }

    public function test_game_and_engine_restrictions_still_apply_to_the_stats_needs(): void
    {
        $runner = $this->statsRunner();
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, 6);

        $this->assertNull($this->next(['gamesExcept' => ['SplinterFaction']] + $runner));
        $this->assertNull($this->next(['enginesOnly' => ['2024.01.01']] + $runner));
        $this->assertNext($this->a, 'stats', $this->next($runner));
    }

    public function test_counts_include_the_stats_needs(): void
    {
        $this->statsRunner();
        $this->listed($this->a);
        $this->analysed($this->a, 9);
        $this->tracked($this->a, 6);
        $this->listed($this->b);
        $this->analysed($this->b, 9);
        $this->tracked($this->b, 6);
        $this->statted($this->b, 1);

        $this->assertSame(['analysis' => 0, 'track' => 0, 'newer_analysis' => 0, 'newer_track' => 0, 'stats' => 1, 'newer_stats' => 1], RunnerQueue::counts());
    }
}
