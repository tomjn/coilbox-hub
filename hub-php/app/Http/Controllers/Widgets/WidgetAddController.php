<?php

namespace App\Http\Controllers\Widgets;

use App\Auth\HubSession;
use App\Domain\Widgets\WidgetAdd;
use App\Domain\Widgets\Widgets;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * `/widgets/new`, adding a widget listing from the web (#711) in two steps.
 * The first takes the address and any games and fetches the file. The session
 * keeps what that fetch found, so the second, where the person checks the
 * details, saves without fetching again.
 */
class WidgetAddController extends Controller
{
    private const DRAFT = 'widgetDraft';

    public function show(Request $request): View|RedirectResponse
    {
        $userId = HubSession::userId();
        if ($userId === null) {
            return redirect('/sign-in?next='.rawurlencode('/widgets/new'));
        }
        if ($request->query('again') !== null) {
            $request->session()->forget(self::DRAFT);

            return redirect('/widgets/new');
        }
        $draft = self::draft($request, $userId);
        $values = [];
        foreach (array_keys(WidgetAdd::MAX) as $field) {
            $values[$field] = (string) old($field, $draft['details'][$field] ?? '');
        }

        return view('widgets.new', [
            'title' => 'Add a widget',
            'robots' => 'noindex',
            'draft' => $draft,
            'values' => $values,
            'sourceUrl' => (string) old('source_url', ''),
            'picked' => array_filter((array) old('games', []), 'is_string'),
            'games' => WidgetAdd::gameChoices(),
            'max' => WidgetAdd::MAX,
            'maxUrl' => WidgetAdd::MAX_URL,
        ]);
    }

    public function check(Request $request, WidgetAdd $add): RedirectResponse
    {
        $userId = HubSession::userId();
        if ($userId === null) {
            return redirect('/sign-in?next='.rawurlencode('/widgets/new'));
        }
        $request->session()->forget(self::DRAFT);
        $url = $request->input('source_url');
        $games = $request->input('games', []);
        $checked = $add->check($url, is_array($games) ? array_values($games) : $games);
        if (! $checked['ok']) {
            return self::refused($checked)->withInput($request->only('source_url', 'games'));
        }
        $request->session()->put(self::DRAFT, $checked + ['user_id' => $userId, 'details' => $checked['fetch']['details']]);

        return redirect('/widgets/new');
    }

    public function save(Request $request): RedirectResponse
    {
        $userId = HubSession::userId();
        if ($userId === null) {
            return redirect('/sign-in?next='.rawurlencode('/widgets/new'));
        }
        $draft = self::draft($request, $userId);
        if ($draft === null) {
            return redirect('/widgets/new')->with('widgetAddError', 'Give the widget\'s address first.');
        }
        $fields = $request->only(array_keys(WidgetAdd::MAX));
        $details = WidgetAdd::details($fields);
        if (! $details['ok']) {
            return self::refused($details)->withInput($fields);
        }
        $saved = WidgetAdd::save($draft, $details['values']);
        $request->session()->forget(self::DRAFT);
        if (! $saved['ok']) {
            return self::refused($saved);
        }

        return redirect(Widgets::pagePath($saved['id']))->with('widgetAdded', true);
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

    /** @param array<string, mixed> $refusal From {@see WidgetAdd}. */
    private static function refused(array $refusal): RedirectResponse
    {
        $back = redirect('/widgets/new')->with('widgetAddError', $refusal['message']);
        if (isset($refusal['widget'])) {
            $back->with('widgetAddExisting', Widgets::pagePath($refusal['widget']['id']));
        }

        return $back;
    }
}
