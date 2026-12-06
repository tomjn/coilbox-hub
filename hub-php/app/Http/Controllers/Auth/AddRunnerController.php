<?php

namespace App\Http\Controllers\Auth;

use App\Auth\HubSession;
use App\Domain\Replays\RunnerLogins;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * `/add-runner`, where an owner approves a runner that signed in from its
 * terminal (#892). The first step takes the code. The session keeps the
 * login it matched, so the second step shows the runner and takes the answer.
 */
class AddRunnerController
{
    private const LOGIN = 'runnerLogin';

    private const NO_SUCH_CODE = 'That code is wrong or has run out. Check the code your runner shows, or run coilbox-runner login again for a new one.';

    public function show(Request $request): View|RedirectResponse
    {
        if (HubSession::userId() === null) {
            return self::signIn();
        }
        $id = $request->session()->get(self::LOGIN);
        $login = is_string($id) ? RunnerLogins::pending($id) : null;
        if ($login === null) {
            $request->session()->forget(self::LOGIN);
        }

        return view('auth.add-runner', [
            'title' => 'Add a replay runner',
            'robots' => 'noindex',
            'login' => $login,
            'error' => session('addRunnerError'),
            'added' => session('addRunnerAdded'),
            'refused' => session('addRunnerRefused'),
        ]);
    }

    public function code(Request $request): RedirectResponse
    {
        if (HubSession::userId() === null) {
            return self::signIn();
        }
        $login = RunnerLogins::byUserCode($request->input('code'));
        if ($login === null) {
            $request->session()->forget(self::LOGIN);

            return redirect('/add-runner')->with('addRunnerError', self::NO_SUCH_CODE);
        }
        $request->session()->put(self::LOGIN, $login->id);

        return redirect('/add-runner');
    }

    public function answer(Request $request): RedirectResponse
    {
        $userId = HubSession::userId();
        if ($userId === null) {
            return self::signIn();
        }
        $answer = $request->input('answer');
        if (! in_array($answer, ['approve', 'refuse'], true)) {
            return redirect('/add-runner');
        }
        $approve = $answer === 'approve';
        $id = $request->session()->pull(self::LOGIN);
        $login = is_string($id) ? RunnerLogins::pending($id) : null;
        if ($login === null || ! RunnerLogins::answer($login->id, $userId, $approve)) {
            return redirect('/add-runner')->with('addRunnerError', self::NO_SUCH_CODE);
        }

        return redirect('/add-runner')->with($approve ? 'addRunnerAdded' : 'addRunnerRefused', $login->runner);
    }

    private static function signIn(): RedirectResponse
    {
        return redirect('/sign-in?next='.rawurlencode('/add-runner'));
    }
}
