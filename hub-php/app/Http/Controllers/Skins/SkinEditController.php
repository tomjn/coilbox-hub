<?php

namespace App\Http\Controllers\Skins;

use App\Auth\HubSession;
use App\Domain\Games\GameBranding;
use App\Domain\Moderation\Access;
use App\Domain\Skins\SkinEdit;
use App\Domain\Skins\SkinOwnership;
use App\Domain\Skins\Skins;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Claiming a skin listing and changing its picture (#977): `/skin/{id}/edit`
 * for its owner or a moderator, and the ownership request from its page. A
 * moderator answers it on `/moderation/ownership`.
 */
class SkinEditController extends Controller
{
    public function edit(string $id): View|RedirectResponse
    {
        $skin = self::editable($id);
        if ($skin instanceof RedirectResponse) {
            return $skin;
        }

        return view('skins.edit', [
            'title' => 'Edit '.$skin['title'],
            'robots' => 'noindex',
            'skin' => $skin,
            'maxImageKb' => intdiv(GameBranding::MAX_BYTES, 1024),
        ]);
    }

    public function image(Request $request, string $id): RedirectResponse
    {
        $skin = self::editable($id);
        if ($skin instanceof RedirectResponse) {
            return $skin;
        }
        $note = $request->input('note');
        $answer = SkinEdit::uploadImage($skin['id'], $request->file('image'), is_string($note) ? $note : '');

        return redirect(self::editPath($skin['id']))->with('skinImage', $answer);
    }

    public function removeImage(string $id): RedirectResponse
    {
        $skin = self::editable($id);
        if ($skin instanceof RedirectResponse) {
            return $skin;
        }

        return redirect(self::editPath($skin['id']))->with('skinImage', SkinEdit::removeImage($skin['id']));
    }

    public function requestOwnership(Request $request, string $id): RedirectResponse
    {
        $userId = HubSession::userId();
        if ($userId === null) {
            return redirect('/sign-in?next='.rawurlencode(Skins::pagePath($id)));
        }
        $note = $request->input('note');
        $answer = SkinOwnership::request($userId, $id, is_string($note) ? $note : '');

        return redirect(Skins::pagePath($id))->with('skinOwnership', $answer);
    }

    /** @return array<string, mixed>|RedirectResponse */
    private static function editable(string $id): array|RedirectResponse
    {
        $userId = HubSession::userId();
        if ($userId === null) {
            return redirect('/sign-in?next='.rawurlencode(self::editPath($id)));
        }
        $skin = Skins::find($id) ?? abort(404);

        return Skins::mayManage($skin, $userId, fn () => Access::isModerator(HubSession::client())) ? $skin : abort(403);
    }

    private static function editPath(string $id): string
    {
        return Skins::pagePath($id).'/edit';
    }
}
