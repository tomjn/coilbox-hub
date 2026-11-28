<?php

namespace App\Http\Controllers\Widgets;

use App\Domain\Widgets\Widgets;
use App\Http\Controllers\Controller;
use App\Support\Api;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

/** `GET /api/v1/widgets/{id}`, which Coilbox reads before it installs a widget from its source address. */
class WidgetApiController extends Controller
{
    public function show(string $id): JsonResponse
    {
        $widget = Widgets::find($id);
        if ($widget === null) {
            return Api::error('Widget not found.', 404);
        }

        return Api::json(Widgets::api($widget));
    }

    public function preflight(): Response
    {
        return Api::preflight();
    }
}
