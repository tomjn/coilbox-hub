<?php

namespace App\Http\Controllers\Games;

use App\Auth\HubSession;
use App\Domain\Games\Cached;
use App\Domain\Games\Editor;
use App\Domain\Games\GameEdits;
use App\Domain\Games\Labels;
use App\Domain\Games\Milestones;
use App\Domain\Games\Offers;
use App\Domain\Games\Page;
use App\Domain\Moderation\GameDecisions;
use App\Http\Controllers\Moderation\ModerationController;
use App\Supabase\Client;
use App\Supabase\Supabase;
use App\Supabase\SupabaseException;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * A game's edit page for its owner or a moderator, `app/games/[shortname]/edit`,
 * and the form posts behind it, the game page's owner controls and a unit's
 * snippet form.
 *
 * Extends the moderation base only for `answer()`, which flashes each form's
 * result back under its own key in place of `useActionState`.
 */
class GameEditController extends ModerationController
{
    public function edit(Request $request, string $shortname): View|RedirectResponse
    {
        $session = HubSession::client();
        $userId = HubSession::userId();
        // The Next page sent a stranger to /auth/sign-in, which never existed.
        if ($session === null || $userId === null) {
            return redirect('/sign-in?next='.rawurlencode('/games/'.$shortname.'/edit'));
        }

        // The visitor's own client, not the cached read, so an owner or a
        // moderator can still reach a game they have hidden.
        $page = Page::loadGamePage($session, $shortname);
        if ($page === null) {
            abort(404);
        }
        // Neither owner nor moderator gets the same answer as an unknown shortname.
        $editable = Editor::editableGame($session, $userId, $shortname);
        if ($editable === null) {
            abort(404);
        }

        // Offers grant a browser session nothing, so they are read with the
        // secret key, and only after the check above found the game.
        try {
            $offers = Offers::fetchDownloadOffers(Supabase::admin(), $editable['id']);
        } catch (SupabaseException) {
            $offers = [];
        }

        // Every release reported so far, hidden ones included, since managing
        // them is what this page is for.
        try {
            $versions = $session->from('game_version')->select('version,hidden_at,game!inner(shortname)')
                ->eq('game.shortname', $shortname)->order('last_seen_at', ascending: false)->get();
        } catch (SupabaseException) {
            $versions = [];
        }

        // Milestones as the newest release has them. Null when MariaDB cannot
        // be read, so the section says so rather than showing none.
        $release = $versions[0]['version'] ?? null;
        try {
            $milestones = [
                'release' => $release,
                'all' => Milestones::of($editable['id'], $release),
                'chosen' => Milestones::chosen($editable['id']),
                'pickable' => Milestones::pickable($editable['id']),
            ];
        } catch (QueryException $e) {
            Log::error("edit: milestones for {$shortname} could not be read", ['error' => $e->getMessage()]);
            $milestones = null;
        }

        // The public cached read for the title, so a hidden game gets a plain one.
        $public = Cached::gamePage($shortname);
        $visibility = $request->query('visibility');

        return view('games.edit', [
            'title' => $public !== null ? 'Edit '.Labels::gameTitle($public) : 'Edit game',
            'shortname' => $shortname,
            'page' => $page,
            'gameTitle' => Labels::gameTitle($page),
            'offers' => $offers,
            'versions' => $versions,
            'milestones' => $milestones,
            'flash' => is_string($visibility) ? (GameDecisions::VISIBILITY_FLASH_MESSAGES[$visibility] ?? null) : null,
        ]);
    }

    public function details(Request $request, string $shortname): RedirectResponse
    {
        return $this->answerAt($request, GameEdits::editGameDetails(
            HubSession::client(), HubSession::userId(), $shortname,
            self::text($request, 'display_name'), self::text($request, 'description'),
            self::list($request, 'label'), self::list($request, 'url'),
        ), $shortname, 'details');
    }

    public function factions(Request $request, string $shortname): RedirectResponse
    {
        return $this->answerAt($request, GameEdits::editConquestFactions(
            HubSession::client(), HubSession::userId(), $shortname, self::text($request, 'factions'),
        ), $shortname, 'factions');
    }

    public function factionText(Request $request, string $shortname): RedirectResponse
    {
        return $this->answerAt($request, GameEdits::editFactionText(
            HubSession::client(), HubSession::userId(), $shortname,
            self::text($request, 'faction_key'), self::text($request, 'faction_tagline'), self::text($request, 'faction_description'),
        ), $shortname, 'faction-'.self::text($request, 'faction_key'));
    }

    public function downloads(Request $request, string $shortname): RedirectResponse
    {
        return $this->answerAt($request, GameEdits::editDownloadSources(
            HubSession::client(), HubSession::userId(), $shortname, self::text($request, 'downloads'),
        ), $shortname, 'downloads');
    }

    public function image(Request $request, string $shortname): RedirectResponse
    {
        return $this->answerAt($request, GameEdits::uploadGameImage(
            HubSession::client(), HubSession::userId(), $shortname, self::text($request, 'kind'),
            $request->file('image'), self::text($request, 'note'),
        ), $shortname, 'picture-'.self::text($request, 'kind'));
    }

    public function removeImage(Request $request, string $shortname): RedirectResponse
    {
        return $this->answerAt($request, GameEdits::removeGameImage(
            HubSession::client(), HubSession::userId(), $shortname, self::text($request, 'kind'),
        ), $shortname, 'picture-'.self::text($request, 'kind'));
    }

