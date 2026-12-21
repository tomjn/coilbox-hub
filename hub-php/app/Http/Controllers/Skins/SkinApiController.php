<?php

namespace App\Http\Controllers\Skins;

use App\Domain\Downloads\Downloads;
use App\Domain\Skins\SkinAdd;
use App\Domain\Skins\Skins;
use App\Http\Controllers\Controller;
use App\Support\Api;
use App\Support\Bearer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /api/v1/skins/{id}` and `POST /api/v1/skins`, which adds a listing
 * (#974). `docs/skin-listings.md` is the contract.
 */
class SkinApiController extends Controller
{
    public function store(Request $request, SkinAdd $add): JsonResponse
    {
        $auth = Bearer::authenticate($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        $body = json_decode($request->getContent(), true);
        if (! is_array($body) || array_is_list($body)) {
            return self::refused(['reason' => 'invalid', 'message' => 'The request body must be a JSON object.', 'status' => 400]);
        }

        $checked = $add->check($body['repo'] ?? null);
        if (! $checked['ok']) {
            return self::refused($checked);
        }
        $saved = SkinAdd::save($checked);
        if (! $saved['ok']) {
            return self::refused($saved);
        }

        return Api::json(Skins::api((array) Skins::find($saved['id'])), 201, 'no-store');
    }

    public function show(string $id): JsonResponse
    {
        $skin = Skins::find($id);
        if ($skin === null) {
            return Api::error('Skin not found.', 404);
        }

        return Api::json(Skins::api($skin));
    }

    /**
     * Coilbox pings this once a skin from a listing has been installed. Fire
     * and forget, so success is a bare 204. No sign in.
     */
    public function installed(Request $request, string $id): JsonResponse|Response
    {
        // Nothing is counted for an id that never existed or a removed listing.
        if (! Downloads::record('skin', $id, $request)) {
            return Api::error('Skin not found.', 404);
        }

        return new Response('', 204, Api::CORS_HEADERS);
    }

    /** @param array<string, mixed> $refusal From {@see SkinAdd}. */
    private static function refused(array $refusal): JsonResponse
    {
        $body = ['error' => $refusal['message'], 'reason' => $refusal['reason']];
        if (isset($refusal['skin'])) {
            $body['skin'] = Skins::api($refusal['skin']);
        }

        return Api::json($body, $refusal['status'], 'no-store');
    }

    public function preflight(): Response
    {
        return Api::preflight();
    }
}
