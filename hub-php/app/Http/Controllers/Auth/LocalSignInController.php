<?php

namespace App\Http\Controllers\Auth;

use App\Auth\HubSession;
use App\Auth\LocalSignIn;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The local sign in form's post (#723). Registered only when `APP_ENV` is `local`. */
class LocalSignInController
{
    public function signIn(Request $request): RedirectResponse
    {
        abort_unless(LocalSignIn::allowed($request->ip()), 404);
        $name = $request->validate([
            'name' => ['required', 'string', 'max:40', 'regex:/^[A-Za-z0-9 _-]+$/'],
        ])['name'];
        HubSession::startHub(LocalSignIn::signIn(trim($name)));

        return redirect(SignInController::next($request->input('next'), null), 303);
    }
}
