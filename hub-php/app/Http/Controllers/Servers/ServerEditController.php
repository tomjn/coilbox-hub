<?php

namespace App\Http\Controllers\Servers;

use App\Auth\HubSession;
use App\Domain\Games\GameBranding;
use App\Domain\Moderation\Access;
use App\Domain\Replays\LobbyServerEdit;
use App\Domain\Replays\LobbyServerOwnership;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Claiming and branding a lobby server's page (#809): `/servers/{slug}/edit`
 * for its owner or a moderator, and the ownership request from its page. A
 * moderator answers it on `/moderation/ownership`. The form here writes only
 * the branding. Moderators change protocol, TLS and the self-signed tick on
 * the server's moderation form, and addresses and the address name on the
 * list of servers.
 */
class ServerEditController extends Controller
{
    public function edit(string $slug): View|RedirectResponse
    {
        $server = self::editable($slug);
        if ($server instanceof RedirectResponse) {
            return $server;
        }

        return view('servers.edit', ['server' => $server, 'maxImageKb' => intdiv(GameBranding::MAX_BYTES, 1024)]);
    }

    public function save(Request $request, string $slug): RedirectResponse
    {
        $server = self::editable($slug);
        if ($server instanceof RedirectResponse) {
            return $server;
        }
        $input = $request->only(['label', 'description', 'website', 'discord', 'listed']);
        $saved = LobbyServerEdit::saveBranding((int) $server->id, $input);
        $back = self::back($slug, $saved);

        return $saved['ok'] ? $back : $back->withInput($input);
    }

    public function uploadPicture(Request $request, string $slug): RedirectResponse
    {
        $server = self::editable($slug);
        if ($server instanceof RedirectResponse) {
            return $server;
        }

        return self::back($slug, LobbyServerEdit::uploadPicture((int) $server->id, (string) $request->input('kind', ''),
            $request->file('image'), (string) $request->input('note', '')));
    }

    public function removePicture(Request $request, string $slug): RedirectResponse
    {
        $server = self::editable($slug);
        if ($server instanceof RedirectResponse) {
            return $server;
        }

        return self::back($slug, LobbyServerEdit::removePicture((int) $server->id, (string) $request->input('kind', '')));
    }

    public function requestOwnership(Request $request, string $slug): RedirectResponse
    {
        $page = '/servers/'.rawurlencode($slug);
        $userId = HubSession::userId();
        if ($userId === null) {
            return redirect('/sign-in?next='.rawurlencode($page));
        }
        $server = DB::table('lobby_server')->where('slug', $slug)->first(['id']) ?? abort(404);
        $note = $request->input('note');

        return redirect($page)->with('serverOwnership', LobbyServerOwnership::request($userId, (int) $server->id, is_string($note) ? $note : ''));
    }

    /** Whether this visitor may brand the server: its owner or a moderator. */
    public static function mayEdit(object $server): bool
    {
        $userId = HubSession::userId();

        return $userId !== null && (LobbyServerOwnership::owns($userId, $server) || Access::isModerator(HubSession::client()));
    }

    private static function editable(string $slug): object
    {
        if (HubSession::userId() === null) {
            return redirect('/sign-in?next='.rawurlencode('/servers/'.rawurlencode($slug).'/edit'));
        }
        $server = DB::table('lobby_server')->where('slug', $slug)->first() ?? abort(404);

        return self::mayEdit($server) ? $server : abort(403);
    }

    /** @param array{ok: bool, message: string} $state */
    private static function back(string $slug, array $state): RedirectResponse
    {
        return redirect('/servers/'.rawurlencode($slug).'/edit')->with('lobbyServersState', $state);
    }
}
