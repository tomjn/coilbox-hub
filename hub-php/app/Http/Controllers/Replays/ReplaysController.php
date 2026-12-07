<?php

namespace App\Http\Controllers\Replays;

use App\Auth\HubSession;
use App\Domain\Gallery\SearchParams;
use App\Domain\Moderation\Access;
use App\Domain\Replays\Advantage;
use App\Domain\Replays\Armies;
use App\Domain\Replays\Battles;
use App\Domain\Replays\EconomyHealth;
use App\Domain\Replays\HeatPicture;
use App\Domain\Replays\MatchFigures;
use App\Domain\Replays\PlayerClaims;
use App\Domain\Replays\Players;
use App\Domain\Replays\RecordedFactions;
use App\Domain\Replays\ReplayList;
use App\Domain\Replays\ReplayModeration;
use App\Domain\Replays\ReplayPage;
use App\Domain\Replays\Scouting;
use App\Domain\Replays\UnitStats;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/** `/replays`, the list of shared match replays, and each replay's page. */
class ReplaysController extends Controller
{
    public function index(Request $request): View
    {
        $filters = ReplayList::parseFilters(SearchParams::fromRequest($request)->toRecord());
        // The chosen game's start units and factions, read once for the options, the faction choice and the list.
        $known = $filters['game'] === null ? null : RecordedFactions::of([$filters['game']]);
        $options = ReplayList::options($filters, $known);
        // A faction or version the chosen game has no replay of is left over from another game, so it is not applied.
        if ($filters['game'] !== null) {
            $filters['faction'] = ReplayList::offeredFaction($filters['game'], $filters['faction'], $options['factions'], $known);
            $filters['version'] = in_array($filters['version'], $options['versions'], true) ? $filters['version'] : null;
        }
        $page = ReplayList::page($filters, $known);
        $player = $filters['account'] === null ? null : Players::find($filters['server'], $filters['account']);
        $hidden = $player !== null && (bool) PlayerClaims::of((int) $player->lobby_server_id, (int) $player->account_id)?->hide_page;

        return view('replays.index', [
            'filters' => $filters,
            // The player the list is filtered to, null when there is no filter, the hub has no such player or they hid their page.
            'player' => $hidden ? null : $player,
            'playerHidden' => $hidden,
            'replays' => $page['replays'],
            'count' => $page['count'],
            'maps' => ReplayList::maps(array_column($page['replays'], 'map')),
            'options' => $options,
            'lastPage' => max(1, (int) ceil($page['count'] / ReplayList::PAGE_SIZE)),
        ]);
    }

