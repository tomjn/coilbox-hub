<?php

namespace App\Http\Controllers\Moderation;

use App\Auth\HubSession;
use App\Domain\Moderation\Access;
use App\Domain\Moderation\Waiting;
use App\Domain\Replays\LobbyServers;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** `/moderation/lobby-servers`, the lobby servers replays are played on (#789). */
class LobbyServersController extends ModerationController
{
    private const PAGE = '/moderation/lobby-servers';

    public function index(): View|RedirectResponse
    {
        if (Access::moderatorClient() === null) {
            return Access::refuse(self::PAGE);
        }

        return view('moderation.lobby-servers', [
            'servers' => LobbyServers::all(),
            'unknown' => LobbyServers::unknown(),
            'conflicts' => LobbyServers::conflicts(),
            'conflictCount' => DB::table('replay')->where('lobby_conflict', true)->count(),
        ]);
    }

    public function create(Request $request): RedirectResponse
    {
        if (Access::moderatorClient() === null) {
            return $this->back(self::PAGE);
        }
        $error = LobbyServers::create((string) $request->input('label', ''), (string) $request->input('host', ''),
            self::port($request), (string) HubSession::userId());

        return $this->done($error, 'Server added. Replays sent with its address now belong to it.');
    }

    public function delete(Request $request): RedirectResponse
    {
        if (Access::moderatorClient() === null) {
            return $this->back(self::PAGE);
        }
        $done = LobbyServers::delete((int) $request->input('id', 0));

        return $this->done($done ? null : 'That server was already removed.', 'Server removed. Its replays keep their addresses, with no server.');
    }

    public function setSlug(Request $request): RedirectResponse
    {
        if (Access::moderatorClient() === null) {
            return $this->back(self::PAGE);
        }
        $slug = trim((string) $request->input('slug', ''));
        $error = LobbyServers::setSlug((int) $request->input('id', 0), $slug);

        return $this->done($error, $slug === '' ? 'Address name taken away.' : 'Address name set.');
    }

    public function addAddress(Request $request): RedirectResponse
    {
        if (Access::moderatorClient() === null) {
            return $this->back(self::PAGE);
        }
        $error = LobbyServers::addAddress((int) $request->input('id', 0), (string) $request->input('host', ''), self::port($request));

        return $this->done($error, 'Address added. Replays sent with it now belong to this server.');
    }

    public function removeAddress(Request $request): RedirectResponse
    {
        if (Access::moderatorClient() === null) {
            return $this->back(self::PAGE);
        }
        $done = LobbyServers::removeAddress((int) $request->input('id', 0));

        return $this->done($done ? null : 'That address was already removed.', 'Address removed. Replays sent with it keep it, with no server.');
    }

    private function done(?string $error, string $message): RedirectResponse
    {
        Waiting::forget();
        $state = $error === null ? ['ok' => true, 'message' => $message] : ['ok' => false, 'message' => $error];

        return redirect()->back(fallback: self::PAGE)->with('lobbyServersState', $state);
    }

    private static function port(Request $request): int
    {
        $port = trim((string) $request->input('port', ''));

        return ctype_digit($port) && strlen($port) <= 5 ? (int) $port : 0;
    }
}
