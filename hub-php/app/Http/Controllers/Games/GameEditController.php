<?php

namespace App\Http\Controllers\Games;

use App\Auth\HubSession;
use App\Domain\Account\Caller;
use App\Domain\Games\Cached;
use App\Domain\Games\Editor;
use App\Domain\Games\GameEdits;
use App\Domain\Games\Labels;
use App\Domain\Games\Milestones;
use App\Domain\Games\Offers;
use App\Domain\Games\Page;
use App\Domain\Games\Stored;
use App\Domain\Games\Viewer;
use App\Domain\Moderation\Access;
use App\Domain\Moderation\GameDecisions;
use App\Http\Controllers\Moderation\ModerationController;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * A game's edit page for its owner or a moderator, and the form posts behind it, the game page's owner controls and a unit's
 * snippet form.
 *
 * Extends the moderation base only for `answer()`, which flashes each form's
 * result back under its own key.
 */
class GameEditController extends ModerationController
{
    public function edit(Request $request, string $shortname): View|RedirectResponse
    {
        $session = HubSession::caller();
        $userId = HubSession::userId();
        // The Next page sent a stranger to /auth/sign-in, which never existed.
        if ($session === null || $userId === null) {
            return redirect('/sign-in?next='.rawurlencode('/games/'.$shortname.'/edit'));
        }

        // Read as the visitor, not the cached read, so an owner or a
        // moderator can still reach a game they have hidden.
        $page = Page::loadGamePage($shortname, new Viewer($userId, Access::isModerator($session)));
        if ($page === null) {
            abort(404);
        }
        // Neither owner nor moderator gets the same answer as an unknown shortname.
        $editable = Editor::editableGame($session, $userId, $shortname);
        if ($editable === null) {
            abort(404);
        }

        // Offers are read only after the check above found the game.
        $offers = Offers::fetchDownloadOffers($editable['id']);

        // Every release reported so far, hidden ones included, since managing
        // them is what this page is for.
        try {
            $versions = DB::table('game_version')->where('game_id', $editable['id'])
                ->orderByRaw('last_seen_at is null desc')->orderByDesc('last_seen_at')
                ->get(['version', 'hidden_at'])->map(fn (object $row) => Stored::row($row, times: ['hidden_at']))->all();
        } catch (QueryException) {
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
            HubSession::caller(), HubSession::userId(), $shortname,
            self::text($request, 'display_name'), self::text($request, 'description'),
            self::list($request, 'label'), self::list($request, 'url'),
        ), $shortname, 'details');
    }

    public function factions(Request $request, string $shortname): RedirectResponse
    {
        return $this->answerAt($request, GameEdits::editConquestFactions(
            HubSession::caller(), HubSession::userId(), $shortname, self::text($request, 'factions'),
        ), $shortname, 'factions');
    }

    public function factionText(Request $request, string $shortname): RedirectResponse
    {
        return $this->answerAt($request, GameEdits::editFactionText(
            HubSession::caller(), HubSession::userId(), $shortname,
            self::text($request, 'faction_key'), self::text($request, 'faction_tagline'), self::text($request, 'faction_description'),
        ), $shortname, 'faction-'.self::text($request, 'faction_key'));
    }

    public function downloads(Request $request, string $shortname): RedirectResponse
    {
        return $this->answerAt($request, GameEdits::editDownloadSources(
            HubSession::caller(), HubSession::userId(), $shortname, self::text($request, 'downloads'),
        ), $shortname, 'downloads');
    }

    public function image(Request $request, string $shortname): RedirectResponse
    {
        return $this->answerAt($request, GameEdits::uploadGameImage(
            HubSession::caller(), HubSession::userId(), $shortname, self::text($request, 'kind'),
            $request->file('image'), self::text($request, 'note'),
        ), $shortname, 'picture-'.self::text($request, 'kind'));
    }

    public function removeImage(Request $request, string $shortname): RedirectResponse
    {
        return $this->answerAt($request, GameEdits::removeGameImage(
            HubSession::caller(), HubSession::userId(), $shortname, self::text($request, 'kind'),
        ), $shortname, 'picture-'.self::text($request, 'kind'));
    }

    public function snippet(Request $request, string $shortname): RedirectResponse
    {
        return $this->answer($request, GameEdits::setSnippet(
            HubSession::caller(), HubSession::userId(), $shortname, self::text($request, 'unit_name'), self::text($request, 'snippet'),
        ), '/games/'.$shortname);
    }

    public function addMilestone(Request $request, string $shortname): RedirectResponse
    {
        return $this->answerAt($request, Milestones::add(
            HubSession::caller(), HubSession::userId(), $shortname, self::text($request, 'unit_name'), self::text($request, 'milestone_label'),
        ), $shortname, 'milestones');
    }

    public function renameMilestone(Request $request, string $shortname): RedirectResponse
    {
        return $this->answerAt($request, Milestones::rename(
            HubSession::caller(), HubSession::userId(), $shortname, self::text($request, 'unit_name'), self::text($request, 'milestone_label'),
        ), $shortname, 'milestones');
    }

    public function removeMilestone(Request $request, string $shortname): RedirectResponse
    {
        return $this->answerAt($request, Milestones::remove(
            HubSession::caller(), HubSession::userId(), $shortname, self::text($request, 'unit_name'),
        ), $shortname, 'milestones');
    }

    /** The game page says what happened. A signed out visitor is sent to sign in. */
    public function requestOwnership(Request $request, string $shortname): RedirectResponse
    {
        $session = HubSession::caller();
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
        return $this->hideOrShow($request, $shortname, fn ($session, $userId) => GameDecisions::setGameVisibility(
            $session, $userId, $shortname, $request->input('hidden') === 'true',
        ));
    }

    public function versionVisibility(Request $request, string $shortname): RedirectResponse
    {
        if (self::text($request, 'version') === '') {
            return $this->answerAt($request, ['ok' => false, 'message' => GameDecisions::VISIBILITY_MESSAGES['notSent']], $shortname, 'visibility');
        }

        return $this->hideOrShow($request, $shortname, fn ($session, $userId) => GameDecisions::setVersionVisibility(
            $session, $userId, $shortname, self::text($request, 'version'), $request->input('hidden') === 'true',
        ));
    }

    /** An offered download, decided from the edit page. `DownloadOffers` checks who may. */
    public function offer(Request $request, string $shortname): RedirectResponse
    {
        $offerId = GameDecisions::offerId($request->input('offer'));
        $session = HubSession::caller();
        $state = match (true) {
            $offerId === null => ['ok' => false, 'message' => GameDecisions::OFFER_MESSAGES['notSent']],
            $session === null => ['ok' => false, 'message' => GameDecisions::OFFER_MESSAGES['signedOut']],
            default => GameDecisions::decideOffer($session, $offerId, $request->input('accept') === 'true'),
        };

        return $this->answerAt($request, $state, $shortname, 'downloads');
    }

    /** @param callable(Caller, string): array{ok: bool, message: string, flash?: string} $write */
    private function hideOrShow(Request $request, string $shortname, callable $write): RedirectResponse
    {
        $messages = GameDecisions::VISIBILITY_MESSAGES;
        $session = HubSession::caller();
        $userId = HubSession::userId();
        if ($session === null || $userId === null) {
            return $this->answerAt($request, ['ok' => false, 'message' => $messages['signedOut']], $shortname, 'visibility');
        }
        $state = $write($session, $userId);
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
        // The page the form was sent from has a space in a short name as %20.
        if (rawurldecode((string) parse_url($target, PHP_URL_PATH)) === self::page($shortname) && preg_match('/\A[\w-]+\z/', $section) === 1) {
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
