<?php

namespace App\Domain\Replays;

use App\Auth\HubAccounts;
use App\Support\Site;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * A replay runner signing in from its terminal (#892). The runner starts a
 * login and gets a device code and a user code. Its owner types the user code
 * on `/add-runner` and approves or refuses. The runner asks with the device
 * code until it gets an answer. On approval the hub makes an ordinary runner
 * key and hands it over once. Methods that answer the API give a status, a
 * body and headers, as {@see RunnerWork} does.
 */
final class RunnerLogins
{
    /** No vowels, so a code cannot spell a word. 20 letters, 8 of them, give 25,600,000,000 codes. */
    public const ALPHABET = 'BCDFGHJKLMNPQRSTVWXZ';

    private const CODE_LENGTH = 8;

    /**
     * Starts a login for the runner the body describes.
     *
     * @return array{status: int, body: array<string, mixed>, headers: array<string, string>}
     */
    public static function start(string $raw): array
    {
        $json = RunnerRequest::object($raw);
        $runner = is_string($json) ? $json : RunnerRequest::runner($json);
        if (is_string($runner)) {
            return self::refuse(400, $runner, 'bad_request');
        }
        $outdated = RunnerWork::outdated($runner['logger_version'], $runner['recorder_version']);
        if ($outdated !== null) {
            return $outdated;
        }

        $seconds = (int) config('hub.runners.login_seconds');
        $now = CarbonImmutable::now('UTC');
        // A clash on either code is so unlikely that trying again until one
        // goes in never loops more than once in practice.
        while (true) {
            $deviceCode = Str::random(40);
            $userCode = self::newUserCode();
            try {
                DB::table('runner_login')->insert([
                    'id' => (string) Str::uuid(), 'device_hash' => hash('sha256', $deviceCode), 'user_code' => $userCode,
                    'runner' => $runner['runner'], 'platform' => $runner['platform'],
                    'logger_version' => $runner['logger_version'], 'recorder_version' => $runner['recorder_version'],
                    'state' => 'pending', 'user_id' => null,
                    'created_at' => $now->format('Y-m-d H:i:s.u'), 'expires_at' => $now->addSeconds($seconds)->format('Y-m-d H:i:s.u'),
                ]);
                break;
            } catch (UniqueConstraintViolationException) {
                continue;
            }
        }

        return ['status' => 201, 'body' => ['login' => [
            'device_code' => $deviceCode,
            'user_code' => self::shown($userCode),
            'verification_url' => Site::url().'/add-runner',
            'expires_in' => $seconds,
            'interval' => (int) config('hub.runners.login_interval'),
        ]], 'headers' => []];
    }

    /**
     * The owner's answer to the login the device code belongs to, or the key
     * once they approved.
     *
     * @return array{status: int, body: array<string, mixed>, headers: array<string, string>}
     */
    public static function token(string $raw): array
    {
        $json = RunnerRequest::object($raw);
        if (is_string($json)) {
            return self::refuse(400, $json, 'bad_request');
        }
        $deviceCode = $json['device_code'] ?? null;
        if (! is_string($deviceCode)) {
            return self::refuse(400, 'device_code must be text.', 'bad_request');
        }
        $login = self::byDeviceCode($deviceCode);
        if ($login === null) {
            return self::expired();
        }

        // Counted by login, so a made up device code makes no entry.
        $interval = (int) config('hub.runners.login_interval');
        $limit = 'runner-login-poll|'.$login->id;
        if (RateLimiter::hit($limit, $interval) > 1) {
            return self::refuse(429, 'Ask again after the interval the hub gave.', 'too_many_requests', [], [
                'Retry-After' => (string) max(1, RateLimiter::availableIn($limit)),
            ]);
        }

        if ($login->state === 'pending') {
            return ['status' => 202, 'body' => ['state' => 'pending'], 'headers' => []];
        }
        if ($login->state === 'denied') {
            return self::refuse(403, 'The owner refused this runner. Stop asking.', 'denied');
        }
        $key = self::handOver($deviceCode);

        return $key === null ? self::expired() : ['status' => 200, 'body' => ['key' => $key], 'headers' => []];
    }

    /**
     * Makes the key for an approved login and ends the login. One conditional
     * update decides which request makes it, so two that arrive together get
     * one key between them. Null for the request that lost, or when the login
     * is not approved, has run out, or its account is gone.
     */
    public static function handOver(string $deviceCode): ?string
    {
        $login = self::byDeviceCode($deviceCode);
        if ($login === null || $login->state !== 'approved') {
            return null;
        }
        $won = DB::table('runner_login')->where('id', $login->id)->where('state', 'approved')
            ->where('expires_at', '>', now('UTC')->format('Y-m-d H:i:s.u'))->update(['state' => 'handed']) === 1;
        if (! $won) {
            return null;
        }
        try {
            return HubAccounts::active((string) $login->user_id) ? RunnerKeys::create((string) $login->user_id, $login->runner) : null;
        } finally {
            DB::table('runner_login')->where('id', $login->id)->delete();
        }
    }

    /**
     * The waiting login with the code the owner typed, ignoring case, spaces
     * and the hyphen. Null for a wrong code and for one that ran out alike.
     */
    public static function byUserCode(mixed $typed): ?object
    {
        if (! is_string($typed)) {
            return null;
        }
        $code = preg_replace('/[\s-]+/u', '', mb_strtoupper($typed));
        if (! is_string($code) || preg_match('/^['.self::ALPHABET.']{'.self::CODE_LENGTH.'}$/', $code) !== 1) {
            return null;
        }

        return self::waiting()->where('user_code', $code)->first();
    }

    /** The waiting login with this id, or null once it is answered or has run out. */
    public static function pending(string $id): ?object
    {
        return self::waiting()->where('id', $id)->first();
    }

    /** Approves or refuses a waiting login. False when it was answered already, has run out, or the account may not answer. */
    public static function answer(string $id, string $userId, bool $approve): bool
    {
        if (! HubAccounts::active($userId)) {
            return false;
        }

        return self::waiting()->where('id', $id)
            ->update(['state' => $approve ? 'approved' : 'denied', 'user_id' => $userId]) === 1;
    }

    /** The code as the owner sees it, in two groups of four. */
    public static function shown(string $userCode): string
    {
        return substr($userCode, 0, 4).'-'.substr($userCode, 4);
    }

    /** Deletes logins that have run out. */
    public static function prune(): int
    {
        return DB::table('runner_login')->where('expires_at', '<=', now('UTC')->format('Y-m-d H:i:s.u'))->delete();
    }

    /** Deletes the logins an account answered, for an account that was deleted. */
    public static function forgetAccount(string $userId): void
    {
        DB::table('runner_login')->where('user_id', $userId)->delete();
    }

    private static function newUserCode(): string
    {
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }

    private static function byDeviceCode(string $deviceCode): ?object
    {
        return DB::table('runner_login')->where('device_hash', hash('sha256', $deviceCode))
            ->where('state', '!=', 'handed')->where('expires_at', '>', now('UTC')->format('Y-m-d H:i:s.u'))->first();
    }

    private static function waiting(): Builder
    {
        return DB::table('runner_login')->where('state', 'pending')->where('expires_at', '>', now('UTC')->format('Y-m-d H:i:s.u'));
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
    private static function expired(): array
    {
        return self::refuse(404, 'There is no such login. It ran out, its key was handed over, or it never started. Start again.', 'expired');
    }
}
