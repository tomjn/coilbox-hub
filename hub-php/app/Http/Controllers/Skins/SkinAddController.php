<?php

namespace App\Http\Controllers\Skins;

use App\Auth\HubSession;
use App\Domain\Skins\SkinAdd;
use App\Domain\Skins\Skins;
use App\Domain\Widgets\WidgetAdd;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * `/skins/new`, adding a skin listing from the web (#975) in two steps. The
 * first takes the repo and reads its `skin.json`. The session keeps what that
 * found, so the second, where the person looks it over, saves without fetching
 * again.
 */
class SkinAddController extends Controller
{
    private const DRAFT = 'skinDraft';

    private const SIGN_IN = '/sign-in?next=%2Fskins%2Fnew';

    public function show(Request $request): View|RedirectResponse
    {
        $userId = HubSession::userId();
        if ($userId === null) {
            return redirect(self::SIGN_IN);
        }
        if ($request->query('again') !== null) {
            $request->session()->forget(self::DRAFT);

            return redirect('/skins/new');
        }

        return view('skins.new', [
            'title' => 'Add a skin',
            'robots' => 'noindex',
            'draft' => self::draft($request, $userId),
            'repo' => (string) old('repo', ''),
            'maxRepo' => WidgetAdd::MAX_URL,
        ]);
    }

    public function check(Request $request, SkinAdd $add): RedirectResponse
    {
        $userId = HubSession::userId();
        if ($userId === null) {
            return redirect(self::SIGN_IN);
        }
        $request->session()->forget(self::DRAFT);
        $repo = SkinAdd::repoOf($request->input('repo'));
        $checked = $repo === null
            ? ['ok' => false, 'message' => 'Give the skin\'s repo as "owner/name" or its address on github.com.']
            : $add->check($repo);
        if (! $checked['ok']) {
            return self::refused($checked)->withInput($request->only('repo'));
        }
        $request->session()->put(self::DRAFT, $checked + ['user_id' => $userId]);

        return redirect('/skins/new');
    }

    public function save(Request $request): RedirectResponse
    {
        $userId = HubSession::userId();
        if ($userId === null) {
            return redirect(self::SIGN_IN);
        }
        $draft = self::draft($request, $userId);
        if ($draft === null) {
            return redirect('/skins/new')->with('skinAddError', 'Give the skin\'s repo first.');
        }
        $saved = SkinAdd::save($draft);
        $request->session()->forget(self::DRAFT);
        if (! $saved['ok']) {
            return self::refused($saved);
        }

        return redirect(Skins::pagePath($saved['id']))->with('skinAdded', true);
    }

    /**
     * The first step's result, if this person has one.
     *
     * @return array<string, mixed>|null
     */
    private static function draft(Request $request, string $userId): ?array
    {
        $draft = $request->session()->get(self::DRAFT);

        return is_array($draft) && ($draft['user_id'] ?? null) === $userId ? $draft : null;
    }

    /** @param array<string, mixed> $refusal From {@see SkinAdd}. */
    private static function refused(array $refusal): RedirectResponse
    {
        $back = redirect('/skins/new')->with('skinAddError', $refusal['message']);
        if (isset($refusal['skin'])) {
            $back->with('skinAddExisting', Skins::pagePath($refusal['skin']['id']));
        }

        return $back;
    }
}
