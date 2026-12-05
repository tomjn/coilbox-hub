<?php

namespace App\Http\Controllers\Auth;

use App\Auth\HubSession;
use App\Domain\Replays\RunnerKeys;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Making and revoking replay runner keys from `/account`. */
class RunnerKeysController
{
    private const LABEL_ERROR = 'Give the key a name of up to 100 characters.';

    public function make(Request $request): RedirectResponse
    {
        $userId = HubSession::userId() ?? abort(redirect('/publish'));
        $label = is_string($request->input('label')) ? trim($request->input('label')) : '';
        $length = mb_strlen($label);
        if ($length < 1 || $length > 100) {
            return redirect('/account#runner-keys')->with('runner_key_error', self::LABEL_ERROR);
        }

        return redirect('/account#runner-keys')->with('runner_key', RunnerKeys::create($userId, $label));
    }

    public function revoke(Request $request): RedirectResponse
    {
        $userId = HubSession::userId() ?? abort(redirect('/publish'));
        $id = $request->input('id');
        if (is_string($id)) {
            RunnerKeys::revoke($userId, $id);
        }

        return redirect('/account#runner-keys');
    }
}
