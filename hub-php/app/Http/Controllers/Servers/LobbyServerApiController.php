<?php

namespace App\Http\Controllers\Servers;

use App\Domain\Replays\LobbyServerList;
use App\Http\Controllers\Controller;
use App\Support\Api;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/** `GET /api/v1/lobby-servers`, the desktop app's list of lobby servers (#810). */
class LobbyServerApiController extends Controller
{
    public function preflight(): Response
    {
        return Api::preflight();
    }

    /** A failed read is a 503, not an empty list, which would say the hub lists no server. */
    public function index(): JsonResponse
    {
        try {
            return Api::json(LobbyServerList::body());
        } catch (QueryException $e) {
            Log::error('GET /api/v1/lobby-servers: the servers could not be read', ['error' => $e->getMessage()]);

            return Api::error('The lobby servers could not be read just now.', 503);
        }
    }
}
