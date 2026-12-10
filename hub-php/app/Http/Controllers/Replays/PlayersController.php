<?php

namespace App\Http\Controllers\Replays;

use App\Auth\HubSession;
use App\Domain\Gallery\GalleryQuery;
use App\Domain\Gallery\SearchParams;
use App\Domain\Moderation\Access;
use App\Domain\Replays\LobbyServers;
use App\Domain\Replays\PlayerClaims;
use App\Domain\Replays\PlayerPage;
use App\Domain\Replays\Players;
use App\Domain\Replays\ReplayList;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * The player search (#795), `/players/{server}/{account}` and the lookup
 * address Coilbox opens (#793), and the claimant's settings on that page
 * (#797). A page whose claimant hid it shows only that, to everyone but them.
 */
class PlayersController extends Controller
{
    public function index(Request $request): View
    {
        $params = SearchParams::fromRequest($request);
        // Not `?:`, which would drop a search for "0".
        [$name, $slug] = array_map(function (string $key) use ($params) {
            $value = trim($params->get($key) ?? '');

            return $value === '' ? null : $value;
        }, ['q', 'server']);
        $server = $slug === null ? null : (LobbyServers::named($slug) ?? abort(404));
        $page = GalleryQuery::parsePage($params->get('page'), Players::PAGE_SIZE) ?? 1;
        $found = Players::search($name, $server?->slug, $page);

        return view('players.index', [
            'name' => $name,
            'server' => $server,
            'players' => $found['players'],
            'count' => $found['count'],
            'workedOut' => Players::latestChange($found['players']),
            'page' => $page,
            'lastPage' => max(1, (int) ceil($found['count'] / Players::PAGE_SIZE)),
        ]);
    }

    public function show(Request $request, string $server, string $account): Response
    {
        $number = Players::number($account);
        $serverId = $number === null ? null : DB::table('lobby_server')->where('slug', $server)->value('id');
        // Read by server and account, so a claim made before any replay can be managed on the same address.
        $claim = $serverId === null ? null : PlayerClaims::of((int) $serverId, $number);
        $userId = HubSession::userId();
        $owner = $claim !== null && $claim->user_id === $userId;
        // Asked only when a claim is there to remove, so most views ask nothing.
        $moderator = $claim !== null && $userId !== null && ! $owner && Access::isModerator(HubSession::caller());
        $path = $number === null ? '' : Players::href($server, $number);
        if ($claim !== null && $claim->hide_page && ! $owner) {
            return response()->view('players.hidden', ['path' => $path, 'moderator' => $moderator]);
        }
        $player = $number === null ? null : Players::find($server, $number);
        $claimView = ['path' => $path, 'claim' => $claim, 'claimant' => $claim === null ? null : self::claimant($claim), 'owner' => $owner, 'moderator' => $moderator];
        if ($player === null) {
            // Shown on any named server, so the note after removing a claim still appears.
            return self::unknown(claim: $serverId === null ? [] : $claimView);
        }
        $page = $request->query('page');
        $page = GalleryQuery::parsePage(is_string($page) ? $page : null, PlayerPage::REPLAYS) ?? 1;
        $replays = PlayerPage::replays((int) $player->id, $page);
        $figures = PlayerPage::figures($player);
        if ($claim !== null && $claim->hide_names && ! $owner) {
            $figures['names'] = [];
        }

        return response()->view('players.show', $claimView + [
            'player' => $player,
            'figures' => $figures,
            'workedOut' => Players::workedOut($player),
            'replays' => $replays,
            'maps' => ReplayList::maps(array_column($replays, 'map')),
            'page' => $page,
            'lastPage' => max(1, (int) ceil($player->replays / PlayerPage::REPLAYS)),
        ]);
    }

    /** The claimant's settings, from the form on their page. */
    public function saveClaim(Request $request, string $server, string $account): RedirectResponse
    {
        [$serverId, $number, $path] = self::claimed($server, $account);
        $userId = HubSession::userId();
        if ($userId === null) {
            return redirect('/sign-in?next='.rawurlencode($path));
        }
        $settings = ['hide_page' => $request->boolean('hide_page'), 'hide_names' => $request->boolean('hide_names'), 'show_owner' => $request->boolean('show_owner')];
        if (! PlayerClaims::save($userId, $serverId, $number, $settings)) {
            abort(403);
        }

        return redirect($path)->with('playerClaim', 'saved');
    }

    /** Removes the claim, for its owner or a moderator. */
    public function removeClaim(string $server, string $account): RedirectResponse
    {
        [$serverId, $number, $path] = self::claimed($server, $account);
        $userId = HubSession::userId();
        if ($userId === null) {
            return redirect('/sign-in?next='.rawurlencode($path));
        }
        $claim = PlayerClaims::of($serverId, $number) ?? abort(404);
        if ($claim->user_id !== $userId && ! Access::isModerator(HubSession::caller())) {
            abort(403);
        }
        // A moderator removes whichever claim stands. An owner removes only their own, in case it changed hands since the check.
        $removed = PlayerClaims::remove($userId, $serverId, $number, $claim->user_id === $userId ? $userId : null);

        return redirect($path)->with('playerClaim', $removed ? 'removed' : 'notRemoved');
    }

    /**
     * The server id, account number and page address a claim route names.
     *
     * @return array{0: int, 1: int, 2: string}
     */
    private static function claimed(string $server, string $account): array
    {
        $number = Players::number($account) ?? abort(404);
        $id = DB::table('lobby_server')->where('slug', $server)->value('id') ?? abort(404);

        return [(int) $id, $number, Players::href($server, $number)];
    }

    /** Coilbox knows a lobby server's host and port, not the hub's name for it. */
    public function lookup(Request $request): RedirectResponse|Response
    {
        [$host, $port, $account] = array_map(fn (string $key) => $request->query($key), ['host', 'port', 'account']);
        $port = is_string($port) ? Players::number($port) : null;
        $account = is_string($account) ? Players::number($account) : null;
        $address = is_string($host) && $port !== null ? LobbyServers::address($host, $port) : null;
        $server = $address === null ? null : LobbyServers::at($address['host'], $address['port']);
        $player = $server === null || $account === null ? null : Players::onServer((int) $server->id, $account);
        if ($player === null) {
            return self::unknown();
        }

        return $server->slug === null ? self::unknown(unnamed: true) : redirect('/players/'.$server->slug.'/'.$account);
    }

    /**
     * `$unnamed` when the hub has the player but their server has no address
     * name to make a page's address from. `$claim` is the claim box's data
     * when an account with no replay yet is claimed.
     *
     * @param  array<string, mixed>  $claim
     */
    private static function unknown(bool $unnamed = false, array $claim = []): Response
    {
        return response()->view('players.unknown', ['unnamed' => $unnamed, 'claimView' => $claim], 404);
    }

    /** The claimant's display name now, or the one they had when they claimed. */
    private static function claimant(object $claim): string
    {
        return DB::table('profile')->where('user_id', $claim->user_id)->value('display_name') ?: $claim->requested_by_name;
    }
}
