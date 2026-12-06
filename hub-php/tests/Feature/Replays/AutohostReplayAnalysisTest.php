<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\ReplayCheck;
use App\Domain\Replays\ReplayReader;
use App\Jobs\CheckReplayAnalysis;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ChecksReplays;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * Analyses of Beyond All Reason replays an autohost recorded (#964).
 * `bar-tangerine.sdfz` is one. Its trailer holds one sample per team, the
 * team's final totals, labelled frame 28350, which is 63 statistics periods
 * of 450 frames, so a run has 64 samples. Its first game over report is at
 * frame 27912, 930 seconds, and its header says 935 seconds.
 */
class AutohostReplayAnalysisTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;

    private const FIRST_REPORT = 27912;

    private const SAMPLES = 64;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.mirrors.secret_key' => self::fixtureKeys()['hub_secret_key'], 'hub.mirrors.next_secret_key' => '',
            'app.url' => 'https://hub.test',
        ]);
        $this->replayMirror();
        Queue::fake();
    }

    private function listed(): void
    {
        $this->uploaded(self::BAR, 'bar-tangerine', self::summary('bar-tangerine'), 'Charlson');
        $this->check(self::BAR);
        $this->assertSame('listed', DB::table('replay')->where('game_id', self::BAR)->value('state'));
    }

    /**
     * A run's log as the logger writes it, cut down to what the check reads:
     * each team's final totals from the replay's sample, with `$change`
     * applied, and one line for each unit made and lost.
     *
     * @param  callable(array<int, array<string, mixed>>): array<int, array<string, mixed>>|null  $change
     */
    private static function log(int $frame, ?callable $change = null): string
    {
        $replay = (new ReplayReader)->readBytes(self::file('bar-tangerine'));
        $teams = [];
        foreach ($replay->endOfGame->teams as $id => $samples) {
            $totals = (array) $samples[0];
            unset($totals['frame']);
            $teams[$id] = ['team' => $id, 'samples' => self::SAMPLES] + $totals;
        }
        $teams = $change === null ? $teams : $change($teams);
        $lines = [['kind' => 'header', 'format' => 1, 'map' => 'Tangerine_Remake 1.0'], ['kind' => 'game_start', 'frame' => 0]];
        $unit = 0;
        foreach ($teams as $id => $team) {
            for ($i = 0; $i < $team['unitsProduced']; $i++) {
                $lines[] = ['kind' => 'unit_created', 'frame' => 30, 'unit' => ++$unit, 'team' => $id, 'def' => 1];
                if ($i < $team['unitsDied']) {
                    $lines[] = ['kind' => 'unit_destroyed', 'frame' => 60, 'unit' => $unit, 'team' => $id];
                }
            }
        }
        $lines[] = ['kind' => 'game_over', 'frame' => $frame, 'winners' => [0], 'teams' => array_values($teams), 'dying' => []];

        return implode("\n", array_map(fn ($l) => json_encode($l, JSON_PRESERVE_ZERO_FRACTION), $lines))."\n";
    }

    /** Sends a log as the uploader and runs its check, answering the submission's row. */
    private function checked(string $events): object
    {
        $id = $this->call('POST', '/api/v1/replays/'.self::BAR.'/analyses', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->hubToken(self::USER), 'CONTENT_TYPE' => 'application/json'],
            json_encode(['logger_version' => 11, 'events' => $events]))->assertStatus(202)->json('analysis.id');
        (new CheckReplayAnalysis($id))->handle();

        return DB::table('replay_analysis_submission')->where('id', $id)->first();
    }

    public function test_an_autohost_replay_is_listed_with_its_first_game_over_report_and_the_samples_a_run_should_have(): void
    {
        $this->listed();

        $replay = DB::table('replay')->where('game_id', self::BAR)->first();
        $this->assertSame([self::FIRST_REPORT, 930], [(int) $replay->server_game_over, (int) $replay->duration]);
        $this->assertSame(array_fill(0, 6, self::SAMPLES), DB::table('replay_team')->where('game_id', self::BAR)->orderBy('team')->pluck('samples')->map(fn ($s) => (int) $s)->all());
        $this->assertSame(930, (int) DB::table('replay_map_share')->where('game_id', self::BAR)->value('duration'));
        $this->get('/replays/'.self::BAR)->assertOk()->assertSee('15:30')->assertDontSee('15:35');
    }

    public function test_an_analysis_of_an_autohost_replay_is_kept_and_fully_checked(): void
    {
        $this->listed();

        // The run's game over is before the first report, 4 seconds short of the header's length.
        $row = $this->checked(self::log(self::FIRST_REPORT - 12));

        $this->assertSame(['kept', null], [$row->state, $row->reason]);
        $this->assertFalse((bool) DB::table('replay_analysis')->where('game_id', self::BAR)->value('partly_checked'));
        $this->get('/replays/'.self::BAR)->assertOk()
            ->assertDontSee('A server recorded this replay without totals');
    }

    public function test_an_autohost_replay_is_refused_a_run_whose_total_differs_from_its_sample(): void
    {
        $this->listed();

        $row = $this->checked(self::log(self::FIRST_REPORT, function (array $teams) {
            $teams[1]['metalUsed'] += 1;

            return $teams;
        }));

        $this->assertSame(['refused', 'total_mismatch'], [$row->state, $row->reason]);
        $this->assertStringContainsString("Team 1's metalUsed", $row->detail);
        $this->assertDatabaseCount('replay_analysis', 0);
    }

    public function test_an_autohost_replay_is_refused_a_run_that_ended_later_or_in_another_statistics_period(): void
    {
        $this->listed();

        $late = $this->checked(self::log(self::FIRST_REPORT + 1));
        $period = $this->checked(self::log(self::FIRST_REPORT, function (array $teams) {
            $teams[0]['samples'] = self::SAMPLES - 1;

            return $teams;
        }));

        $this->assertSame(['refused', 'outcome_mismatch'], [$late->state, $late->reason]);
        $this->assertStringContainsString('after the replay\'s first game over report at frame 27912', $late->detail);
        $this->assertSame(['refused', 'total_mismatch'], [$period->state, $period->reason]);
        $this->assertStringContainsString('Team 0 has 63 samples in the run and 64 in the replay', $period->detail);
    }

    public function test_an_autohost_replay_listed_before_gets_its_length_and_sample_counts_from_its_file(): void
    {
        $this->listed();
        // As the hub listed it before #964.
        DB::table('replay')->update(['server_game_over' => null, 'duration' => 935]);
        DB::table('replay_team')->update(['samples' => 1]);
        DB::table('replay_map_share')->update(['duration' => 935]);

        $this->artisan('replays:page-facts --server --dry-run')->expectsOutputToContain('Would write 1 replay.')->assertSuccessful();
        $this->assertSame(935, (int) DB::table('replay')->value('duration'));
        $this->artisan('replays:page-facts --server')->expectsOutputToContain('Wrote 1 replay.')->assertSuccessful();
        $replay = DB::table('replay')->first();
        $this->assertSame([self::FIRST_REPORT, 930, 930], [(int) $replay->server_game_over, (int) $replay->duration, (int) DB::table('replay_map_share')->value('duration')]);
        $this->assertSame([self::SAMPLES], DB::table('replay_team')->distinct()->pluck('samples')->map(fn ($s) => (int) $s)->all());
        $this->artisan('replays:page-facts --server')->expectsOutputToContain('Wrote 0 replays.')->assertSuccessful();

        $this->assertSame('kept', $this->checked(self::log(self::FIRST_REPORT))->state);
    }

    public function test_a_players_replay_keeps_its_own_sample_count_and_length(): void
    {
        $replay = (new ReplayReader)->readBytes(self::file('sf-tumult'));

        $this->assertFalse(ReplayCheck::finalTotalsOnly($replay));
        $this->assertSame(35, ReplayCheck::samples($replay, 0));
        $this->assertNull(ReplayCheck::serverGameOver($replay));
        $this->assertSame($replay->header->gameTime, ReplayCheck::duration($replay));
    }
}
