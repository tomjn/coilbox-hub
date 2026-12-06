<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\ReplayCheck;
use App\Domain\Replays\ReplayReader;
use App\Jobs\CheckReplay;
use App\Jobs\CheckReplayAnalysis;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Moderation\ModerationTestCase;
use Tests\Unit\Mirrors\MirrorFixtures;

/**
 * Analyses of replays a dedicated server recorded (#960). `zk-terra2.sdfz` is
 * a real Zero-K replay of a 1v1 against an AI, recorded by Zero-K's server.
 * Its trailer counts 1 team with no samples, its header says 595 seconds, and
 * its first game over report is at frame 17872. `zk-barren2.sdfz` is one the
 * server recorded for a match quit before any game over.
 */
class ServerReplayAnalysisTest extends ModerationTestCase
{
    use MirrorFixtures;
    use RefreshDatabase;

    private const ALICE = '11111111-1111-1111-1111-111111111111';

    private const ZK = '3e3d156b4675241c7e2d13abb7fe5e2c';

    private const BARREN = '1a23156b08e6bdf0f18ccf1e0ce2ba9e';

    private const FIRST_REPORT = 17872;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.mirrors.secret_key' => self::fixtureKeys()['hub_secret_key'], 'hub.mirrors.next_secret_key' => '',
            'hub.mirrors.reservation' => 86400, 'app.url' => 'https://hub.test',
        ]);
        Queue::fake();
        DB::table('mirror')->insert([
            'id' => 'jj-darkstars', 'name' => 'jj.darkstars.co.uk', 'base_url' => 'https://mirror.test',
            'public_key' => self::fixtureKeys()['mirror_public_key'], 'enabled' => true, 'healthy' => true,
            'takes_replays' => true, 'takes_tracks' => true, 'created_at' => '2026-11-17 12:00:00.000000',
        ]);
    }

    private static function file(string $name): string
    {
        return file_get_contents(base_path('tests/Fixtures/replays/'.$name.'.sdfz'));
    }

    /** Runs the replay check on a fixture an autohost sent with no summary, answering the replay's state or null once refused. */
    private function listed(string $gameId, string $fixture, string $sender, ?string $bytes = null): ?string
    {
        $bytes ??= self::file($fixture);
        DB::table('replay')->insert([
            'game_id' => $gameId, 'state' => 'checking', 'uploader' => self::ALICE, 'sha256' => hash('sha256', $bytes),
            'size' => strlen($bytes), 'upload_mirror_id' => 'jj-darkstars', 'upload_id' => '33333333-3333-4333-8333-333333333333',
            'summary' => null, 'reserved_until' => null, 'received_at' => '2026-11-26 09:00:00.000000',
            'created_at' => '2026-11-26 09:00:00.000000', 'updated_at' => '2026-11-26 09:00:00.000000',
        ]);
        DB::table('replay_sender')->insert(['game_id' => $gameId, 'user_id' => self::ALICE, 'name' => $sender, 'sent_at' => '2026-11-26 09:00:00.000000']);
        Http::fake(['mirror.test/replays/'.$gameId.'.sdfz' => Http::response($bytes)]);
        (new CheckReplay($gameId))->handle();

        return DB::table('replay')->where('game_id', $gameId)->value('state');
    }

    /** A run's log as the logger writes it, cut down to what the check reads, ending at `$frame` with `$winners`. */
    private static function log(int $frame, array $winners): string
    {
        $team = fn (int $id) => ['team' => $id, 'samples' => 0, 'metalUsed' => 0, 'energyUsed' => 0, 'metalProduced' => 0, 'energyProduced' => 0,
            'metalExcess' => 0, 'energyExcess' => 0, 'metalReceived' => 0, 'energyReceived' => 0, 'metalSent' => 0, 'energySent' => 0,
            'damageDealt' => 0, 'damageReceived' => 0, 'unitsProduced' => 1, 'unitsDied' => 0, 'unitsReceived' => 0, 'unitsSent' => 0,
            'unitsCaptured' => 0, 'unitsOutCaptured' => 0, 'unitsKilled' => 0];

        return implode("\n", array_map(fn ($l) => json_encode($l), [
            ['kind' => 'header', 'format' => 1, 'map' => 'Terra 2'],
            ['kind' => 'game_start', 'frame' => 0],
            ['kind' => 'unit_created', 'frame' => 30, 'unit' => 1, 'team' => 0, 'def' => 1],
            ['kind' => 'unit_created', 'frame' => 30, 'unit' => 2, 'team' => 1, 'def' => 1],
            ['kind' => 'game_over', 'frame' => $frame, 'winners' => $winners, 'teams' => [$team(0), $team(1)], 'dying' => []],
        ]))."\n";
    }

    /** Sends a log as Alice and runs its check, answering the submission's row. */
    private function checked(string $events): object
    {
        $id = $this->call('POST', '/api/v1/replays/'.self::ZK.'/analyses', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->hubToken(self::ALICE), 'CONTENT_TYPE' => 'application/json'],
            json_encode(['logger_version' => 11, 'events' => $events]))->assertStatus(202)->json('analysis.id');
        (new CheckReplayAnalysis($id))->handle();

        return DB::table('replay_analysis_submission')->where('id', $id)->first();
    }

    public function test_a_server_replay_is_listed_with_its_first_game_over_report(): void
    {
        $this->assertSame('listed', $this->listed(self::ZK, 'zk-terra2', 'TheCamerasEye'));

        $replay = DB::table('replay')->where('game_id', self::ZK)->first();
        $this->assertSame([self::FIRST_REPORT, 595, 'Terra 2'], [(int) $replay->server_game_over, (int) $replay->duration, $replay->map]);
        $this->assertSame([0, 0], DB::table('replay_team')->where('game_id', self::ZK)->orderBy('team')->pluck('samples')->map(fn ($s) => (int) $s)->all());
    }

    public function test_an_analysis_of_a_server_replay_is_kept_and_marked_partly_checked(): void
    {
        $this->listed(self::ZK, 'zk-terra2', 'TheCamerasEye');

        // The run's game over is 22 frames before the first report, and its length is not the header's.
        $row = $this->checked(self::log(17850, [1]));

        $this->assertSame(['kept', null], [$row->state, $row->reason]);
        $this->assertTrue((bool) DB::table('replay_analysis')->where('game_id', self::ZK)->value('partly_checked'));
        $this->get('/replays/'.self::ZK)->assertOk()
            ->assertSee('A server recorded this replay without totals, so only the winners and when the game ended were checked.')
            ->assertDontSee('reproduced the replay&#039;s own totals', false);
    }

    public function test_a_run_ending_at_the_first_game_over_report_passes(): void
    {
        $this->listed(self::ZK, 'zk-terra2', 'TheCamerasEye');

        $this->assertSame('kept', $this->checked(self::log(self::FIRST_REPORT, [1]))->state);
    }

    public function test_a_server_replay_is_refused_a_run_that_ended_later_or_with_other_winners(): void
    {
        $this->listed(self::ZK, 'zk-terra2', 'TheCamerasEye');

        $late = $this->checked(self::log(self::FIRST_REPORT + 1, [1]));
        $winners = $this->checked(self::log(17850, [0]));

        $this->assertSame(['refused', 'outcome_mismatch'], [$late->state, $late->reason]);
        $this->assertStringContainsString('after the replay\'s first game over report at frame 17872', $late->detail);
        $this->assertSame(['refused', 'outcome_mismatch'], [$winners->state, $winners->reason]);
        $this->assertDatabaseCount('replay_analysis', 0);
    }

    public function test_a_track_is_taken_for_a_partly_checked_analysis(): void
    {
        $this->listed(self::ZK, 'zk-terra2', 'TheCamerasEye');
        $this->checked(self::log(17850, [1]));

        $this->call('POST', '/api/v1/replays/'.self::ZK.'/tracks/uploads', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->hubToken(self::ALICE), 'CONTENT_TYPE' => 'application/json'],
            json_encode(['format_version' => 1, 'sha256' => str_repeat('a', 64), 'size' => 1000]))->assertCreated();
    }

    public function test_a_server_replay_listed_before_gets_its_first_game_over_report_from_its_file(): void
    {
        $this->listed(self::ZK, 'zk-terra2', 'TheCamerasEye');
        DB::table('replay')->update(['server_game_over' => null]);

        $this->artisan('replays:page-facts --server --dry-run')->expectsOutputToContain('Would write 1 replay.')->assertSuccessful();
        $this->assertNull(DB::table('replay')->where('game_id', self::ZK)->value('server_game_over'));
        $this->artisan('replays:page-facts --server')->expectsOutputToContain('Wrote 1 replay.')->assertSuccessful();
        $this->assertSame(self::FIRST_REPORT, (int) DB::table('replay')->where('game_id', self::ZK)->value('server_game_over'));
        $this->artisan('replays:page-facts --server')->expectsOutputToContain('Wrote 0 replays.')->assertSuccessful();
    }

    /** The fixture with its header's length set to `$seconds`, as a server that ran on after the game over writes it. */
    private static function ranOn(int $seconds): string
    {
        // The header's game time is the 4 byte number at offset 312.
        return gzencode(substr_replace(gzdecode(self::file('zk-terra2')), pack('l', $seconds), 312, 4));
    }

    public function test_a_server_replay_lasts_until_its_first_game_over_report(): void
    {
        $this->listed(self::ZK, 'zk-terra2', 'TheCamerasEye', self::ranOn(640));

        $this->assertSame(intdiv(self::FIRST_REPORT, 30), (int) DB::table('replay')->where('game_id', self::ZK)->value('duration'));
        $this->assertSame(595, (int) DB::table('replay_map_share')->where('game_id', self::ZK)->value('duration'));
        $this->get('/replays/'.self::ZK)->assertOk()->assertSee('9:55')->assertDontSee('10:40');
    }

    public function test_a_server_replay_listed_before_gets_its_length_from_its_first_game_over_report(): void
    {
        $this->listed(self::ZK, 'zk-terra2', 'TheCamerasEye', self::ranOn(640));
        DB::table('replay')->update(['duration' => 640]);
        DB::table('replay_map_share')->update(['duration' => 640]);

        $this->artisan('replays:page-facts --server --dry-run')->expectsOutputToContain('Would write 1 replay.')->assertSuccessful();
        $this->assertSame(640, (int) DB::table('replay')->value('duration'));
        $this->artisan('replays:page-facts --server')->expectsOutputToContain('Wrote 1 replay.')->assertSuccessful();
        $this->assertSame([595, 595], [(int) DB::table('replay')->value('duration'), (int) DB::table('replay_map_share')->value('duration')]);
        $this->artisan('replays:page-facts --server')->expectsOutputToContain('Wrote 0 replays.')->assertSuccessful();
    }

    public function test_a_server_replay_with_no_game_over_report_is_still_refused(): void
    {
        $this->assertNull(ReplayCheck::serverGameOver((new ReplayReader)->readBytes(self::file('zk-barren2'))));

        $this->assertNull($this->listed(self::BARREN, 'zk-barren2', 'n0ddz'));
        $this->assertSame('no_game_over', DB::table('replay_refusal')->where('game_id', self::BARREN)->value('reason'));
    }

    public function test_a_players_replay_has_no_server_game_over(): void
    {
        $replay = (new ReplayReader)->readBytes(file_get_contents(base_path('tests/Fixtures/replays/sf-tumult.sdfz')));

        $this->assertNotSame([], $replay->endOfGame->teams);
        $this->assertNull(ReplayCheck::serverGameOver($replay));
    }
}
