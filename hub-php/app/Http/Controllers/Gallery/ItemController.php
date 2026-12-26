<?php

namespace App\Http\Controllers\Gallery;

use App\Auth\HubSession;
use App\Domain\Account\Caller;
use App\Domain\Account\NotAllowed;
use App\Domain\Downloads\Downloads;
use App\Domain\Gallery\Art\ItemArt;
use App\Domain\Gallery\ItemPage;
use App\Domain\Gallery\ItemWrites;
use App\Domain\Gallery\Labels;
use App\Domain\Gallery\Previews;
use App\Domain\Gallery\Workshop\LobbyCommands;
use App\Domain\Gallery\Workshop\PresetCommands;
use App\Domain\Games\Cached as GamesCached;
use App\Domain\Games\UnitRelease;
use App\Domain\Moderation\Access;
use App\Domain\Moderation\ItemRestore;
use App\Domain\Moderation\ReportRefused;
use App\Domain\Moderation\Reports;
use App\Http\Controllers\Controller;
use App\Support\HubCache;
use App\Support\Nav;
use App\Support\Site;
use App\Support\Text;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * `/item/<id>` and `/item/<id>/withdrawn`, plus the two forms on the page:
 * reporting and featuring.
 */
class ItemController extends Controller
{
    /** The public page, from the cached public reading. */
    public function show(string $id): Response
    {
        $view = ItemPage::public($id);
        if ($view === null) {
            return $this->notFound($id);
        }
        $item = $view['item'];
        $nav = Nav::current();

        return $this->page($item, $view['pictures'], [
            'owner' => $nav !== null && $item['author_id'] !== null && $nav['id'] === $item['author_id'],
            'moderator' => ($nav['moderation'] ?? null) === 'granted',
            'withdrawn' => false,
        ]);
    }

    /**
     * A withdrawn item, for its author and moderators. A live item goes back
     * to its public page.
     */
    public function withdrawn(string $id): Response|RedirectResponse
    {
        $client = HubSession::caller();
        $userId = HubSession::userId();
        if ($client === null || $userId === null) {
            return $this->notFound($id);
        }
        $item = ItemPage::forVisitor($userId, Access::isModerator($client), $id);
        if ($item === null) {
            return $this->notFound($id);
        }
        if (($item['deleted_at'] ?? null) === null) {
            return redirect('/item/'.$id);
        }
        $pictures = ItemPage::pictures(Caller::server(), $item);

        $moderator = (Nav::current()['moderation'] ?? null) === 'granted';

        return $this->page($item, $pictures, [
            'owner' => $item['author_id'] === HubSession::userId(),
            'moderator' => $moderator,
            'withdrawn' => true,
            'restore' => $moderator ? ItemRestore::check($id, (string) $item['deleted_at']) : null,
        ], ['title' => 'Withdrawn', 'robots' => 'noindex']);
    }

    /** Anyone may report, signed in or not. The moderators see the reason. */
    public function report(Request $request, string $id): RedirectResponse
    {
        $back = redirect()->back(fallback: '/item/'.$id)->withFragment('item-report');
        $answer = fn (bool $ok, string $message) => $back->with('itemReport', ['id' => $id, 'ok' => $ok, 'message' => $message]);

        $reason = trim(Text::unixLines((string) $request->input('reason', '')));
        if ($reason === '') {
            return $answer(false, 'Say what is wrong, in a sentence or two.')->withInput($request->only('reason'));
        }
        try {
            // False means a report on this item is already open. Dropping this one is intended.
            Reports::file([
                'item_id' => (string) $request->input('item_id', $id),
                'reason' => mb_substr($reason, 0, Reports::MAX_REASON),
                'reporter_id' => HubSession::userId(),
            ]);
        } catch (ReportRefused|QueryException $e) {
            report($e);

            return $answer(false, 'That could not be sent. Try again in a few minutes.')->withInput($request->only('reason'));
        }
        HubCache::invalidate([HubCache::item($id)]);

        return $answer(true, 'Reported. Thank you.');
    }

