<?php

namespace App\Http\Controllers\Gallery;

use App\Domain\Engines\EngineUploaders;
use App\Domain\Moderation\Access;
use App\Domain\Profile\Author;
use App\Domain\Replays\ReplaySeeders;
use App\Http\Controllers\Controller;
use App\Support\Api;
use App\Support\Bearer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The signed in account's display name (#439), for the desktop app to show in
 * place of a name built from provider metadata. Ported from
 * `app/api/v1/profile/route.ts`.
 */
class ProfileApiController extends Controller
{
    /**
     * The answer belongs to whoever sent the token, so it is `private,
     * no-store`. A shared cache holding it would hand one person's name to
     * the next caller.
     */
    public function show(Request $request): JsonResponse
    {
        $auth = Bearer::authenticate($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $moderator = Access::isModerator($auth->client);

        return Api::json([
            'display_name' => Author::displayName($auth->client, $auth->userId),
            'can_upload_engines' => $moderator || EngineUploaders::has($auth->userId),
            'can_seed_replays' => $moderator || ReplaySeeders::has($auth->userId),
        ], 200, 'private, no-store');
    }
}
