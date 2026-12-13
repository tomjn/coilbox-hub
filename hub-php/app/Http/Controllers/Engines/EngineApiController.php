<?php

namespace App\Http\Controllers\Engines;

use App\Domain\Downloads\Downloads;
use App\Domain\Engines\EngineFilename;
use App\Domain\Engines\Engines;
use App\Domain\Maps\Js;
use App\Http\Controllers\Controller;
use App\Support\Api;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/** The public list of engines Coilbox offers, with the mirrors that hold each one. */
class EngineApiController extends Controller
{
    public function index(Request $request): BaseResponse
    {
        $platform = $request->query('platform');
        if ($platform !== null && (! is_string($platform) || ! in_array($platform, EngineFilename::PLATFORMS, true))) {
            return Api::error('Unknown platform. Use one of: '.implode(', ', EngineFilename::PLATFORMS).'.', 400);
        }

        // Coilbox cannot download an engine that no healthy mirror holds.
        $engines = array_values(array_filter(Engines::listed($platform), fn (array $e) => $e['sources'] !== []));
        $engines = array_map(function (array $e) {
            unset($e['id']);

            return $e;
        }, $engines);

        return Api::json(['engines' => $engines], 200, 'no-store');
    }

    /**
     * Coilbox pings this once it has downloaded a hub engine build. Fire and
     * forget, so success is a bare 204. No sign in. The build is named by its
     * hash, and one that is not listed is a 404.
     */
    public function downloaded(Request $request): BaseResponse
    {
        if (! Js::parse($request->getContent(), $body)) {
            return Api::error('The request body must be JSON.', 400);
        }
        $sha256 = is_object($body) ? ($body->sha256 ?? null) : null;
        if (! is_string($sha256) || preg_match('/\A[0-9a-f]{64}\z/', $sha256) !== 1) {
            return Api::error('"sha256" must be the build\'s SHA-256, 64 lowercase hex characters.', 400);
        }

        if (! Downloads::record('engine', $sha256, $request)) {
            return Api::error('No such engine.', 404);
        }

        return new Response('', 204, Api::CORS_HEADERS);
    }

    public function preflight(): Response
    {
        return Api::preflight();
    }
}