    /**
     * A moderator's feature switch (#395). Only a moderator who has entered
     * their code may.
     */
    public function feature(Request $request, string $id): RedirectResponse
    {
        $back = redirect()->back(fallback: '/item/'.$id);
        $target = trim((string) $request->input('id', ''));
        if ($target === '') {
            return $back->with('featureState', ['ok' => false, 'message' => 'The form did not reach the hub. Reload the page and try again.']);
        }
        $featured = $request->input('featured') === 'true';
        $client = HubSession::caller();
        if ($client === null) {
            return $back->with('featureState', ['ok' => false, 'message' => 'You are signed out. Sign in, then try again.']);
        }
        $notSaved = fn () => $back->with('featureState', ['ok' => false, 'message' => 'That could not be saved. Try again in a few minutes.']);
        if (! Str::isUuid($target)) {
            return $notSaved();
        }
        try {
            $changed = ItemWrites::feature($target, $client, $featured);
        } catch (NotAllowed) {
            return $back->with('featureState', ['ok' => false, 'message' => 'Only a moderator can feature a gallery item.']);
        } catch (QueryException $e) {
            report($e);

            return $notSaved();
        }
        if (! $changed) {
            return $back->with('featureState', ['ok' => false, 'message' => 'Nothing changed. The item may have been withdrawn or removed since this page loaded.']);
        }
        HubCache::invalidate([HubCache::item($target), HubCache::ITEMS]);

        return $back->with('featureState', ['ok' => true, 'message' => $featured ? 'Featured in the gallery.' : 'No longer featured.']);
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, mixed>  $pictures
     * @param  array{owner: bool, moderator: bool, withdrawn: bool, restore?: 'restorable'|'no_report'|'unknown'|null}  $controls
     * @param  array<string, string>  $meta
     */
    private function page(array $item, array $pictures, array $controls, array $meta = []): Response
    {
        // The item's stored count holds imports from before the hub counted downloads itself, plus those counted since.
        $item['import_count'] = (int) $item['import_count'] + Downloads::total('item', $item['id']);
        $kind = $item['kind'];
        $game = $item['game_key'];
        // What the catalog calls each unit and what each one does, for a
        // blueprint's roster and colours, a pack's layouts and a project's
        // changelog. No game, or no catalog for it, keeps the raw keys.
        $labels = in_array($kind, ['blueprint', 'mod-project'], true) && $game !== null ? GamesCached::unitNameLabels($game) : [];
        $names = [];
        foreach ($labels as $def => $entry) {
            $names[$def] = ['label' => $entry['label'], 'href' => '/games/'.$game.'/units/'.UnitRelease::unitSegment($entry['name'])];
        }
        $roles = in_array($kind, ['blueprint', 'setup-pack'], true) && $game !== null ? GamesCached::unitRoles($game) : [];

        $packMaps = [];
        $mapNames = $kind === 'setup-pack' ? Previews::setupPackMaps($item['container']) : [];
        foreach ($mapNames as $name) {
            if (isset($pictures['packMaps'][$name])) {
                $packMaps[] = ['name' => $name, 'picture' => $pictures['packMaps'][$name], 'catalog' => $pictures['catalog'][$name] ?? null];
            }
        }

        $label = Labels::item($kind, $item['mode']);
        $description = $item['description'] !== '' ? $item['description'] : implode(' - ', array_filter([$label, $item['game_name'], $item['map_name']]));

        return response()->view('gallery.item', [
            'title' => $meta['title'] ?? $item['title'],
            'description' => $description,
            'ogTitle' => $item['title'],
            'ogType' => 'article',
            'robots' => $meta['robots'] ?? null,
            'item' => $item,
            'pictures' => $pictures,
            'packMaps' => $packMaps,
            'packMapCount' => count($mapNames),
            'names' => $names,
            'roles' => $roles,
            'commands' => $this->commands($item),
            'controls' => $controls,
            'art' => ItemArt::for($kind, $item['mode']),
            'origin' => Site::importOrigin(),
        ]);
    }

    /**
     * What somebody can use without Coilbox (#418): a project's tweak slots
     * or a preset's lobby commands. Null when the payload is not one Coilbox
     * wrote.
     *
     * @param  array<string, mixed>  $item
     */
    private function commands(array $item): ?array
    {
        if ($item['kind'] === 'mod-project') {
            return LobbyCommands::commands($item['payload']);
        }
        if ($item['kind'] === 'preset') {
            // A host matches a faction by its first word, and only the
            // game's full list says whether that reaches one faction or two.
            $factions = $item['game_key'] !== null ? PresetCommands::factionsFor($item['game_key']) : [];

            return PresetCommands::commands($item['payload'], $factions);
        }

        return null;
    }

    /** A signed in visitor may have withdrawn the item, or moderate the hub, so their 404 links to the withdrawn page. */
    private function notFound(string $id): Response
    {
        if (Nav::current() === null || request()->is('item/*/withdrawn')) {
            abort(404);
        }

        return response()->view('gallery.item-not-found', ['id' => $id], 404);
    }
}
