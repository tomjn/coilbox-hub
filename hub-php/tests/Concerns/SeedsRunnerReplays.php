<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Listed replays, analyses and tracks for the replay runner queue tests, on one
 * healthy mirror. Game ids are 32 repeated letters, so `a` sorts before `b`.
 * The test's `setUp` calls `setUpRunnerReplays()`.
 */
trait SeedsRunnerReplays
{
    private const ALICE = '11111111-1111-1111-1111-111111111111';

    private const BOB = '22222222-2222-2222-2222-222222222222';

    private const PAST = '2020-01-01 00:00:00.000000';

    private const FUTURE = '2099-01-01 00:00:00.000000';

    private string $a;

    private string $b;

    private string $c;

    private string $d;

    protected function setUpRunnerReplays(): void
    {
        [$this->a, $this->b, $this->c, $this->d] = [str_repeat('a', 32), str_repeat('b', 32), str_repeat('c', 32), str_repeat('d', 32)];
        DB::table('mirror')->insert([
            'id' => 'jj-darkstars', 'name' => 'jj.darkstars.co.uk', 'base_url' => 'https://mirror.test', 'public_key' => 'x',
            'enabled' => true, 'healthy' => true, 'takes_replays' => true, 'takes_tracks' => true, 'replaces_tracks' => true,
            'created_at' => '2026-11-17 12:00:00.000000',
        ]);
    }

    /** @param array<string, mixed> $over */
    private function listed(string $gameId, array $over = []): void
    {
        DB::table('replay')->insert([
            'game_id' => $gameId, 'state' => 'listed', 'uploader' => self::ALICE, 'sha256' => hash('sha256', $gameId),
            'size' => 1000, 'upload_mirror_id' => 'jj-darkstars', 'upload_id' => '33333333-3333-4333-8333-333333333333',
            'summary' => '{}', 'reserved_until' => null, 'received_at' => '2026-11-26 09:00:00.000000',
            'game' => 'SplinterFaction', 'engine' => '2025.04.01', 'duration' => 600, 'player_count' => 2,
            'started_at' => '2026-11-26 09:00:00', 'created_at' => '2026-11-26 09:00:00.000000', 'updated_at' => '2026-11-26 09:00:00.000000',
            ...$over,
        ]);
    }

    private function seats(string $gameId, int $players, int $ais, int $spectators = 0): void
    {
        foreach (['player' => $players, 'ai' => $ais, 'spectator' => $spectators] as $kind => $count) {
            for ($number = 0; $number < $count; $number++) {
                DB::table('replay_player')->insert(['game_id' => $gameId, 'kind' => $kind, 'number' => $number, 'name' => $kind.$number]);
            }
        }
    }

    private function analysed(string $gameId, int $loggerVersion): void
    {
        $id = DB::table('replay_analysis_submission')->insertGetId([
            'game_id' => $gameId, 'user_id' => self::ALICE, 'logger_version' => $loggerVersion, 'sha256' => hash('sha256', 'log'),
            'size' => 10, 'state' => 'kept', 'sent_at' => '2026-11-26 10:00:00.000000',
        ]);
        DB::table('replay_analysis')->insert([
            'game_id' => $gameId, 'logger_version' => $loggerVersion, 'submission_id' => $id, 'sha256' => hash('sha256', 'log'),
            'events' => '', 'counts' => '{}', 'kept_at' => '2026-11-26 10:00:00.000000',
        ]);
    }

    /** A kept match stats file, or with `$state` `checking` one waiting for its check. */
    private function statted(string $gameId, int $statsVersion, string $state = 'kept'): void
    {
        $id = DB::table('replay_stats_submission')->insertGetId([
            'game_id' => $gameId, 'user_id' => self::ALICE, 'stats_version' => $statsVersion, 'sha256' => hash('sha256', 'stats'),
            'size' => 10, 'state' => $state, 'sent_at' => '2026-11-26 11:00:00.000000',
        ]);
        if ($state === 'kept') {
            DB::table('replay_stats')->insert([
                'game_id' => $gameId, 'stats_version' => $statsVersion, 'submission_id' => $id, 'sha256' => hash('sha256', 'stats'),
                'size' => 10, 'file' => 'x', 'kept_at' => '2026-11-26 11:00:00.000000',
            ]);
        }
    }

    /** @param array<string, mixed> $over */
    private function tracked(string $gameId, ?int $recorderVersion, string $state = 'listed', array $over = []): void
    {
        DB::table('replay_track')->insert([
            'game_id' => $gameId, 'format_version' => 1, 'state' => $state, 'uploader' => self::ALICE, 'sha256' => hash('sha256', 'track'),
            'size' => 10, 'upload_mirror_id' => 'jj-darkstars', 'upload_id' => '44444444-4444-4444-8444-444444444444',
            'recorder_version' => $recorderVersion, 'reserved_until' => null, 'created_at' => '2026-11-26 10:00:00.000000',
            'updated_at' => '2026-11-26 10:00:00.000000', ...$over,
        ]);
    }
}
