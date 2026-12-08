<?php

namespace App\Http\Controllers\Skins;

use App\Auth\HubSession;
use App\Domain\Gallery\GalleryQuery;
use App\Domain\Moderation\Access;
use App\Domain\Skins\SkinModeration;
use App\Domain\Skins\SkinOwnership;
use App\Domain\Skins\SkinRefetch;
use App\Domain\Skins\Skins;
use App\Domain\Widgets\WidgetRefetch;
use App\Http\Controllers\Controller;
use App\Support\Site;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

/** A skin listing's page (#975), its "Fetch now" button (#976) and its report form (#978). */
class SkinsController extends Controller
{
    public function show(string $id): View
    {
        $skin = Skins::find($id);
        $userId = HubSession::userId();
        if ($skin === null) {
            // A moderator still opens a removed listing, to restore it. Everyone else gets the missing page.
            $skin = Skins::findRemoved($id);
            abort_if($skin === null || ! Access::isModerator(HubSession::client()), 404);

            return view('skins.removed', ['title' => $skin['title'], 'robots' => 'noindex', 'skin' => $skin, 'filters' => GalleryQuery::parseFilters([])]);
        }
        $owner = $userId !== null && $skin['owner_user_id'] === $userId;
        $moderator = Access::isModerator(HubSession::client());

        return view('skins.show', [
            'title' => $skin['title'],
            'description' => $skin['description'] ?? ($skin['author'] !== null ? 'A skin by '.$skin['author'].'.' : 'A Coilbox skin.'),
            'skin' => $skin,
            // Coilbox reads the listing from the API, then installs from its repo (coilbox#5805).
            'shareUrl' => Site::importOrigin().'/api/v1/skins/'.rawurlencode($skin['id']),
            'filters' => GalleryQuery::parseFilters([]),
            'canManage' => Skins::mayManage($skin, $userId, fn () => $moderator),
            'signedIn' => $userId !== null,
            'moderator' => $moderator,
            // Signed in and not the owner. Signed out visitors see nothing to ask.
            'canAsk' => $userId !== null && ! $owner,
            'asked' => $userId !== null && ! $owner && SkinOwnership::asked($userId, $skin['id']),
        ]);
    }

    public function fetch(SkinRefetch $refetch, string $id): RedirectResponse
    {
        $path = Skins::pagePath($id);
        $userId = HubSession::userId();
        if ($userId === null) {
            return redirect('/sign-in?next='.rawurlencode($path));
        }
        $skin = Skins::find($id) ?? abort(404);
        abort_unless(self::mayManage($skin, $userId), 403);
        // Per listing, so the hub asks GitHub no more often however many people press.
        $answer = RateLimiter::hit('skin-fetch|'.$skin['id'], WidgetRefetch::BUTTON_SECONDS) > 1
            ? ['ok' => false, 'message' => WidgetRefetch::TOO_SOON]
            : $refetch->fetch($skin['id']) ?? abort(404);

        return redirect($path)->with('skinFetch', $answer);
    }

    /** The report form's target. The answer comes back on the skin page. */
    public function report(Request $request, string $id): RedirectResponse
    {
        $path = Skins::pagePath($id);
        $client = HubSession::client();
        $userId = HubSession::userId();
        if ($client === null || $userId === null) {
            return redirect('/sign-in?next='.rawurlencode($path));
        }
        $skin = Skins::find($id) ?? abort(404);
        $state = SkinModeration::report($client, $userId, $skin['id'], $request->input('reason'));

        return redirect($path.'#skin-report')->with('skinReport', $state)
            ->withInput($state['ok'] ? [] : $request->only('reason'));
    }

    /** @param array<string, mixed> $skin */
    private static function mayManage(array $skin, ?string $userId): bool
    {
        return Skins::mayManage($skin, $userId, fn () => Access::isModerator(HubSession::client()));
    }
}
