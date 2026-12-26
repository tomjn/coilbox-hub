<?php

namespace App\Domain\Replays;

use App\Support\Bearer;
use App\Support\Site;
use App\Support\Text;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Database\QueryException;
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
    public const REASONS = ['no_replay', 'no_engine', 'no_game', 'no_map', 'diverged', 'timeout', 'crashed', 'refused', RunnerQueue::TRACK_UNUSABLE];

    /** How many characters of a failure's detail are kept, as for a refused analysis or file. */
    private const DETAIL_CHARACTERS = 2000;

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

        $outdated = self::outdated($request->loggerVersion, $request->recorderVersion, $request->statsVersion);
        if ($outdated !== null) {
            return $outdated;
        }

        $open = DB::table('replay_work_claim')->where('user_id', $auth->userId)->where('expires_at', '>', now('UTC')->format('Y-m-d H:i:s.u'))->count();
        if ($open >= (int) config('hub.runners.open_claims')) {
            return self::refuse(409, 'This account holds as many replays as it may. Finish one first.', 'too_many_claims', [], [
                'Retry-After' => (string) (int) config('hub.runners.idle_seconds'),
            ]);
        }

        // Between the query and the write another runner may take the replay, a
        // moderator may remove it, or its mirror may go off. The replay is then
        // left out and the query gives the next one. Each replay is tried once
        // in a request, so the loop ends.
        $tried = [];
        while (($next = RunnerQueue::next($request, $auth->userId, $tried)) !== null) {
            $tried[] = $next->game_id;
            $replay = DB::table('replay')->where('game_id', $next->game_id)->where('state', 'listed')->first();
            if ($replay === null || ReplayPage::replayUrl($replay) === null) {
                continue;
            }
            $track = null;
            if (in_array($next->need, RunnerQueue::STATS_NEEDS, true)) {
                $track = RunnerQueue::statsTrack(DB::table('replay_track')->where('replay_track.game_id', $replay->game_id))->first();
                if ($track === null || Tracks::url($track) === null) {
                    continue;
                }
            }
            $claim = self::reserve($auth, $request, $next->need, $replay, $track);
            if ($claim !== null) {
                return ['status' => 201, 'body' => self::body($claim, $replay, $track), 'headers' => []];
            }
        }

        return ['status' => 204, 'body' => null, 'headers' => ['Retry-After' => (string) (int) config('hub.runners.idle_seconds')]];
    }

    /**
     * The `409` for a runner below the hub's minimum logger or recorder
     * version, or more than one stats version behind, or null when it may take
     * work. The answer names the minimums, which are what the runner must
     * update to. It names the hub's stats version only to a runner that sent
     * one, so an older runner gets the body it always has.
     *
     * @return array{status: int, body: array<string, mixed>, headers: array<string, string>}|null
     */
    public static function outdated(int $loggerVersion, int $recorderVersion, ?int $statsVersion = null): ?array
    {
        $logger = (int) config('hub.runners.min_logger_version');
        $recorder = (int) config('hub.runners.min_recorder_version');
        $stats = (int) config('hub.runners.stats_version');
        if ($loggerVersion >= $logger && $recorderVersion >= $recorder && ($statsVersion === null || $statsVersion >= $stats - 1)) {
            return null;
        }

        return self::refuse(409, 'This runner is out of date. Update it to take work.', 'outdated', [
            'logger_version' => $logger, 'recorder_version' => $recorder,
        ] + ($statsVersion === null ? [] : ['stats_version' => $stats]));
    }

    /**
     * Moves the claim's expiry on. It depends on the claim row alone, so work
     * in progress is not dropped when the replay or its mirror changes.
     *
     * @return array{status: int, body: ?array<string, mixed>, headers: array<string, string>}
     */
    public static function renew(Bearer $auth, string $id): array
    {
        if (! Str::isUuid($id)) {
            return self::lapsed();
        }

        $expires = self::expiry();
        $changed = DB::table('replay_work_claim')->where('id', $id)->where('user_id', $auth->userId)->update(['expires_at' => $expires]);
        $claim = $changed === 1 ? self::find($auth, $id) : null;
        if ($claim === null) {
            return self::lapsed();
        }

        return ['status' => 200, 'body' => ['claim' => self::claimFields($claim)], 'headers' => []];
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
        if ($reason === RunnerQueue::TRACK_UNUSABLE && ! in_array($claim->need, RunnerQueue::STATS_NEEDS, true)) {
            return self::refuse(400, 'track_unusable is only for a stats or newer_stats claim.', 'bad_request');
        }
        if ($detail !== null && ! is_string($detail)) {
            return self::refuse(400, 'detail must be text.', 'bad_request');
        }
        $detail = $detail === null ? null : mb_substr(Text::unixLines($detail), 0, self::DETAIL_CHARACTERS);

        $kept = DB::transaction(function () use ($auth, $id, $claim, $reason, $detail): bool {
            if (! self::release($auth, $id)) {
                return false;
            }
            DB::table('replay_work_failure')->insert([
                'game_id' => $claim->game_id, 'user_id' => $claim->user_id, 'runner' => $claim->runner, 'platform' => $claim->platform,
                'logger_version' => $claim->logger_version, 'recorder_version' => $claim->recorder_version,
                'stats_version' => $claim->stats_version, 'track_sha256' => $claim->track_sha256,
                'reason' => $reason, 'detail' => $detail, 'failed_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);

            return true;
        });

        return $kept ? self::ended() : self::lapsed();
    }

    /**
     * The kept log of the replay the runner holds a claim on, as the stats
     * file is made from it. The log as text, or a refusal.
     *
     * @return array{status: int, body: array<string, mixed>|string, headers: array<string, string>}
     */
    public static function log(Bearer $auth, string $id): array
    {
        $claim = self::find($auth, $id);
        if ($claim === null) {
            return self::lapsed();
        }
        $events = DB::table('replay_analysis')->where('game_id', $claim->game_id)->value('events');
        if ($events === null) {
            return self::refuse(404, 'The replay has no kept analysis.', 'no_log');
        }

        return ['status' => 200, 'body' => (string) $events, 'headers' => ['Content-Type' => 'application/x-ndjson; charset=utf-8']];
    }

    /** Ends the replay's claim and drops its failures, for a replay a moderator removed. */
    public static function forgetReplay(string $gameId): void
    {
        DB::table('replay_work_claim')->where('game_id', $gameId)->delete();
        DB::table('replay_work_failure')->where('game_id', $gameId)->delete();
    }

    /** Ends the account's claims and drops its failures, for an account that was deleted. */
    public static function forgetAccount(string $userId): void
    {
        DB::table('replay_work_claim')->where('user_id', $userId)->delete();
        DB::table('replay_work_failure')->where('user_id', $userId)->delete();
    }

    /**
     * Holds the replay for the runner. One update takes over the replay's row
     * when its claim has run out, else one insert adds the row. Neither is in a
     * transaction, so there is no lock held between them to deadlock on.
     * Null when another runner got there first.
     */
    private static function reserve(Bearer $auth, RunnerRequest $request, string $need, object $replay, ?object $track): ?object
    {
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        $claim = (object) [
            'game_id' => $replay->game_id, 'id' => (string) Str::uuid(), 'user_id' => $auth->userId, 'runner' => $request->runner,
            'platform' => $request->platform, 'logger_version' => $request->loggerVersion, 'recorder_version' => $request->recorderVersion,
            'stats_version' => $request->statsVersion, 'track_sha256' => $track?->sha256, 'need' => $need, 'claimed_at' => $now, 'expires_at' => self::expiry(),
        ];
        $fields = (array) $claim;
        unset($fields['game_id']);

        try {
            $table = DB::table('replay_work_claim');
            if ((clone $table)->where('game_id', $claim->game_id)->where('expires_at', '<=', $now)->update($fields) === 1) {
                return $claim;
            }
            $table->insert((array) $claim);
        } catch (UniqueConstraintViolationException) {
            return null;
        } catch (QueryException $e) {
            if ((new ConcurrencyErrorDetector)->causedByConcurrencyError($e)) {
                return null;
            }
            throw $e;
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
    private static function body(object $claim, object $replay, ?object $track): array
    {
        $stats = $track === null ? [] : [
            'track' => ['url' => Tracks::url($track), 'sha256' => $track->sha256, 'size' => (int) $track->size],
            'log' => [
                'url' => Site::absolute('/api/v1/runner/claims/'.$claim->id.'/log'),
                'logger_version' => (int) DB::table('replay_analysis')->where('game_id', $replay->game_id)->value('logger_version'),
            ],
        ];

        return ['claim' => self::claimFields($claim) + $stats + ['replay' => [
            'game_id' => $replay->game_id,
            'url' => ReplayPage::replayUrl($replay),
            'sha256' => $replay->sha256,
            'size' => (int) $replay->size,
            'engine' => $replay->engine,
            'game' => $replay->game,
            'game_version' => $replay->game_version,
            'map' => $replay->map,
            'duration' => $replay->duration === null ? null : (int) $replay->duration,
        ]]];
    }

    /** @return array{id: string, need: string, expires_at: int, lease_seconds: int} */
    private static function claimFields(object $claim): array
    {
        return [
            'id' => $claim->id,
            'need' => $claim->need,
            'expires_at' => CarbonImmutable::parse((string) $claim->expires_at, 'UTC')->getTimestamp(),
            'lease_seconds' => (int) config('hub.runners.lease_seconds'),
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, string>  $headers
     * @return array{status: int, body: array<string, mixed>, headers: array<string, string>}
     */
    private static function refuse(int $status, string $message, string $reason, array $extra = [], array $headers = []): array
    {
        return ['status' => $status, 'body' => ['error' => $message, 'reason' => $reason] + $extra, 'headers' => $headers];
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
