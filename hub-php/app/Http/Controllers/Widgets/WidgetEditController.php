<?php

namespace App\Http\Controllers\Widgets;

use App\Auth\HubSession;
use App\Domain\Games\GameBranding;
use App\Domain\Moderation\Access;
use App\Domain\Widgets\WidgetAdd;
use App\Domain\Widgets\WidgetEdit;
use App\Domain\Widgets\WidgetOwnership;
use App\Domain\Widgets\WidgetRefetch;
use App\Domain\Widgets\Widgets;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\View\View;

/**
 * Claiming and editing a widget listing (#713): `/widget/{id}/edit` for its
 * owner or a moderator, the ownership request from its page, and the
 * moderator's answer from the ownership queue. The owner can also have the
 * source fetched again (#712).
 */
class WidgetEditController extends Controller
{
    public function edit(string $id): View|RedirectResponse
    {
        $widget = self::editable($id);
        if ($widget instanceof RedirectResponse) {
            return $widget;
        }
        $values = [];
        foreach (WidgetEdit::FIELDS as $field) {
            $values[$field] = (string) old($field, $widget[$field] ?? '');
        }

        return view('widgets.edit', [
            'title' => 'Edit '.$widget['title'],
            'robots' => 'noindex',
            'widget' => $widget,
            'values' => $values,
            'picked' => array_filter((array) old('games', array_column($widget['games'], 'shortname')), 'is_string'),
            'games' => WidgetAdd::gameChoices(),
            'max' => WidgetAdd::MAX,
            'maxImageKb' => intdiv(GameBranding::MAX_BYTES, 1024),
        ]);
    }

    public function save(Request $request, string $id): RedirectResponse
    {
        $widget = self::editable($id);
        if ($widget instanceof RedirectResponse) {
            return $widget;
        }
        $input = $request->only([...WidgetEdit::FIELDS, 'games']);
        $saved = WidgetEdit::save($widget['id'], $input);
        $back = redirect(self::editPath($widget['id']))->with('widgetEdit', $saved);

        return $saved['ok'] ? $back : $back->withInput($input);
    }

    public function image(Request $request, string $id): RedirectResponse
    {
        $widget = self::editable($id);
        if ($widget instanceof RedirectResponse) {
            return $widget;
        }
        $note = $request->input('note');
        $answer = WidgetEdit::uploadImage($widget['id'], $request->file('image'), is_string($note) ? $note : '');

        return redirect(self::editPath($widget['id']))->with('widgetImage', $answer);
    }

    public function removeImage(string $id): RedirectResponse
    {
        $widget = self::editable($id);
        if ($widget instanceof RedirectResponse) {
            return $widget;
        }

        return redirect(self::editPath($widget['id']))->with('widgetImage', WidgetEdit::removeImage($widget['id']));
    }

    public function fetch(WidgetRefetch $refetch, string $id): RedirectResponse
    {
        $widget = self::editable($id, Widgets::pagePath($id));
        if ($widget instanceof RedirectResponse) {
            return $widget;
        }
        // Per listing, so the hub asks its host no more often however many people press.
        $answer = RateLimiter::hit('widget-fetch|'.$widget['id'], WidgetRefetch::BUTTON_SECONDS) > 1
            ? ['ok' => false, 'message' => WidgetRefetch::TOO_SOON]
            : $refetch->fetch($widget['id']) ?? abort(404);

        return redirect(Widgets::pagePath($widget['id']))->with('widgetFetch', $answer);
    }

    public function requestOwnership(Request $request, string $id): RedirectResponse
    {
        $userId = HubSession::userId();
        if ($userId === null) {
            return redirect('/sign-in?next='.rawurlencode(Widgets::pagePath($id)));
        }
        $note = $request->input('note');
        $answer = WidgetOwnership::request($userId, $id, is_string($note) ? $note : '');

        return redirect(Widgets::pagePath($id))->with('widgetOwnership', $answer);
    }

    public function decideOwnership(Request $request): RedirectResponse
    {
        $userId = HubSession::userId();
        $id = (string) $request->input('request_id', '');
        if ($userId !== null && ctype_digit($id) && Access::isModerator(HubSession::client())) {
            WidgetOwnership::decide($userId, (int) $id, $request->input('approve') === 'true');
        }

        return redirect('/moderation/maps');
    }

    /** @return array<string, mixed>|RedirectResponse */
    private static function editable(string $id, ?string $next = null): array|RedirectResponse
    {
        $userId = HubSession::userId();
        if ($userId === null) {
            return redirect('/sign-in?next='.rawurlencode($next ?? self::editPath($id)));
        }
        $widget = Widgets::find($id) ?? abort(404);

        return WidgetEdit::mayEdit($widget, $userId, fn () => Access::isModerator(HubSession::client())) ? $widget : abort(403);
    }

    private static function editPath(string $id): string
    {
        return Widgets::pagePath($id).'/edit';
    }
}
