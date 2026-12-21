<?php

namespace App\Http\Controllers\Moderation;

use App\Auth\HubSession;
use App\Domain\Games\GameBranding;
use App\Domain\Moderation\Access;
use App\Domain\Moderation\Waiting;
use App\Domain\Replays\LobbyServerEdit;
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
        if (Access::moderatorCaller() === null) {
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
        if (Access::moderatorCaller() === null) {
            return $this->back(self::PAGE);
        }
        $fields = array_map(fn ($v) => is_string($v) ? $v : '', $request->only(['label', 'host', 'slug']));
        $added = LobbyServers::add([
            'label' => $fields['label'] ?? '', 'host' => $fields['host'] ?? '', 'port' => self::port($request), 'slug' => $fields['slug'] ?? '',
        ] + self::connection($request), (string) HubSession::userId());
        if ($added['errors'] !== []) {
            Waiting::forget();

            return redirect(self::PAGE.'#lobby-add')
                ->with('lobbyServersState', ['ok' => false, 'message' => 'The server was not added. Check the fields marked below.'])
                // A plain array, because sessions are stored as JSON and a message bag does not survive that.
                ->with('lobbyServersProblems', $added['errors'])
                ->withInput($request->only(['label', 'host', 'port', 'slug', 'protocol', 'tls', 'self_signed']));
        }

        return $this->done(null, 'Server added. Replays sent with its address now belong to it. Its address name is '.$added['slug'].'.');
    }

    public function nameTheUnnamed(): RedirectResponse
    {
        if (Access::moderatorCaller() === null) {
            return $this->back(self::PAGE);
        }
        $named = LobbyServers::nameTheUnnamed();

        return $this->done(null, $named === 0 ? 'No server could be given an address name from its name.' : 'Gave '.$named.($named === 1 ? ' server an address name.' : ' servers address names.').' Check them below.');
    }

    public function delete(Request $request): RedirectResponse
    {
        if (Access::moderatorCaller() === null) {
            return $this->back(self::PAGE);
        }
        $done = LobbyServers::delete((int) $request->input('id', 0));

        return $this->done($done ? null : 'That server was already removed.', 'Server removed. Its replays keep their addresses, with no server.');
    }

    public function setSlug(Request $request): RedirectResponse
    {
        if (Access::moderatorCaller() === null) {
            return $this->back(self::PAGE);
        }
        $slug = trim((string) $request->input('slug', ''));
        $error = LobbyServers::setSlug((int) $request->input('id', 0), $slug);

        return $this->done($error, $slug === '' ? 'Address name taken away.' : 'Address name set.');
    }

    public function addAddress(Request $request): RedirectResponse
    {
        if (Access::moderatorCaller() === null) {
            return $this->back(self::PAGE);
        }
        $error = LobbyServers::addAddress((int) $request->input('id', 0), (string) $request->input('host', ''), self::port($request), self::connection($request));

        return $this->done($error, 'Address added. Replays sent with it now belong to this server.');
    }

    public function setConnection(Request $request): RedirectResponse
    {
        if (Access::moderatorCaller() === null) {
            return $this->back(self::PAGE);
        }
        $error = LobbyServers::setConnection((int) $request->input('id', 0), self::connection($request));

        return $this->done($error, 'Protocol and TLS saved for that address.');
    }

    public function removeAddress(Request $request): RedirectResponse
    {
        if (Access::moderatorCaller() === null) {
            return $this->back(self::PAGE);
        }
        $done = LobbyServers::removeAddress((int) $request->input('id', 0));

        return $this->done($done ? null : 'That address was already removed.', 'Address removed. Replays sent with it keep it, with no server.');
    }

    public function edit(string $id): View|RedirectResponse
    {
        if (Access::moderatorCaller() === null) {
            return Access::refuse(self::PAGE.'/'.$id);
        }
        $server = DB::table('lobby_server')->where('id', $id)->first() ?? abort(404);

        return view('moderation.lobby-server', ['server' => $server, 'maxImageKb' => intdiv(GameBranding::MAX_BYTES, 1024)]);
    }

    public function save(Request $request, string $id): RedirectResponse
    {
        if (Access::moderatorCaller() === null) {
            return $this->back(self::PAGE);
        }
        $input = $request->only(['label', 'description', 'website', 'discord', 'listed']);
        $saved = LobbyServerEdit::saveBranding((int) $id, $input);
        $back = $this->onPage($saved, self::PAGE.'/'.$id);

        return $saved['ok'] ? $back : $back->withInput($input);
    }

    public function saveMapService(Request $request, string $id): RedirectResponse
    {
        if (Access::moderatorCaller() === null) {
            return $this->back(self::PAGE);
        }
        $saved = LobbyServerEdit::saveMapService((int) $id, $request->input('map_service_url') ?? '');
        $back = $this->onPage($saved, self::PAGE.'/'.$id);

        return $saved['ok'] ? $back : $back->withInput($request->only('map_service_url'));
    }

    public function uploadPicture(Request $request, string $id): RedirectResponse
    {
        if (Access::moderatorCaller() === null) {
            return $this->back(self::PAGE);
        }

        return $this->onPage(LobbyServerEdit::uploadPicture((int) $id, (string) $request->input('kind', ''),
            $request->file('image'), (string) $request->input('note', '')), self::PAGE.'/'.$id);
    }

    public function removePicture(Request $request, string $id): RedirectResponse
    {
        if (Access::moderatorCaller() === null) {
            return $this->back(self::PAGE);
        }

        return $this->onPage(LobbyServerEdit::removePicture((int) $id, (string) $request->input('kind', '')), self::PAGE.'/'.$id);
    }

    /** @param array{ok: bool, message: string} $state */
    private function onPage(array $state, string $page): RedirectResponse
    {
        return redirect($page)->with('lobbyServersState', $state);
    }

    private function done(?string $error, string $message): RedirectResponse
    {
        Waiting::forget();
        $state = $error === null ? ['ok' => true, 'message' => $message] : ['ok' => false, 'message' => $error];

        return redirect()->back(fallback: self::PAGE)->with('lobbyServersState', $state);
    }

    /**
     * What the form says about how to connect. Anything that is not text is kept as it
     * came, so the domain class refuses it.
     *
     * @return array{protocol: mixed, tls: mixed, self_signed: bool}
     */
    private static function connection(Request $request): array
    {
        return ['protocol' => $request->input('protocol'), 'tls' => $request->input('tls'), 'self_signed' => $request->boolean('self_signed')];
    }

    private static function port(Request $request): int
    {
        $port = trim((string) $request->input('port', ''));

        return ctype_digit($port) && strlen($port) <= 5 ? (int) $port : 0;
    }
}
