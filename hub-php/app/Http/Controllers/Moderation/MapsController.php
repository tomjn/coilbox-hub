<?php

namespace App\Http\Controllers\Moderation;

use App\Auth\HubSession;
use App\Domain\Account\Caller;
use App\Domain\Moderation\Access;
use App\Domain\Moderation\MapModeration;
use App\Domain\Moderation\Queue;
use App\Domain\Moderation\Waiting;
use App\Support\HubCache;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * `/moderation/maps` and `/moderation/maps/<slug>`, with their writes, from
 * `app/moderation/maps` (issues #193 and #394). Ownership requests are on
 * `/moderation/ownership` (#732).
 *
 * Each write passes the caller's own session to {@see MapModeration}, which
 * refuses one that may not moderate. Clearing a map still takes the secret
 * key, as only it could call `clear_map_facts`.
 */
class MapsController extends ModerationController
{
    public function index(Request $request): View|RedirectResponse
    {
        $client = Access::moderatorCaller();
        if ($client === null) {
            return Access::refuse('/moderation/maps');
        }
        $q = $request->query('q');
        $term = is_string($q) ? $q : '';

        return view('moderation.maps', [
            'term' => $term,
            'conflicts' => MapModeration::conflicts(),
            'matches' => MapModeration::search($term),
            'featured' => MapModeration::featured(),
        ]);
    }

    public function show(string $slug): View|RedirectResponse
    {
        $client = Access::moderatorCaller();
        if ($client === null) {
            return Access::refuse('/moderation/maps/'.rawurlencode($slug));
        }
        $map = MapModeration::moderatedMap($slug);
        if ($map === null) {
            abort(404);
        }

        return view('moderation.map', ['map' => $map]);
    }

    /** Forget what the hub holds about one map. One map per post, never several. */
    public function clear(Request $request): RedirectResponse
    {
        $id = (string) $request->input('map', '');
        if (Access::moderatorCaller() === null || ! Queue::isUuid($id)) {
            return $this->back('/moderation/maps')->with('mapsState', ['ok' => false, 'message' => 'The map was not forgotten. Reload the page and try again.']);
        }
        $cleared = MapModeration::clearFacts(Caller::server(), $id);
        // A map whose facts are gone has no page and leaves the listing.
        HubCache::invalidate([HubCache::MAPS]);
        Waiting::forget();
        $name = trim((string) $request->input('name', '')) ?: 'the map';

        return $this->back('/moderation/maps')->with('mapsState', $cleared
            ? ['ok' => true, 'message' => "Forgot what the hub held about {$name}. It comes back when a client reports it again."]
            : ['ok' => false, 'message' => "The hub still holds what it had about {$name}. Either nobody disagrees with it now, or the hub could not save the change."]);
    }

    /** The whole field is the answer, so deleting a word takes the tag off. */
    public function tags(Request $request): RedirectResponse
    {
        $id = (string) $request->input('map', '');
        $slug = (string) $request->input('slug', '');
        $client = Access::moderatorCaller();
        if ($client === null || ! Queue::isUuid($id)) {
            return $this->back('/moderation/maps/'.rawurlencode($slug))->with('tagsState', ['ok' => false, 'message' => 'The tags were not saved. Reload the page and try again.']);
        }
        $tags = MapModeration::parseCuratedTags((string) $request->input('tags', ''));
        $saved = MapModeration::setCuratedTags($client, $id, $tags);
        HubCache::invalidate([HubCache::map($slug), HubCache::MAPS]);

        return $this->back('/moderation/maps/'.rawurlencode($slug))->with('tagsState', match (true) {
            ! $saved => ['ok' => false, 'message' => 'The tags were not saved. The map may have left the catalog, or the hub could not save them.'],
            $tags === [] => ['ok' => true, 'message' => 'Saved. The map has no tags of its own now.'],
            default => ['ok' => true, 'message' => 'Saved: '.implode(', ', $tags).'.'],
        });
    }

    /** Put a map at the top of the catalog, or take it back down (#394). */
    public function feature(Request $request): RedirectResponse
    {
        $messages = MapModeration::FEATURED_MESSAGES;
        $id = trim((string) $request->input('id', ''));
        $slug = trim((string) $request->input('slug', ''));
        $featured = $request->input('featured') === 'true';
        $answer = fn (string $key, bool $ok = false) => $this->answer($request, ['ok' => $ok, 'message' => $messages[$key]], '/moderation/maps');

        if (! Queue::isUuid($id)) {
            return $answer('notSent');
        }
        $session = HubSession::caller();
        $userId = HubSession::userId();
        if ($session === null || $userId === null) {
            return $answer('signedOut');
        }
        if (! Access::isModerator($session)) {
            return $answer('notAllowed');
        }
        try {
            $outcome = MapModeration::setFeatured($session, $id, $featured, $userId);
        } catch (QueryException $e) {
            Log::error("setMapFeatured: {$id} was not updated", ['error' => $e->getMessage()]);

            return $answer('notSaved');
        }
        if ($outcome !== 'changed') {
            return $answer($outcome);
        }
        HubCache::invalidate($slug !== '' ? [HubCache::MAPS, HubCache::map($slug)] : [HubCache::MAPS]);

        return $answer($featured ? 'featured' : 'unfeatured', true);
    }
}
