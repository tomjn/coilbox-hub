<?php

namespace App\Http\Controllers\Moderation;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * What the moderation controllers share: reading a text field and answering a
 * form post. The answer is flashed under `toggle` with the key of
 * the form that sent it, so `<x-moderation.toggle-form>` shows it under that
 * form and no other. A refusal keeps what was typed.
 */
abstract class ModerationController extends Controller
{
    /**
     * The sections of the moderation bar, in reading order: the page the
     * header sends you to, then the stats, then the queues.
     */
    public const SECTIONS = [
        'reports' => ['label' => 'Reports', 'href' => '/moderation'],
        'stats' => ['label' => 'Stats', 'href' => '/ops'],
        'pictures' => ['label' => 'Pictures', 'href' => '/moderation/assets'],
        'ownership' => ['label' => 'Ownership', 'href' => '/moderation/ownership'],
        'maps' => ['label' => 'Maps', 'href' => '/moderation/maps'],
        'mapPacks' => ['label' => 'Map packs', 'href' => '/moderation/map-packs'],
        'games' => ['label' => 'Games', 'href' => '/moderation/games'],
        'archives' => ['label' => 'Uploads', 'href' => '/moderation/archives'],
        'mirrors' => ['label' => 'Mirrors', 'href' => '/moderation/mirrors'],
        'engines' => ['label' => 'Engines', 'href' => '/moderation/engines'],
        'replaySeeders' => ['label' => 'Replay seeders', 'href' => '/moderation/replay-seeders'],
        'lobbyServers' => ['label' => 'Lobby servers', 'href' => '/moderation/lobby-servers'],
        'authors' => ['label' => 'Authors', 'href' => '/moderation/authors'],
        'users' => ['label' => 'Users', 'href' => '/moderation/users'],
    ];

    /** @param array{ok: bool, message: string} $state */
    protected function answer(Request $request, array $state, string $fallback): RedirectResponse
    {
        $back = redirect()->back(fallback: $fallback)->with('toggle', [
            'form' => (string) $request->input('_form', ''),
            'ok' => $state['ok'],
            'message' => $state['message'],
        ]);

        return $state['ok'] ? $back : $back->withInput($request->except('_token'));
    }

    /** Back to the page the form was on, for actions that answer nothing. */
    protected function back(string $fallback): RedirectResponse
    {
        return redirect()->back(fallback: $fallback);
    }

    /** A posted text field, or '' when it is missing or not text. */
    protected static function text(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : '';
    }
}
