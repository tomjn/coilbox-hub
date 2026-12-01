<?php

namespace App\Http\Controllers\Moderation;

use App\Auth\HubSession;
use App\Domain\Moderation\Access;
use App\Domain\Moderation\OwnershipRequests;
use App\Domain\Moderation\Waiting;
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
        // Every kind is read, so each filter chip can say how many it holds.
        $all = OwnershipRequests::list($supabase, Supabase::admin(), null, $state);

        return view('moderation.ownership', [
            'kind' => $kind,
            'state' => $state,
            'counts' => array_count_values(array_column($all['rows'], 'kind')),
            // Every kind that could not be read, so its chip shows no number rather than a wrong one.
            'unread' => $all['failed'],
            'rows' => $kind === null ? $all['rows'] : array_values(array_filter($all['rows'], fn (array $row) => $row['kind'] === $kind)),
            'failed' => $kind === null ? $all['failed'] : array_values(array_intersect($all['failed'], [$kind])),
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
        $approve = $request->input('approve') === 'true';
        $kind = (string) $request->input('kind', '');
        $id = (string) $request->input('request_id', '');
        $moved = OwnershipRequests::decide($session, $admin, $userId, $kind, $id, $approve);
        Waiting::forget();
        if (! $moved) {
            return $back->with('ownershipError', OwnershipRequests::NOT_MOVED);
        }
        $now = OwnershipRequests::stateOf($admin, $kind, $id);
        if ($now === null) {
            return $back->with('ownershipError', OwnershipRequests::NOT_CHECKED);
        }
        if ($now !== ($approve ? 'approved' : 'declined')) {
            return $back->with('ownershipError', OwnershipRequests::NOT_DECIDED);
        }
        // Named by the form, so the moderator reads what they just decided.
        $what = trim((string) $request->input('what', '')) ?: 'it';
        $asker = trim((string) $request->input('asker', '')) ?: 'The asker';

        return $back->with('ownershipDone', $approve
            ? "Approved. {$asker} now owns {$what}."
            : "Declined {$asker}'s request for {$what}.");
    }
}
