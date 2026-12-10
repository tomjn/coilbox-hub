<?php

namespace App\Support;

use App\Auth\HubAccounts;
use App\Auth\HubTokens;
use App\Data\Client;
use App\Data\Data;
use App\Domain\Profile\Profiles;
use App\Domain\Replays\AutohostKeys;
use App\Domain\Replays\RunnerKeys;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The desktop app's sign in on `/api/v1`. Coilbox sends its access token as `Authorization: Bearer <token>`.
 * The token is a hub token (`id|secret`), an autohost key or a runner key, all checked on
 * the hub, and nothing else in the request is trusted about who is calling.
 * Supabase's tokens stopped working in #636.
 *
 * {@see authenticate()} returns either the caller or the 401 response to send
 * back, so a controller returns early when it gets a JsonResponse.
 */
final class Bearer
{
    /**
     * @param  array<string, mixed>  $user
     * @param  object{id: string, user_id: string, label: string}|null  $autohost  the autohost key the caller used, if any
     * @param  object{id: string, user_id: string, label: string}|null  $runnerKey  the runner key the caller used, if any
     */
    private function __construct(
        public readonly array $user,
        public readonly string $userId,
        public readonly Client $client,
        public readonly ?object $autohost = null,
        public readonly ?object $runnerKey = null,
    ) {}

    public static function token(Request $request): ?string
    {
        $header = trim((string) $request->header('Authorization', ''));
        if (! preg_match('/^Bearer\s+(.+)$/i', $header, $m)) {
            return null;
        }
        $token = trim($m[1]);

        return $token === '' ? null : $token;
    }

    /**
     * The caller, or the 401 the Next app answered with. An autohost key
     * (#751) is taken only where `$autohost` says the route allows one. A
     * runner key is taken only where `$runner` is set, and there an autohost
     * key is taken too.
     */
    public static function authenticate(Request $request, bool $autohost = false, bool $runner = false): self|JsonResponse
    {
        $token = self::token($request);
        if ($token === null) {
            return Api::error('Send an access token as "Authorization: Bearer <token>".', 401);
        }
        if (RunnerKeys::isKey($token)) {
            if (! $runner) {
                return Api::error('A runner key can only take replay work and send its results.', 401);
            }
            $key = RunnerKeys::use($token);
            $user = $key === null ? null : HubAccounts::user($key->user_id);
            if ($user === null) {
                return Api::error('That runner key is not valid. Make a new one on your account page.', 401);
            }

            return new self($user, $key->user_id, Data::forUser($key->user_id, 'aal1'), runnerKey: $key);
        }
        if (AutohostKeys::isKey($token)) {
            if (! ($autohost || $runner)) {
                return Api::error('An autohost key can only send replays.', 401);
            }
            $key = AutohostKeys::use($token);
            $user = $key === null ? null : HubAccounts::user($key->user_id);
            if ($user === null) {
                return Api::error('That autohost key is not valid. Ask a moderator for a new one.', 401);
            }

            return new self($user, $key->user_id, Data::forUser($key->user_id, 'aal1'), $key);
        }
        $userId = HubTokens::userIdFor($token);
        $user = $userId === null ? null : HubAccounts::user($userId);
        if ($user === null) {
            return Api::error('That access token is not valid. Sign in again and use a fresh one.', 401);
        }
        Profiles::seed($user);

        // Coilbox does not ask for an authenticator code, so aal1.
        return new self($user, $userId, Data::forUser($userId, 'aal1'));
    }
}
