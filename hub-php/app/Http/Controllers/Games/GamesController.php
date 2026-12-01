<?php

namespace App\Http\Controllers\Games;

use App\Domain\Downloads\Downloads;
use App\Domain\Games\Cached;
use App\Domain\Games\CardArt;
use App\Domain\Games\GameArt;
use App\Domain\Games\Js;
use App\Domain\Games\Labels;
use App\Domain\Games\Query;
use App\Domain\Games\RichText;
use App\Domain\Replays\GameTotals;
use App\Domain\Replays\ReplayList;
use App\Http\Controllers\Controller;
use App\Support\Nav;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** The games listing and one game's page. */
class GamesController extends Controller
{
    public function index(): View
    {
        $listing = Cached::gamesListing();
        $rows = Query::withoutMutators($listing['games']);
        $sides = Cached::gameSides(array_map(fn (array $game) => $game['shortname'], $rows));

        // Already featured first, so this is a split rather than a second sort.
        $featured = array_values(array_filter($rows, fn (array $game) => ($game['featured_at'] ?? null) !== null));

        return view('games.index', [
            'error' => $listing['error'],
            'rows' => $rows,
            'sides' => $sides,
            'art' => CardArt::forGames($rows, $sides),
            'featured' => $featured,
            'rest' => array_slice($rows, count($featured)),
        ]);
    }

    /** One game's page, `app/games/[shortname]/page.tsx`. */
    public function show(Request $request, string $shortname): View
    {
        $page = Cached::gamePage($shortname);
        if ($page === null) {
            abort(404);
        }

        $title = Labels::gameTitle($page);
        $commanders = Cached::gameSides([$page['shortname']])[$page['shortname']]['commanders'] ?? [];
        // A comparison needs two releases to compare.
        $releaseCount = count(Cached::gameReleases($page['shortname']));
        $factionSlots = false;
        foreach ($page['factions'] as $faction) {
            if ($faction['logo_path'] !== null || isset($commanders[$faction['key']])) {
                $factionSlots = true;
            }
        }
        $plain = $page['description'] !== null ? RichText::toPlainText($page['description']) : null;

        $onward = [
            ['href' => '/games/'.$page['shortname'].'/units', 'name' => 'Unit encyclopedia', 'detail' => Labels::gameCountLabel($page)],
            ['href' => '/games/'.$shortname.'/tree', 'name' => 'Build tree', 'detail' => 'What each faction can reach from its start units'],
        ];
        if ($releaseCount >= 2) {
            $onward[] = ['href' => '/games/'.$shortname.'/changes', 'name' => 'Release changes', 'detail' => 'What each release added, removed and changed'];
        }
        $onward[] = ['href' => '/gallery?game='.Js::encodeURIComponent($shortname), 'name' => 'Community items', 'detail' => Labels::itemCardLabel($page['item_count'])];
        // A replay names its game as the catalogue does. Counted outside the cached page, which a new replay does not refresh.
        $name = (string) $page['display_name'];
        $replays = $name === '' ? 0 : ReplayList::countOf('game', $name);
        if ($replays > 0) {
            $onward[] = ['href' => ReplayList::href([], ['game' => $name]), 'name' => 'Replays', 'detail' => $replays === 1 ? '1 shared match' : $replays.' shared matches'];
        }

        $version = $request->query('version');
        // Read outside the cached page too, for the same reason.
        $totals = $name === '' ? null : GameTotals::page($name, is_string($version) ? $version : null, $request->query('maps') === 'month');
        $replayTotals = self::withMapPages(self::withUnitLinks($page['shortname'], $totals));
        $banner = GameArt::fromRow($page, 'banner');

        return view('games.show', [
            'replayTotals' => $replayTotals,
            'unitPictures' => self::totalsPictures($page['shortname'], $replayTotals),
            'page' => $page,
            'title' => $title,
            'metaDescription' => $page['description'] ? $plain : $page['faction_count'].' factions and '.$page['unit_count'].' units on the hub.',
            'banner' => $banner,
            // A game with no banner of its own gets a row of its unit renders there.
            'bannerRenders' => $banner === null ? CardArt::forBanner($page['shortname']) : [],
            'factionRenders' => Cached::angledRenders([$page['shortname'] => array_values(array_column($commanders, 'unit_name'))])[$page['shortname']] ?? [],
            'logo' => GameArt::fromRow($page, 'logo'),
            'commanders' => $commanders,
            'factionSlots' => $factionSlots,
            'describes' => $plain !== null && Labels::saysMoreThanName($page, $plain),
            'onward' => $onward,
            // Read outside the cached page, which a download ping never refreshes.
            'downloadCounts' => Downloads::counts('game', $page['id'] ?? null),
            // Who is looking decides two things only: the owner or a moderator
            // gets the pen and the hide switch, and on a game nobody owns a
            // signed in visitor gets the ownership ask. Drawing a control is
            // all this decides. The action behind each asks the database again.
            'ownerControls' => self::shownTo($page['owner_user_id'] ?? null),
            'ownershipAsk' => ($page['owner_user_id'] ?? null) === null && Nav::current() !== null,
        ]);
    }

    /**
     * The replay tables' unit rows, each with `unit` set to its catalogue name
     * when the catalogue holds it, else null, so the page links only to units
     * that have a page.
     *
     * @param  array<string, mixed>|null  $totals
     * @return array<string, mixed>|null
     */
    private static function withUnitLinks(string $shortname, ?array $totals): ?array
    {
        if ($totals === null) {
            return null;
        }
        $catalogue = Cached::unitNameLabels($shortname);
        foreach (['orders', 'finished', 'killers'] as $section) {
            foreach ($totals[$section] as $i => $row) {
                $totals[$section][$i]['unit'] = $catalogue[Js::lower($row['key'])]['name'] ?? null;
            }
        }

        return $totals;
    }

    /**
     * The replay maps, each with `page` set to its catalogue title and slug when
     * the catalogue publishes it, else null.
     *
     * @param  array<string, mixed>|null  $totals
     * @return array<string, mixed>|null
     */
    private static function withMapPages(?array $totals): ?array
    {
        if ($totals === null) {
            return null;
        }
        $maps = ReplayList::maps(array_column($totals['maps']['rows'], 'map'));
        foreach ($totals['maps']['rows'] as $i => $row) {
            $totals['maps']['rows'][$i]['page'] = $maps[$row['map']] ?? null;
        }

        return $totals;
    }

    /**
     * The buildpic of each unit the replay tables link, keyed by unit name.
     * A unit with no buildpic of its own is left out, rather than shown with
     * a render or a placeholder in its place.
     *
     * @param  array<string, mixed>|null  $totals
     * @return array<string, array<string, mixed>>
     */
    private static function totalsPictures(string $shortname, ?array $totals): array
    {
        $names = [];
        foreach (['orders', 'finished', 'killers'] as $section) {
            foreach ($totals[$section] ?? [] as $row) {
                if ($row['unit'] !== null) {
                    $names[] = $row['unit'];
                }
            }
        }
        $names = array_values(array_unique($names));
        sort($names);
        if ($names === []) {
            return [];
        }

        return array_filter(Cached::treeUnitPictures($shortname, $names), fn (array $picture) => $picture['from'] !== 'placeholder' && ! $picture['substituted']);
    }

    /** `ShownTo` with `owner` and `moderators`: the named owner, or a moderator who has entered their code. */
    public static function shownTo(?string $owner): bool
    {
        $nav = Nav::current();
        if ($nav === null) {
            return false;
        }

        return ($owner !== null && $owner === $nav['id']) || ($nav['moderation'] ?? 'none') === 'granted';
    }
}
