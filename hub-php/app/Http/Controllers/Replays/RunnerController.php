<?php

namespace App\Http\Controllers\Replays;

use App\Domain\Replays\RunnerWork;
use App\Http\Controllers\Controller;
use App\Support\Api;
use App\Support\Bearer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** `/api/v1/runner/claims`, for replay runners. */
class RunnerController extends Controller
{
    public function claim(Request $request): JsonResponse|Response
    {
        $auth = Bearer::authenticate($request, runner: true);

        return $auth instanceof JsonResponse ? $auth : self::answer(RunnerWork::claim($auth, $request->getContent()));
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

    public function preflight(): Response
    {
        return Api::preflight();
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