    /**
     * One replay's page. The panel's tab, the opening's length, the build
     * orders' list and the event filter are in the query string, so each
     * works without JavaScript and a link keeps them.
     */
    public function show(Request $request, string $gameId): View
    {
        $replay = ReplayPage::load($gameId);
        abort_if($replay === null, 404);

        $tab = (string) $request->query('tab', 'summary');
        // The Armies, Battles and Units tabs are offered only with a stats file the hub can read. The Economy tab needs the history or a stats file for its advantage chart (#915).
        $hasStats = MatchFigures::kept($gameId);
        if (! isset(ReplayPage::TABS[$tab]) || ($tab === 'economy' && $replay['history'] === null && ! $hasStats) || (in_array($tab, ['armies', 'battles', 'units'], true) && ! $hasStats)) {
            $tab = 'summary';
        }
        $show = (string) $request->query('show', 'all');
        $minutes = trim((string) $request->query('minutes', ''));
        $heat = (string) $request->query('heat', '');
        $value = (string) $request->query('value', 'metal');

        // Read only for the tab that draws them.
        $ready = $tab === 'builds' ? ReplayPage::ready($replay) : null;
        $figures = in_array($tab, ['summary', 'armies', 'battles', 'economy', 'units'], true) && $hasStats ? MatchFigures::of($gameId) : null;
        // Awards show only on the Summary tab, so they come from the file read for its grid.
        if ($tab === 'summary' && $figures !== null) {
            $replay = ReplayPage::withFileAwards($replay, $figures->stats());
        }
        // When each side first saw its enemies (#968), on the Summary tab.
        $scouting = $tab === 'summary' && $figures !== null ? (new Scouting($figures->stats(), $replay['builds']))->sides() : [];
        $armies = $tab === 'armies' && $figures !== null ? new Armies($figures->stats()) : null;
        $battles = $tab === 'battles' && $figures !== null ? new Battles($figures->stats(), $replay['builds']) : null;
        $advantage = $tab === 'economy' && $figures !== null ? new Advantage($figures->stats(), $replay['builds']) : null;
        $economy = $tab === 'economy' && $figures !== null ? new EconomyHealth($figures->stats(), $replay['builds']) : null;
        $units = $tab === 'units' && $figures !== null ? new UnitStats($figures->stats(), $replay['builds']) : null;
        // The Units tab's team, sort and chosen unit type, as names in the address so it works without JavaScript (#911).
        $unitTeam = $units?->team($request->query('team'));
        $unitSort = UnitStats::sort((string) $request->query('sort', ''));
        $unitRows = $unitTeam === null ? [] : $units->rows($unitTeam, $unitSort);
        $unitRow = null;
        foreach ($unitRows as $row) {
            if ($row['name'] === $request->query('unit')) {
                $unitRow = $row;
            }
        }
        // The unit types the tab draws tiles or rows for.
        $tiled = match (true) {
            $armies !== null => array_column($armies->types(), 'name'),
            $battles !== null => $battles->typeNames(),
            $unitTeam !== null => $units->typeNames($unitTeam, $unitRow['type'] ?? null),
            $scouting !== [] => array_values(array_unique(array_merge(...array_map(fn ($side) => array_column($side['types'], 'name'), $scouting)))),
            default => [],
        };

        return view('replays.show', [
            'replay' => $replay,
            'tab' => $tab,
            'show' => isset(ReplayPage::SHOW[$show]) ? $show : 'all',
            // Coilbox's `parseCutMinutes`: anything that is not a number from zero up is the whole match.
            'minutes' => is_numeric($minutes) && (float) $minutes >= 0 ? (float) $minutes : null,
            // The map card's heat layer, the first it has when the address names none it has.
            'heat' => isset($replay['map_card']['layers'][$heat]) ? $heat : array_key_first($replay['map_card']['layers']),
            // What the living value chart counts.
            'value' => $value === 'energy' ? 'energy' : 'metal',
            'ready' => $ready,
            // The match stats file's figures, for the Summary tab's grid (#905), the Armies tab (#906) and the Battles tab (#914).
            'figures' => $figures,
            'hasStats' => $hasStats,
            'armies' => $armies,
            'scouting' => $scouting,
            'battles' => $battles,
            // The Economy tab's advantage chart (#915), and which share it shows.
            'advantage' => $advantage,
            'advantageChoice' => Advantage::choice((string) $request->query('advantage', 'army')),
            // Each player's stalls, losses to full storage and idle factories (#907).
            'economy' => $economy,
            // How each unit type did over the match (#911).
            'units' => $units,
            'unitTeam' => $unitTeam,
            'unitSort' => $unitSort,
            'unitRows' => $unitRows,
            'unitRow' => $unitRow,
            'unitMatchups' => $unitRow === null ? null : $units->matchups($unitTeam, $unitRow['type']),
            // The unit types the game's catalogue has a page for, which the Units tab links.
            'catalogued' => $tab === 'units' ? ReplayPage::catalogued($replay, $tiled) : [],
            // Which list the build orders' time axis shows when there are ready times (#780). First finished unless the address asks for orders.
            'list' => $request->query('list') === 'orders' ? 'orders' : 'ready',
            'buildpics' => match ($tab) {
                'builds' => ReplayPage::buildpics($replay, $ready),
                'summary', 'armies', 'battles', 'units' => $tiled === [] ? [] : ReplayPage::buildpics($replay, null, $tiled),
                default => [],
            },
            // Each unit's name in the catalogue, by unit name, for the Armies and Battles tabs' tiles and the Units tab's rows.
            'unitNames' => ReplayPage::unitNames($replay, $tiled),
            'signedIn' => HubSession::userId() !== null,
            // A moderator sees the forms that hide chat and take the replay down.
            'moderator' => Access::isModerator(HubSession::client()),
        ]);
    }

    /** The report form's target. The answer comes back on the replay page. */
    public function report(Request $request, string $gameId): RedirectResponse
    {
        $state = ReplayModeration::report(HubSession::client(), HubSession::userId(), $gameId, $request->input('reason'));

        return redirect('/replays/'.rawurlencode($gameId).'#replay-report')->with('replayReport', $state)
            ->withInput($state['ok'] ? [] : $request->only('reason'));
    }

    /** A heat layer drawn for the map card, one pixel per grid cell: orders, or deaths or damage from an analysis. */
    public function heat(Request $request, string $gameId): Response
    {
        $layer = ReplayPage::heat($gameId, (string) $request->query('layer', 'orders'));
        abort_if($layer === null, 404);

        return HeatPicture::response($layer);
    }
}
