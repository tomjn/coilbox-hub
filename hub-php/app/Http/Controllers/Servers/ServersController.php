<?php

namespace App\Http\Controllers\Servers;

use App\Auth\HubSession;
use App\Domain\Replays\LobbyServerOwnership;
use App\Domain\Replays\LobbyServerPages;
use App\Http\Controllers\Controller;
use App\Supabase\Local\Values;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/** `/servers` and each lobby server's page (#808). */
class ServersController extends Controller
{
    public function index(): View
    {
        return view('servers.index', ['servers' => LobbyServerPages::listed(), 'workedOut' => Values::now()]);
    }

    public function show(string $slug): View
    {
        $server = LobbyServerPages::find($slug) ?? abort(404);
        $userId = HubSession::userId();
        $row = (object) ['owner_user_id' => DB::table('lobby_server')->where('id', $server['id'])->value('owner_user_id')];
        // Signed in and not the owner. Signed out visitors see nothing to ask.
        $canAsk = $userId !== null && ! LobbyServerOwnership::owns($userId, $row);

        return view('servers.show', [
            'server' => $server,
            'workedOut' => Values::now(),
            'canEdit' => ServerEditController::mayEdit($row),
            'canAsk' => $canAsk,
            'asked' => $canAsk && LobbyServerOwnership::asked($userId, $server['id']),
        ]);
    }
}
