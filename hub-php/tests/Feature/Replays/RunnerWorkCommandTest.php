<?php

namespace Tests\Feature\Replays;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsRunnerReplays;
use Tests\TestCase;

/** The `replays:runner-work` command, which shows the runner queue on the server. */
class RunnerWorkCommandTest extends TestCase
{
    use RefreshDatabase, SeedsRunnerReplays;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRunnerReplays();
        $this->listed($this->a);
        DB::table('replay_work_claim')->insert([
            'game_id' => $this->a, 'id' => '55555555-5555-4555-8555-555555555555', 'user_id' => self::ALICE, 'runner' => 'attic-1',
            'platform' => 'amd64-linux', 'logger_version' => 9, 'recorder_version' => 5, 'need' => 'analysis',
            'claimed_at' => self::PAST, 'expires_at' => self::FUTURE,
        ]);
        foreach (['no_map', 'no_map', 'diverged'] as $reason) {
            DB::table('replay_work_failure')->insert([
                'game_id' => $this->b, 'user_id' => self::ALICE, 'runner' => 'attic-1', 'platform' => 'amd64-linux',
                'logger_version' => 9, 'recorder_version' => 5, 'reason' => $reason, 'failed_at' => self::PAST,
            ]);
        }
    }

    public function test_it_prints_needs_claims_and_failures(): void
    {
        $this->artisan('replays:runner-work')
            ->expectsOutputToContain('analysis 1')
            ->expectsOutputToContain('track 0')
            ->expectsOutputToContain($this->a.' '.self::ALICE.' attic-1 analysis '.self::PAST.' '.self::FUTURE)
            ->expectsOutputToContain('no_map 2')
            ->expectsOutputToContain('diverged 1')
            ->expectsOutputToContain('crashed 0')
            ->assertSuccessful();
    }

    public function test_failures_lists_each_failure_with_its_detail(): void
    {
        DB::table('replay_work_failure')->where('reason', 'diverged')->update(['detail' => 'tick 4411 differed']);

        $this->artisan('replays:runner-work', ['--failures' => true])
            ->expectsOutputToContain(self::PAST.' '.$this->b.' '.self::ALICE.' attic-1 amd64-linux 9 5 diverged')
            ->expectsOutputToContain('  tick 4411 differed')
            ->doesntExpectOutputToContain('Needs:')
            ->assertSuccessful();
    }

    public function test_it_says_when_no_claim_is_live(): void
    {
        DB::table('replay_work_claim')->update(['expires_at' => self::PAST]);

        $this->artisan('replays:runner-work')
            ->expectsOutputToContain('No live claims.')
            ->assertSuccessful();
    }

    public function test_clear_failures_with_a_dry_run_deletes_nothing(): void
    {
        $this->artisan('replays:runner-work', ['--clear-failures' => true, '--dry-run' => true])
            ->expectsOutputToContain('Would delete 3 failures.')
            ->assertSuccessful();

        $this->assertSame(3, DB::table('replay_work_failure')->count());
    }

    public function test_clear_failures_deletes_them(): void
    {
        $this->artisan('replays:runner-work', ['--clear-failures' => true])
            ->expectsOutputToContain('Deleted 3 failures.')
            ->assertSuccessful();

        $this->assertSame(0, DB::table('replay_work_failure')->count());
        $this->assertSame(1, DB::table('replay_work_claim')->count());
    }
}
