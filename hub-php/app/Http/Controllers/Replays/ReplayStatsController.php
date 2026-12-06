<?php

namespace App\Http\Controllers\Replays;

use App\Domain\Replays\ReplayStats;
use App\Http\Controllers\Controller;
use App\Support\Api;
use App\Support\Bearer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A replay's match stats file (#900): signed-in Coilbox users, autohost keys
 * and runner keys send one, and anyone reads the kept one by its hash.
 */
class ReplayStatsController extends Controller
{
    /** The kept file never changes under its hash, so it is held for a year. */
    private const KEPT_CACHE = 'public, max-age=31536000, immutable';

    public function store(Request $request, string $gameId): JsonResponse
    {
        $auth = Bearer::authenticate($request, runner: true);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $result = ReplayStats::submit($auth, $gameId, $request->getContent());

        return Api::json($result['body'], $result['status'], 'no-store');
    }

    /**
     * The kept file as JSON. It is stored as gzip, so a client that takes gzip
     * is sent the stored bytes as they are.
     */
    public function show(Request $request, string $gameId, string $sha256): Response|JsonResponse
    {
        $file = ReplayStats::file($gameId, $sha256);
        if ($file === null) {
            return Api::json(['error' => 'The replay keeps no match stats file with this hash.', 'reason' => 'not_found'], 404, 'no-store');
        }
        $headers = Api::CORS_HEADERS + ['Content-Type' => 'application/json', 'Cache-Control' => self::KEPT_CACHE, 'Vary' => 'Accept-Encoding'];
        if (str_contains(strtolower((string) $request->header('Accept-Encoding')), 'gzip')) {
            return new Response($file, 200, $headers + ['Content-Encoding' => 'gzip']);
        }

        return new Response((string) gzdecode($file), 200, $headers);
    }

    public function preflight(): Response
    {
        return Api::preflight();
    }
}