    public function snippet(Request $request, string $shortname): RedirectResponse
    {
        return $this->answer($request, GameEdits::setSnippet(
            HubSession::client(), HubSession::userId(), $shortname, self::text($request, 'unit_name'), self::text($request, 'snippet'),
        ), '/games/'.$shortname);
    }

    public function addMilestone(Request $request, string $shortname): RedirectResponse
    {
        return $this->answerAt($request, Milestones::add(
            HubSession::client(), HubSession::userId(), $shortname, self::text($request, 'unit_name'), self::text($request, 'milestone_label'),
        ), $shortname, 'milestones');
    }

    public function renameMilestone(Request $request, string $shortname): RedirectResponse
    {
        return $this->answerAt($request, Milestones::rename(
            HubSession::client(), HubSession::userId(), $shortname, self::text($request, 'unit_name'), self::text($request, 'milestone_label'),
        ), $shortname, 'milestones');
    }

    public function removeMilestone(Request $request, string $shortname): RedirectResponse
    {
        return $this->answerAt($request, Milestones::remove(
            HubSession::client(), HubSession::userId(), $shortname, self::text($request, 'unit_name'),
        ), $shortname, 'milestones');
    }

    /** The game page says what happened. A signed out visitor is sent to sign in. */
    public function requestOwnership(Request $request, string $shortname): RedirectResponse
    {
        $session = HubSession::client();
        $userId = HubSession::userId();
        if ($session === null || $userId === null) {
            return redirect('/sign-in?next='.rawurlencode('/games/'.$shortname));
        }
        $answer = GameEdits::requestOwnership($session, $userId, $shortname, self::text($request, 'note'));

        $back = redirect('/games/'.$shortname.'#ownership')->with('gameOwnership', $answer);

        // A refused request keeps the note, so it can be sent again.
        return in_array($answer, ['sent', 'already'], true) ? $back : $back->withInput($request->only('note'));
    }

    /**
     * Hide or show the game, from the edit page or the game page's own
     * shortcut. The shortcut's page 404s once the game is hidden, so it sends
     * the visitor on to the edit page with the confirmation's key.
     */
    public function visibility(Request $request, string $shortname): RedirectResponse
    {
        return $this->hideOrShow($request, $shortname, fn ($session, $admin, $userId) => GameDecisions::setGameVisibility(
            $session, $admin, $userId, $shortname, $request->input('hidden') === 'true',
        ));
    }

    public function versionVisibility(Request $request, string $shortname): RedirectResponse
    {
        if (self::text($request, 'version') === '') {
            return $this->answerAt($request, ['ok' => false, 'message' => GameDecisions::VISIBILITY_MESSAGES['notSent']], $shortname, 'visibility');
        }

        return $this->hideOrShow($request, $shortname, fn ($session, $admin, $userId) => GameDecisions::setVersionVisibility(
            $session, $admin, $userId, $shortname, self::text($request, 'version'), $request->input('hidden') === 'true',
        ));
    }

    /** An offered download, decided from the edit page. The database checks who may. */
    public function offer(Request $request, string $shortname): RedirectResponse
    {
        $offerId = GameDecisions::offerId($request->input('offer'));
        $session = HubSession::client();
        $state = match (true) {
            $offerId === null => ['ok' => false, 'message' => GameDecisions::OFFER_MESSAGES['notSent']],
            $session === null => ['ok' => false, 'message' => GameDecisions::OFFER_MESSAGES['signedOut']],
            default => GameDecisions::decideOffer($session, $offerId, $request->input('accept') === 'true'),
        };

        return $this->answerAt($request, $state, $shortname, 'downloads');
    }

    /** @param callable(Client, Client, string): array{ok: bool, message: string, flash?: string} $write */
    private function hideOrShow(Request $request, string $shortname, callable $write): RedirectResponse
    {
        $messages = GameDecisions::VISIBILITY_MESSAGES;
        $session = HubSession::client();
        $userId = HubSession::userId();
        if ($session === null || $userId === null) {
            return $this->answerAt($request, ['ok' => false, 'message' => $messages['signedOut']], $shortname, 'visibility');
        }
        try {
            $admin = Supabase::admin();
        } catch (SupabaseException) {
            return $this->answerAt($request, ['ok' => false, 'message' => $messages['notSaved']], $shortname, 'visibility');
        }
        $state = $write($session, $admin, $userId);
        if ($state['ok'] && $request->input('onSuccess') === 'edit') {
            return redirect(self::page($shortname).'?visibility='.$state['flash'].'#visibility');
        }

        return $this->answerAt($request, $state, $shortname, 'visibility');
    }

    /**
     * The form's answer, back on the page it was sent from and scrolled to the
     * form's own section, where the answer is drawn. The edit page is long, so
     * without the anchor a save near the end reloads at the top and its answer
     * is out of sight. A form sent from another page, such as the game page's
     * hide button, goes back there without an anchor.
     *
     * @param  array{ok: bool, message: string}  $state
     */
    private function answerAt(Request $request, array $state, string $shortname, string $section): RedirectResponse
    {
        $response = $this->answer($request, $state, self::page($shortname));
        $target = strtok($response->getTargetUrl(), '#');
        if (parse_url($target, PHP_URL_PATH) === self::page($shortname) && preg_match('/\A[\w-]+\z/', $section) === 1) {
            $response->setTargetUrl($target.'#'.$section);
        }

        return $response;
    }

    private static function page(string $shortname): string
    {
        return '/games/'.$shortname.'/edit';
    }

    private static function text(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : '';
    }

    /** @return list<mixed> */
    private static function list(Request $request, string $key): array
    {
        $value = $request->input($key);

        return is_array($value) ? array_values($value) : [];
    }
}
