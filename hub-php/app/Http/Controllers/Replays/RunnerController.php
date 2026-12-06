<?php

namespace App\Http\Controllers\Replays;

use App\Domain\Replays\RunnerLogins;
use App\Domain\Replays\RunnerWork;
use App\Http\Controllers\Controller;
use App\Support\Api;
use App\Support\Bearer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;

/** `/api/v1/runner/claims` and `/api/v1/runner/logins`, for replay runners. */
class RunnerController extends Controller
{
    /** Starts a sign in from the runner's terminal. No key, so it is limited by address with `runner-login`. */
    public function login(Request $request): JsonResponse|Response
    {
        return self::answer(RunnerLogins::start($request->getContent()));
    }

    public function token(Request $request): JsonResponse|Response
    {
        return self::answer(RunnerLogins::token($request->getContent()));
    }

    public function claim(Request $request): JsonResponse|Response
    {
        $auth = Bearer::authenticate($request, runner: true);

        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        return self::tooMany($auth->userId) ?? self::answer(RunnerWork::claim($auth, $request->getContent()));
    }

    public function renew(Request $request, string $id): JsonResponse|Response
    {
        $auth = Bearer::authenticate($request, runner: true);

        return $auth instanceof JsonResponse ? $auth : self::answer(RunnerWork::renew($auth, $id));
    }

    public function done(Request $request, string $id): JsonResponse|Response
    {
        $auth = Bearer::authenticate($request, runner: true);

        return $auth instanceof JsonResponse ? $auth : self::answer(RunnerWork::done($auth, $id));
    }

    public function fail(Request $request, string $id): JsonResponse|Response
    {
        $auth = Bearer::authenticate($request, runner: true);

        return $auth instanceof JsonResponse ? $auth : self::answer(RunnerWork::fail($auth, $id, $request->getContent()));
    }

    /** The kept log for a replay the runner holds a claim on (#903). */
    public function log(Request $request, string $id): JsonResponse|Response
    {
        $auth = Bearer::authenticate($request, runner: true);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        $result = RunnerWork::log($auth, $id);
        if (is_string($result['body'])) {
            return new Response($result['body'], $result['status'], $result['headers'] + Api::CORS_HEADERS + ['Cache-Control' => 'no-store']);
        }

        return self::answer($result);
    }

    public function preflight(): Response
    {
        return Api::preflight();
    }

    /**
     * Counts a claim against the account. Gives the `429` once the account has
     * made 120 in five minutes. The 120 is a choice and not a measurement. It is
     * counted by account after the key is checked, so a made up key makes no
     * entry. Four runners that obey the wait the hub gives send 4 in five minutes.
     */
    private static function tooMany(string $userId): ?JsonResponse
    {
        $key = 'runner-claim|'.$userId;
        // Counting first means two requests at once cannot both slip under the limit.
        if (RateLimiter::hit($key, 300) > 120) {
            return Api::json(
                ['error' => 'Too many claims from this account. Wait for the time the hub gave, then ask again.', 'reason' => 'too_many_requests'],
                429,
                'no-store',
            )->withHeaders(['Retry-After' => (string) RateLimiter::availableIn($key)]);
        }

        return null;
    }

    /**
     * A `204` has no body, so it is a plain response with the API's headers.
     *
     * @param  array{status: int, body: ?array<string, mixed>, headers: array<string, string>}  $result
     */
    private static function answer(array $result): JsonResponse|Response
    {
        if ($result['body'] === null) {
            return new Response('', $result['status'], $result['headers'] + Api::CORS_HEADERS + ['Cache-Control' => 'no-store']);
        }

        return Api::json($result['body'], $result['status'], 'no-store')->withHeaders($result['headers']);
    }
}
