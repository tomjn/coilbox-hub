<?php

namespace App\Domain\Replays;

use App\Data\Values;
use App\Support\Bearer;
use Carbon\CarbonImmutable;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * What a replay runner can do with the queue: claim a replay, renew the claim
 * while it works, and end it with done or fail. A claim is one row in
 * `replay_work_claim`, keyed by the replay's game id, so only one runner can
 * hold a replay. Each method answers a status, a body (null for none) and
 * headers, and the controller turns that into a response.
 */
final class RunnerWork
{
    public const REASONS = ['no_replay', 'no_engine', 'no_game', 'no_map', 'diverged', 'timeout', 'crashed', 'refused'];

    /** The most a MariaDB `TEXT` column holds, in bytes. */
    private const DETAIL_BYTES = 65535;

    /**
     * Gives the runner the next replay it can take, or says why not.
     *
     * @return array{status: int, body: ?array<string, mixed>, headers: array<string, string>}
     */
    public static function claim(Bearer $auth, string $raw): array
    {
        $request = RunnerRequest::parse($raw);
        if (is_string($request)) {
            return self::refuse(400, $request, 'bad_request');
        }

        $logger = (int) config('hub.runners.logger_version');
        $recorder = (int) config('hub.runners.recorder_version');
        if ($request->loggerVersion < $logger - 1 || $request->recorderVersion < $recorder - 1) {
            return self::refuse(409, 'This runner is out of date. Update it to take work.', 'outdated', [
                'logger_version' => $logger, 'recorder_version' => $recorder,
            ]);
        }

        $open = DB::table('replay_work_claim')->where('user_id', $auth->userId)->where('expires_at', '>', Values::now())->count();
        if ($open >= (int) config('hub.runners.open_claims')) {
            return self::refuse(409, 'This account holds as many replays as it may. Finish one first.', 'too_many_claims');
        }

        // Another runner may take the replay between the query and the insert.
        // The insert then fails on the primary key and the query, which now
        // leaves that replay out, gives the next one.
        while (($next = RunnerQueue::next($request, $auth->userId)) !== null) {
            $replay = DB::table('replay')->where('game_id', $next->game_id)->first();
            if ($replay === null || ReplayPage::replayUrl($replay) === null) {
                break;
            }
            $claim = self::reserve($auth, $request, $next->need, $replay);
            if ($claim !== null) {
                return ['status' => 201, 'body' => self::body($claim, $replay), 'headers' => []];
            }
        }

        return ['status' => 204, 'body' => null, 'headers' => ['Retry-After' => (string) (int) config('hub.runners.idle_seconds')]];
    }

    /** @return array{status: int, body: ?array<string, mixed>, headers: array<string, string>} */
    public static function renew(Bearer $auth, string $id): array
    {
        $claim = self::find($auth, $id);
        $replay = $claim === null ? null : DB::table('replay')->where('game_id', $claim->game_id)->where('state', 'listed')->first();
        if ($claim === null || $replay === null || ReplayPage::replayUrl($replay) === null) {
            return self::lapsed();
        }

        $expires = self::expiry();
        DB::table('replay_work_claim')->where('id', $id)->where('user_id', $auth->userId)->update(['expires_at' => $expires]);
        $claim->expires_at = $expires;

        return ['status' => 200, 'body' => self::body($claim, $replay), 'headers' => []];
    }

    /** @return array{status: int, body: ?array<string, mixed>, headers: array<string, string>} */
    public static function done(Bearer $auth, string $id): array
    {
        return self::find($auth, $id) !== null && self::release($auth, $id) ? self::ended() : self::lapsed();
    }

