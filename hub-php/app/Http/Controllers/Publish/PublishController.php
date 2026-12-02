<?php

namespace App\Http\Controllers\Publish;

use App\Auth\GoTrue;
use App\Auth\HubSession;
use App\Domain\Container\Container;
use App\Domain\Gallery\Labels;
use App\Domain\Gallery\Publisher;
use App\Domain\Gallery\PublishPreview;
use App\Domain\Points\CommunityPoints;
use App\Http\Controllers\Controller;
use App\Supabase\Supabase;
use App\Support\HubCache;
use App\Support\Nav;
use App\Support\Site;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * `/publish`, from `app/publish` in the Next app. The form posts back here and
 * the result is flashed under `publish`, in place of `useActionState`.
 */
class PublishController extends Controller
{
    public function show(): View
    {
        $state = session('publish', []);
        $published = $state['published'] ?? null;

        return view('publish.index', [
            // A screen reader hears the title first, so it says what happened.
            'title' => match (true) {
                ($state['problems'] ?? []) !== [] => 'Error: Publish',
                $published !== null => 'Published: '.$published['title'],
                default => 'Publish',
            },
            'description' => 'Share a '.Labels::kindsSingular().' you have made.',
            // Only decides which panel is drawn. Publishing asks the auth
            // server who is signed in before it writes.
            'signedIn' => HubSession::signedIn(),
            'name' => Nav::current()['name'] ?? null,
        ]);
    }

    /**
     * What the form would publish, for the page to show before the button is
     * pressed. Signed in visitors only, as the form is. Writes nothing.
     */
    public function preview(Request $request): JsonResponse
    {
        if (! HubSession::signedIn()) {
            return response()->json(['ok' => false, 'reason' => 'Sign in before publishing.'], 401);
        }

        // A body that sends `code` as an array or object is read as an empty box.
        $code = $request->input('code', '');

        return response()->json(PublishPreview::of(is_string($code) ? $code : ''))
            ->header('Cache-Control', 'no-store');
    }

    public function publish(Request $request): RedirectResponse
    {
        $values = [
            'code' => self::text($request->input('code')),
            'title' => self::text($request->input('title')),
            'description' => self::text($request->input('description')),
            'tags' => self::text($request->input('tags')),
        ];
        // What was typed comes back with an error, so a typo in the share link
        // does not cost the description just written. Problems are keyed by
        // the field they are about, or `form` for none.
        $fail = fn (array $problems) => redirect('/publish')->with('publish', ['problems' => $problems, 'values' => $values]);

        if (HubSession::onHub()) {
            // The hub checked who this is when it signed them in.
            $client = HubSession::client();
            $userId = HubSession::userId();
        } else {
            $token = HubSession::accessToken();
            $user = $token !== null ? GoTrue::user($token) : null;
            $userId = $user['id'] ?? null;
            $client = $token !== null ? Supabase::forToken($token) : null;
        }
        if ($client === null || ! is_string($userId) || $userId === '') {
            return $fail(['form' => 'Sign in before publishing.']);
        }

        $outcome = Publisher::publish($client, $userId, [
            'code' => $values['code'],
            'title' => $values['title'],
            'description' => $values['description'],
            'tags' => explode(',', $values['tags']),
        ]);
        if (! $outcome['ok']) {
            $problems = [$outcome['field'] ?? 'form' => $outcome['reason']];
            // The code is checked first, so a missing title would only show
            // on the next try. Say both at once.
            if ($outcome['field'] === 'code' && Container::trim($values['title']) === '') {
                $problems['title'] = 'Give it a title so people know what it is.';
            }

            return $fail($problems);
        }

        // The landing page and the gallery both list items and both are
        // cached, so without this a new item would not show for an hour.
        HubCache::invalidate([HubCache::ITEMS]);
        $id = (string) $outcome['item']['id'];
        CommunityPoints::award($userId, CommunityPoints::ITEM, $id);

        return redirect('/publish')->with('publish', [
            'published' => [
                'id' => $id,
                'title' => (string) ($outcome['item']['title'] ?? $values['title']),
                'kind' => Labels::item((string) ($outcome['item']['kind'] ?? ''), $outcome['item']['mode'] ?? null),
                'shareUrl' => Site::absolute('/i/'.$id),
            ],
        ]);
    }

    /**
     * A list or object sent by hand counts as an empty box.
     */
    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
