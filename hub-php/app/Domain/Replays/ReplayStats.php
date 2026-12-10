<?php

namespace App\Domain\Replays;

use App\Jobs\CheckReplayStats;
use App\Support\Bearer;
use Illuminate\Support\Facades\DB;

/**
 * Match stats files sent from Coilbox and the replay runners (#900), as
 * `docs/replay-stats.md` says. {@see CheckReplayStats} reads one with
 * {@see MatchStats} and checks its unit counts against the replay's kept
 * analysis. A replay keeps one file, the last to pass from the newest
 * `stats_version`.
 */
final class ReplayStats
{
    private const GAME_ID = '/\A[0-9a-f]{32}\z/';

    /** @return array{status: int, body: array<string, mixed>} */
    public static function submit(Bearer $auth, string $gameId, string $raw): array
    {
        if (preg_match(self::GAME_ID, $gameId) !== 1) {
            return self::fail(400, 'The game id must be 32 lower case hex characters.', 'bad_request');
        }
        $json = json_decode($raw, true);
        if (! is_array($json) || ($json !== [] && array_is_list($json))) {
            return self::fail(400, 'Send the stats as a JSON object.', 'bad_request');
        }
        $version = $json['stats_version'] ?? null;
        if (! is_int($version) || $version < 1) {
            return self::fail(400, 'stats_version must be the file\'s statsVersion, a whole number of at least 1.', 'bad_request');
        }
        $file = is_string($json['file'] ?? null) ? base64_decode($json['file'], true) : false;
        if ($file === false || $file === '') {
            return self::fail(400, 'file must be the gzip file in base64.', 'bad_request');
        }
        if (DB::table('replay')->where('game_id', $gameId)->where('state', 'listed')->doesntExist()) {
            return self::fail(404, 'The hub has no listed replay with this game id.', 'not_listed');
        }
        $waiting = self::waitingFor($gameId);
        if ($waiting !== null) {
            return self::fail(409, $waiting[1], $waiting[0]);
        }

        $sha256 = hash('sha256', $file);
        $same = DB::table('replay_stats_submission')->where('game_id', $gameId)->where('user_id', $auth->userId)
            ->where('sha256', $sha256)->where('stats_version', $version)->first();
        if ($same !== null) {
            return ['status' => 200, 'body' => ['stats' => self::answer($same)]];
        }

        $id = DB::table('replay_stats_submission')->insertGetId([
            'game_id' => $gameId, 'user_id' => $auth->userId, 'stats_version' => $version, 'sha256' => $sha256,
            'size' => strlen($file), 'file' => $file, 'state' => 'checking', 'sent_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
        CheckReplayStats::dispatch($id);

        return ['status' => 202, 'body' => ['stats' => self::answer(DB::table('replay_stats_submission')->where('id', $id)->first())]];
    }

    /**
     * Checks one file. Answers its new state or refusal reason, or null when
     * it is not waiting for a check.
     */
    public static function check(int $id): ?string
    {
        $row = DB::table('replay_stats_submission')->where('id', $id)->where('state', 'checking')->first();
        if ($row === null) {
            return null;
        }
        if (DB::table('replay')->where('game_id', $row->game_id)->where('state', 'listed')->doesntExist()) {
            return self::refuse($row, 'not_listed', 'The replay is no longer listed.');
        }
        $waiting = self::waitingFor($row->game_id);
        if ($waiting !== null) {
            return self::refuse($row, ...$waiting);
        }
        $stats = MatchStats::read((string) $row->file);
        if (is_string($stats)) {
            return self::refuse($row, 'unreadable', $stats);
        }
        if ($stats->statsVersion() !== (int) $row->stats_version) {
            return self::refuse($row, 'version_mismatch', "The file's statsVersion is {$stats->statsVersion()}, and stats_version was sent as {$row->stats_version}.");
        }
        if ($stats->gameId() !== $row->game_id) {
            return self::refuse($row, 'wrong_game', 'The file is for game '.json_encode($stats->gameId()).'.');
        }
        $difference = self::countDifference($row->game_id, $stats);
        if ($difference !== null) {
            return self::refuse($row, ...$difference);
        }

        return self::keep($row);
    }

    /** Refuses a file whose check failed on every try. */
    public static function failed(int $id, string $why): ?string
    {
        $row = DB::table('replay_stats_submission')->where('id', $id)->where('state', 'checking')->first();

        return $row === null ? null : self::refuse($row, 'check_failed', 'The check did not finish: '.$why);
    }

    /**
     * The gzip file a replay keeps, when `$sha256` is its hash. Null when the
     * replay keeps no file or a different one.
     */
    public static function file(string $gameId, string $sha256): ?string
    {
        $file = DB::table('replay_stats')->where('game_id', $gameId)->where('sha256', $sha256)->value('file');

        return $file === null ? null : (string) $file;
    }

    /**
     * Why the replay cannot take a file yet, as a reason and detail, or null
     * when it can.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function waitingFor(string $gameId): ?array
    {
        if (DB::table('replay_analysis')->where('game_id', $gameId)->doesntExist()) {
            return ['no_analysis', 'The replay has no kept analysis to check the file against. Send the analysis first.'];
        }
        if (DB::table('replay_track')->where('game_id', $gameId)->where('state', 'listed')->doesntExist()) {
            return ['no_track', 'The replay has no listed track. Send the track first.'];
        }

        return null;
    }

    /**
     * The first team whose started, or lost and replaced, rows differ from the
     * kept analysis's created or destroyed lines. Only teams on the analysis's
     * game over line are compared, as the writer checks only those.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function countDifference(string $gameId, MatchStats $stats): ?array
    {
        $file = $stats->unitCounts();
        if ($file === null) {
            return ['no_composition', 'The file has no composition, so its unit counts cannot be checked.'];
        }
        $log = AnalysisLog::parse((string) DB::table('replay_analysis')->where('game_id', $gameId)->value('events'));
        if (is_string($log)) {
            return ['check_failed', 'The kept analysis no longer reads: '.$log];
        }
        foreach ($log->unitCounts() as $team => $want) {
            $got = $file[$team] ?? ['created' => 0, 'destroyed' => 0];
            if ($got['created'] !== $want['created']) {
                return ['count_mismatch', "The file has {$got['created']} started rows for team {$team}, and the analysis {$want['created']} unit_created lines."];
            }
            if ($got['destroyed'] !== $want['destroyed']) {
                return ['count_mismatch', "The file has {$got['destroyed']} lost and replaced rows for team {$team}, and the analysis {$want['destroyed']} unit_destroyed lines."];
            }
        }

        return null;
    }

    private static function keep(object $row): string
    {
        return DB::transaction(function () use ($row) {
            if (DB::table('replay_stats_submission')->where('id', $row->id)->where('state', 'checking')->lockForUpdate()->doesntExist()) {
                return 'checked';
            }
            $kept = DB::table('replay_stats')->where('game_id', $row->game_id)->lockForUpdate()->first(['submission_id', 'stats_version']);
            $version = (int) $row->stats_version;
            $state = $kept === null || $version >= (int) $kept->stats_version ? 'kept' : 'older';
            $now = now('UTC')->format('Y-m-d H:i:s.u');
            if ($state === 'kept') {
                if ($kept !== null) {
                    DB::table('replay_stats_submission')->where('id', $kept->submission_id)->update(['state' => 'older']);
                }
                DB::table('replay_stats')->upsert([[
                    'game_id' => $row->game_id, 'stats_version' => $version, 'submission_id' => $row->id, 'sha256' => $row->sha256,
                    'size' => $row->size, 'file' => $row->file, 'kept_at' => $now,
                ]], ['game_id'], ['stats_version', 'submission_id', 'sha256', 'size', 'file', 'kept_at']);
            }
            DB::table('replay_stats_submission')->where('id', $row->id)->update(['state' => $state, 'file' => null, 'checked_at' => $now]);

            return $state;
        });
    }

    private static function refuse(object $row, string $reason, string $detail): string
    {
        DB::table('replay_stats_submission')->where('id', $row->id)->where('state', 'checking')->update([
            'state' => 'refused', 'reason' => $reason, 'detail' => mb_substr($detail, 0, 2000),
            'file' => null, 'checked_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);

        return $reason;
    }

    /** @return array<string, mixed> */
    private static function answer(object $row): array
    {
        return ['id' => (int) $row->id, 'game_id' => $row->game_id, 'stats_version' => (int) $row->stats_version,
            'state' => $row->state, 'reason' => $row->reason];
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private static function fail(int $status, string $message, string $reason): array
    {
        return ['status' => $status, 'body' => ['error' => $message, 'reason' => $reason]];
    }
}
