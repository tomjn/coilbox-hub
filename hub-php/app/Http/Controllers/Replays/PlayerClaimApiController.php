<?php

namespace App\Http\Controllers\Replays;

use App\Domain\Replays\LobbyServers;
use App\Domain\Replays\PlayerClaims;
use App\Domain\Replays\Players;
use App\Http\Controllers\Controller;
use App\Support\Api;
use App\Support\Bearer;
use App\Support\Site;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** `POST /api/v1/players/claims`: Coilbox claims a player page for the signed in hub user (#797). See `docs/player-claims.md`. */
class PlayerClaimApiController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $auth = Bearer::authenticate($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }
        $json = json_decode($request->getContent(), true);
        [$host, $port, $account] = is_array($json) ? [$json['host'] ?? null, self::whole($json['port'] ?? null), self::whole($json['account'] ?? null)] : [null, null, null];
        $address = is_string($host) && $port !== null ? LobbyServers::address($host, $port) : null;
        // Account 0 means the lobby gave none, so no replay has it.
        if ($address === null || $account === null || $account < 1) {
            return Api::error('Send JSON with "host", "port" and "account": the lobby server\'s host name, a port from 1 to 65535 and an account number above 0.', 400);
        }
        $server = LobbyServers::at($address['host'], $address['port']);
        if ($server === null) {
            return Api::error('The hub does not know a lobby server at that address.', 404);
        }
        $state = PlayerClaims::claim($auth->userId, (int) $server->id, $account);

        return Api::json([
            'state' => $state,
            'page' => $server->slug === null ? null : Site::absolute(Players::href((string) $server->slug, $account)),
        ], 200, 'no-store');
    }

    public function preflight(): Response
    {
        return Api::preflight();
    }

    /** A whole number of zero or more, sent as a number or as digits. */
    private static function whole(mixed $value): ?int
    {
        return match (true) {
            is_int($value) => $value >= 0 ? $value : null,
            is_string($value) => Players::number($value),
            default => null,
        };
    }
}
