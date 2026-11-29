<?php

namespace App\Http\Controllers\Moderation;

use App\Auth\HubSession;
use App\Domain\Moderation\Access;
use App\Domain\Moderation\OwnershipRequests;
use App\Supabase\Supabase;
use App\Supabase\SupabaseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * `/moderation/ownership`: every request to own a game, a map, an author's
 * maps or a widget, filtered by kind and state, and the one route that
 * decides them (#732). See {@see OwnershipRequests}.
 */
class OwnershipController extends ModerationController
{
    public function index(Request $request): View|RedirectResponse
    {
        $supabase = Access::moderatorClient();
        if ($supabase === null) {
            return Access::refuse(OwnershipRequests::PAGE);
        }
        $kind = OwnershipRequests::kind($request->query('kind'));
        $state = OwnershipRequests::state($request->query('state'));

        return view('moderation.ownership', [
            'kind' => $kind,
            'state' => $state,
            ...OwnershipRequests::list($supabase, Supabase::admin(), $kind, $state),
        ]);
    }

    /** Back to the filters the moderator was looking at, whatever the answer. */
    public function decide(Request $request): RedirectResponse
    {
        $back = redirect(OwnershipRequests::href(OwnershipRequests::kind($request->input('show_kind')), OwnershipRequests::state($request->input('show_state'))));
        $session = HubSession::client();
        $userId = HubSession::userId();
        if ($session === null || $userId === null) {
            return $back;
        }
        try {
            $admin = Supabase::admin();
        } catch (SupabaseException) {
            return $back->with('ownershipError', OwnershipRequests::NOT_SAVED);
        }
        $moved = OwnershipRequests::decide($session, $admin, $userId, (string) $request->input('kind', ''), (string) $request->input('request_id', ''), $request->input('approve') === 'true');

        return $moved ? $back : $back->with('ownershipError', OwnershipRequests::NOT_MOVED);
    }
}
