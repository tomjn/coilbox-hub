<?php

namespace App\Http\Controllers\Auth;

use App\Auth\HubSession;
use App\Domain\Mirrors\MirrorRequests;
use App\Http\Controllers\Controller;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/** `/account/mirror-requests`, a person's own requests to add a mirror and what became of each. */
class MirrorRequestsController extends Controller
{
    public function show(): View|RedirectResponse
    {
        $userId = HubSession::userId();
        if ($userId === null) {
            return redirect('/sign-in?next='.rawurlencode('/account/mirror-requests'));
        }

        try {
            $requests = MirrorRequests::mine($userId);
        } catch (QueryException) {
            $requests = null;
        }

        return view('auth.mirror-requests', ['requests' => $requests]);
    }
}
