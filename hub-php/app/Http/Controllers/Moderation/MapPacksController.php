<?php

namespace App\Http\Controllers\Moderation;

use App\Auth\HubSession;
use App\Domain\Maps\Packs;
use App\Domain\Moderation\Access;
use App\Domain\Moderation\GameDecisions;
use App\Domain\Moderation\MapPacks;
use App\Domain\Moderation\Queue;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * `/moderation/map-packs` and one pack's page, with their writes, from
 * `app/moderation/map-packs` (tomjn/coilbox#3206).
 *
 * Every write asks {@see MapPacks} to check the caller's own session may
 * moderate. No cache is named:
 * `GET /api/v1/map-packs` reads the database on every request.
 */
class MapPacksController extends ModerationController
{
    private const LIST = '/moderation/map-packs';

    public function index(): View|RedirectResponse
    {
        $client = Access::moderatorClient();
        if ($client === null) {
            return Access::refuse(self::LIST);
        }

        return view('moderation.map-packs', Packs::fetch());
    }

    public function show(string $id): View|RedirectResponse
    {
        $client = Access::moderatorClient();
        if ($client === null) {
            return Access::refuse(self::LIST.'/'.rawurlencode($id));
        }
        $pack = Queue::isUuid($id) ? MapPacks::one($id) : null;
        if ($pack === null) {
            abort(404);
        }

        return view('moderation.map-pack', ['pack' => $pack]);
    }

    /** Start a pack with a title, then go to its page to fill it. */
    public function create(Request $request): RedirectResponse
    {
        $text = MapPacks::readText((string) $request->input('title', ''), (string) $request->input('blurb', ''));
        if ($text === null) {
            return $this->say($request, 'badText');
        }
        if (($refused = $this->refused($request)) !== null) {
            return $refused;
        }
        try {
            $id = MapPacks::create(HubSession::client(), $text);
        } catch (QueryException $e) {
            Log::error('createMapPack: the pack was not created', ['error' => $e->getMessage()]);
            $id = null;
        }
        if ($id === null) {
            return $this->say($request, 'notSaved');
        }

        return redirect(self::LIST.'/'.$id);
    }

    /** Change a pack's title and blurb. The whole of both fields is the answer. */
    public function save(Request $request): RedirectResponse
    {
        $id = trim((string) $request->input('id', ''));
        if (! Queue::isUuid($id)) {
            return $this->say($request, 'notSent');
        }
        $text = MapPacks::readText((string) $request->input('title', ''), (string) $request->input('blurb', ''));
        if ($text === null) {
            return $this->say($request, 'badText');
        }
        if (($refused = $this->refused($request)) !== null) {
            return $refused;
        }

        return $this->update($request, $id, $text, 'saved');
    }

    /** Put a pack in coilbox's Map packs menu, or take it out. */
    public function feature(Request $request): RedirectResponse
    {
        $id = trim((string) $request->input('id', ''));
        $featured = $request->input('featured') === 'true';
        if (! Queue::isUuid($id)) {
            return $this->say($request, 'notSent');
        }
        if (($refused = $this->refused($request)) !== null) {
            return $refused;
        }

        return $this->update($request, $id, GameDecisions::who('featured', $featured, (string) HubSession::userId()), $featured ? 'featured' : 'unfeatured');
    }

    /** Add a pasted list. The answer names every line that matched nothing. */
    public function add(Request $request): RedirectResponse
    {
        $id = trim((string) $request->input('id', ''));
        if (! Queue::isUuid($id)) {
            return $this->say($request, 'notSent');
        }
        $names = MapPacks::parsePastedMapNames((string) $request->input('names', ''));
        if ($names === []) {
            return $this->say($request, 'nothingPasted');
        }
        if (($refused = $this->refused($request)) !== null) {
            return $refused;
        }

        return $this->answer($request, MapPacks::addMaps(HubSession::client(), $id, $names), self::LIST.'/'.$id);
    }

    public function remove(Request $request): RedirectResponse
    {
        $id = trim((string) $request->input('id', ''));
        $mapName = (string) $request->input('map', '');
        if (! Queue::isUuid($id) || $mapName === '') {
            return $this->say($request, 'notSent');
        }
        if (($refused = $this->refused($request)) !== null) {
            return $refused;
        }
        try {
            $removed = MapPacks::removeMap(HubSession::client(), $id, $mapName);
        } catch (QueryException $e) {
            Log::error("removeMapFromPack: {$mapName} was not removed from {$id}", ['error' => $e->getMessage()]);
            $removed = false;
        }

        return $removed ? $this->say($request, 'removed', true) : $this->say($request, 'notSaved');
    }

    /** Throw a pack away, maps and all, then go back to the list. */
    public function delete(Request $request): RedirectResponse
    {
        $id = trim((string) $request->input('id', ''));
        if (! Queue::isUuid($id)) {
            return $this->say($request, 'notSent');
        }
        if (($refused = $this->refused($request)) !== null) {
            return $refused;
        }
        try {
            $deleted = MapPacks::delete(HubSession::client(), $id);
        } catch (QueryException $e) {
            Log::error("deleteMapPack: {$id} was not deleted", ['error' => $e->getMessage()]);
            $deleted = false;
        }

        return $deleted ? redirect(self::LIST) : $this->say($request, 'notSaved');
    }

    /** @param array<string, mixed> $values */
    private function update(Request $request, string $id, array $values, string $done): RedirectResponse
    {
        try {
            $outcome = MapPacks::change(HubSession::client(), $id, $values);
        } catch (QueryException $e) {
            Log::error("map pack {$id} was not updated", ['error' => $e->getMessage()]);
            $outcome = 'notSaved';
        }

        return $outcome === 'changed' ? $this->say($request, $done, true) : $this->say($request, $outcome);
    }

    /** Signed out or not a moderator, answered as such. Null when the caller may write. */
    private function refused(Request $request): ?RedirectResponse
    {
        $session = HubSession::client();
        if ($session === null || HubSession::userId() === null) {
            return $this->say($request, 'signedOut');
        }

        return Access::isModerator($session) ? null : $this->say($request, 'notAllowed');
    }

    private function say(Request $request, string $key, bool $ok = false): RedirectResponse
    {
        return $this->answer($request, ['ok' => $ok, 'message' => MapPacks::MESSAGES[$key]], self::LIST);
    }
}