    /** @return array{status: int, body: ?array<string, mixed>, headers: array<string, string>} */
    public static function fail(Bearer $auth, string $id, string $raw): array
    {
        $claim = self::find($auth, $id);
        if ($claim === null) {
            return self::lapsed();
        }

        $json = json_decode($raw, true);
        $reason = is_array($json) ? ($json['reason'] ?? null) : null;
        $detail = is_array($json) ? ($json['detail'] ?? null) : null;
        if (! is_string($reason) || ! in_array($reason, self::REASONS, true)) {
            return self::refuse(400, 'reason must be one of '.implode(', ', self::REASONS).'.', 'bad_request');
        }
        if ($detail !== null && (! is_string($detail) || strlen($detail) > self::DETAIL_BYTES)) {
            return self::refuse(400, 'detail must be text of at most '.self::DETAIL_BYTES.' bytes.', 'bad_request');
        }

        $kept = DB::transaction(function () use ($auth, $id, $claim, $reason, $detail): bool {
            if (! self::release($auth, $id)) {
                return false;
            }
            DB::table('replay_work_failure')->insert([
                'game_id' => $claim->game_id, 'user_id' => $claim->user_id, 'runner' => $claim->runner, 'platform' => $claim->platform,
                'logger_version' => $claim->logger_version, 'recorder_version' => $claim->recorder_version,
                'reason' => $reason, 'detail' => $detail, 'failed_at' => Values::now(),
            ]);

            return true;
        });

        return $kept ? self::ended() : self::lapsed();
    }

    /**
     * Holds the replay for the runner. Clears the replay's claim if it has run
     * out, then inserts. Null when another runner holds the replay.
     */
    private static function reserve(Bearer $auth, RunnerRequest $request, string $need, object $replay): ?object
    {
        $now = Values::now();
        $claim = (object) [
            'game_id' => $replay->game_id, 'id' => (string) Str::uuid(), 'user_id' => $auth->userId, 'runner' => $request->runner,
            'platform' => $request->platform, 'logger_version' => $request->loggerVersion, 'recorder_version' => $request->recorderVersion,
            'need' => $need, 'claimed_at' => $now, 'expires_at' => self::expiry(),
        ];

        try {
            DB::transaction(function () use ($claim, $now): void {
                DB::table('replay_work_claim')->where('game_id', $claim->game_id)->where('expires_at', '<=', $now)->delete();
                DB::table('replay_work_claim')->insert((array) $claim);
            });
        } catch (UniqueConstraintViolationException|DeadlockException) {
            return null;
        }

        return $claim;
    }

    /** The caller's own claim, whether or not it has run out, or null. */
    private static function find(Bearer $auth, string $id): ?object
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        return DB::table('replay_work_claim')->where('id', $id)->where('user_id', $auth->userId)->first();
    }

    /** Deletes the caller's claim. False when it was already gone. */
    private static function release(Bearer $auth, string $id): bool
    {
        return DB::table('replay_work_claim')->where('id', $id)->where('user_id', $auth->userId)->delete() === 1;
    }

    /** The stored form of now plus the lease. */
    private static function expiry(): string
    {
        return CarbonImmutable::now('UTC')->addSeconds((int) config('hub.runners.lease_seconds'))->format('Y-m-d H:i:s.u');
    }

    /** @return array<string, mixed> */
    private static function body(object $claim, object $replay): array
    {
        return ['claim' => [
            'id' => $claim->id,
            'expires_at' => CarbonImmutable::parse((string) $claim->expires_at, 'UTC')->getTimestamp(),
            'need' => $claim->need,
            'replay' => [
                'game_id' => $replay->game_id,
                'url' => ReplayPage::replayUrl($replay),
                'sha256' => $replay->sha256,
                'size' => (int) $replay->size,
                'engine' => $replay->engine,
                'game' => $replay->game,
                'game_version' => $replay->game_version,
                'map' => $replay->map,
                'duration' => $replay->duration === null ? null : (int) $replay->duration,
            ],
        ]];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @return array{status: int, body: array<string, mixed>, headers: array<string, string>}
     */
    private static function refuse(int $status, string $message, string $reason, array $extra = []): array
    {
        return ['status' => $status, 'body' => ['error' => $message, 'reason' => $reason] + $extra, 'headers' => []];
    }

    /** @return array{status: int, body: array<string, mixed>, headers: array<string, string>} */
    private static function lapsed(): array
    {
        return self::refuse(404, 'This claim has run out or is not yours. Stop work on the replay.', 'lapsed');
    }

    /** @return array{status: int, body: null, headers: array<string, string>} */
    private static function ended(): array
    {
        return ['status' => 204, 'body' => null, 'headers' => []];
    }
}
