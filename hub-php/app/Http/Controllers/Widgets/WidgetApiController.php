<?php

namespace App\Http\Controllers\Widgets;

use App\Domain\Downloads\Downloads;
use App\Domain\Widgets\WidgetAdd;
use App\Domain\Widgets\Widgets;
use App\Http\Controllers\Controller;
use App\Support\Api;
use App\Support\Bearer;
use App\Support\Site;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /api/v1/widgets/{id}`, which Coilbox reads before it installs a widget
 * from its source address, and `POST /api/v1/widgets`, which adds a listing
 * (#711). `docs/widget-listings.md` is the contract.
 */
class WidgetApiController extends Controller
{
    public function store(Request $request, WidgetAdd $add): JsonResponse
    {
        $auth = Bearer::authenticate($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        $body = json_decode($request->getContent(), true);
        if (! is_array($body) || array_is_list($body)) {
            return self::refused(['reason' => 'invalid', 'message' => 'The request body must be a JSON object.', 'status' => 400]);
        }

        $details = WidgetAdd::details($body);
        if (! $details['ok']) {
            return self::refused($details);
        }
        $checked = $add->check($body['source_url'] ?? null, $body['games'] ?? null);
        if (! $checked['ok']) {
            return self::refused($checked);
        }
        $saved = WidgetAdd::save($checked, $details['values']);
        if (! $saved['ok']) {
            return self::refused($saved);
        }

        return Api::json(self::listing((array) Widgets::find($saved['id'])), 201, 'no-store');
    }

    public function show(string $id): JsonResponse
    {
        $widget = Widgets::find($id);
        if ($widget === null) {
            return Api::error('Widget not found.', 404);
        }

        return Api::json(Widgets::api($widget));
    }

    /**
     * Coilbox pings this once a widget from a listing has been installed.
     * Fire and forget, so success is a bare 204. No sign in.
     */
    public function installed(Request $request, string $id): JsonResponse|Response
    {
        // Nothing is counted for an id that never existed or a removed listing.
        if (! Downloads::record('widget', $id, $request)) {
            return Api::error('Widget not found.', 404);
        }

        return new Response('', 204, Api::CORS_HEADERS);
    }

    /** @param array<string, mixed> $refusal From {@see WidgetAdd}. */
    private static function refused(array $refusal): JsonResponse
    {
        $body = ['error' => $refusal['message'], 'reason' => $refusal['reason']];
        if (isset($refusal['widget'])) {
            $body['widget'] = self::listing($refusal['widget']);
        }

        return Api::json($body, $refusal['status'], 'no-store');
    }

    /**
     * The `GET` answer with the listing's page address.
     *
     * @param  array<string, mixed>  $widget
     * @return array<string, mixed>
     */
    private static function listing(array $widget): array
    {
        return Widgets::api($widget) + ['page_url' => Site::url().Widgets::pagePath($widget['id'])];
    }

    public function preflight(): Response
    {
        return Api::preflight();
    }
}
