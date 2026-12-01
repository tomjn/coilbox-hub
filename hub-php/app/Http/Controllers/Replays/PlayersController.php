<?php

namespace App\Http\Controllers\Replays;

use App\Domain\Gallery\GalleryQuery;
use App\Domain\Gallery\SearchParams;
use App\Domain\Replays\LobbyServers;
use App\Domain\Replays\PlayerPage;
use App\Domain\Replays\Players;
use App\Domain\Replays\ReplayList;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/** The player search (#795), `/players/{server}/{account}` and the lookup address Coilbox opens (#793). */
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
        $number = self::number($account);
        $player = $number === null ? null : Players::find($server, $number);
        if ($player === null) {
            return self::unknown();
        }
        $page = $request->query('page');
        $page = GalleryQuery::parsePage(is_string($page) ? $page : null, PlayerPage::REPLAYS) ?? 1;
        $replays = PlayerPage::replays((int) $player->id, $page);

        return response()->view('players.show', [
            'player' => $player,
            'figures' => PlayerPage::figures($player),
            'workedOut' => Players::workedOut($player),
            'replays' => $replays,
            'maps' => ReplayList::maps(array_column($replays, 'map')),
            'page' => $page,
            'lastPage' => max(1, (int) ceil($player->replays / PlayerPage::REPLAYS)),
        ]);
    }

    /** Coilbox knows a lobby server's host and port, not the hub's name for it. */
    public function lookup(Request $request): RedirectResponse|Response
    {
        [$host, $port, $account] = array_map(fn (string $key) => $request->query($key), ['host', 'port', 'account']);
        $port = is_string($port) ? self::number($port) : null;
        $account = is_string($account) ? self::number($account) : null;
        $address = is_string($host) && $port !== null ? LobbyServers::address($host, $port) : null;
        $server = $address === null ? null : LobbyServers::at($address['host'], $address['port']);
        $player = $server === null || $account === null ? null : Players::onServer((int) $server->id, $account);
        if ($player === null) {
            return self::unknown();
        }

        return $server->slug === null ? self::unknown(unnamed: true) : redirect('/players/'.$server->slug.'/'.$account);
    }

    /** `$unnamed` when the hub has the player but their server has no address name to make a page's address from. */
    private static function unknown(bool $unnamed = false): Response
    {
        return response()->view('players.unknown', ['unnamed' => $unnamed], 404);
    }

    /** Digits that fit a whole number, as an account number in a replay does, else null. */
    private static function number(string $value): ?int
    {
        $number = ctype_digit($value) ? filter_var(ltrim($value, '0') ?: '0', FILTER_VALIDATE_INT) : false;

        return $number === false ? null : $number;
    }
}
