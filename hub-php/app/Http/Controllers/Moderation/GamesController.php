<?php

namespace App\Http\Controllers\Moderation;

use App\Auth\HubSession;
use App\Domain\Account\Caller;
use App\Domain\Games\Offers;
use App\Domain\Games\Stored;
use App\Domain\Moderation\Access;
use App\Domain\Moderation\GameDecisions;
use App\Support\TextOrder;
use Illuminate\Database\QueryException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * `/moderation/games`: offered downloads, hidden games and releases, and
 * featured games, from `app/moderation/games/page.tsx`. The
 * writes are the ones `app/games/actions.ts` makes, see {@see GameDecisions}.
 */
class GamesController extends ModerationController
{
    private const PAGE = '/moderation/games';

    public function index(Request $request): View|RedirectResponse
    {
        $client = Access::moderatorCaller();
        // This page sends a stranger to /moderation, which decides what they see.
        if ($client === null) {
            return redirect('/moderation');
        }
        $visibility = $request->query('visibility');
        $flash = is_string($visibility) ? (GameDecisions::VISIBILITY_FLASH_MESSAGES[$visibility] ?? null) : null;

        $read = function (callable $query): array {
            try {
                return $query();
            } catch (QueryException) {
                return [];
            }
        };

        // Only moderators reach this page, and they see every game and release.
        return view('moderation.games', [
            'flash' => $flash,
            'offers' => Offers::fetchDownloadOffers(),
            'hiddenGames' => $read(fn () => DB::table('game')->whereNotNull('hidden_at')->orderBy('created_at')->orderBy('id')->get(['shortname', 'hidden_at'])
                ->map(fn (object $row) => Stored::row($row, times: ['hidden_at']))->all()),
            'hiddenVersions' => $read(fn () => DB::table('game_version as v')->leftJoin('game as g', 'g.id', '=', 'v.game_id')
                ->whereNotNull('v.hidden_at')->orderByDesc('v.hidden_at')->get(['v.version', 'v.hidden_at', 'g.shortname'])
                ->map(fn (object $row) => ['version' => $row->version, 'hidden_at' => Stored::row($row, times: ['hidden_at'])['hidden_at'], 'game' => ['shortname' => $row->shortname]])->all()),
            'featured' => $read(fn () => TextOrder::orderBy(DB::table('game')->whereNotNull('featured_at'), 'shortname')->get(['shortname', 'featured_at'])
                ->map(fn (object $row) => Stored::row($row, times: ['featured_at']))->all()),
        ]);
    }

    public function visibility(Request $request): RedirectResponse
    {
        return $this->hideOrShow($request, fn ($session, $userId) => GameDecisions::setGameVisibility(
            $session, $userId, (string) $request->input('shortname', ''), $request->input('hidden') === 'true',
        ), (string) $request->input('shortname', '') !== '');
    }

    public function versionVisibility(Request $request): RedirectResponse
    {
        return $this->hideOrShow($request, fn ($session, $userId) => GameDecisions::setVersionVisibility(
            $session, $userId, (string) $request->input('shortname', ''), (string) $request->input('version', ''), $request->input('hidden') === 'true',
        ), (string) $request->input('shortname', '') !== '' && (string) $request->input('version', '') !== '');
    }

    public function feature(Request $request): RedirectResponse
    {
        $messages = GameDecisions::FEATURED_MESSAGES;
        if (trim((string) $request->input('shortname', '')) === '') {
            return $this->answer($request, ['ok' => false, 'message' => $messages['notSent']], self::PAGE);
        }
        $session = HubSession::caller();
        $userId = HubSession::userId();
        if ($session === null || $userId === null) {
            return $this->answer($request, ['ok' => false, 'message' => $messages['signedOut']], self::PAGE);
        }

        return $this->answer($request, GameDecisions::setGameFeatured(
            $session, $userId, (string) $request->input('shortname'), $request->input('featured') === 'true',
        ), self::PAGE);
    }

    public function offer(Request $request): RedirectResponse
    {
        $offerId = GameDecisions::offerId($request->input('offer'));
        $session = HubSession::caller();
        $state = match (true) {
            $offerId === null => ['ok' => false, 'message' => GameDecisions::OFFER_MESSAGES['notSent']],
            $session === null => ['ok' => false, 'message' => GameDecisions::OFFER_MESSAGES['signedOut']],
            default => GameDecisions::decideOffer($session, $offerId, $request->input('accept') === 'true'),
        };

        return $this->answer($request, $state, self::PAGE);
    }

    /**
     * The order of answers `setGameVisibility` gives: the form, then the
     * session, then the secret key. The unhide buttons lose their row on
     * success, so they redirect with the confirmation's key instead.
     *
     * @param  callable(Caller, string): array{ok: bool, message: string, flash?: string}  $write
     */
    private function hideOrShow(Request $request, callable $write, bool $sent): RedirectResponse
    {
        $messages = GameDecisions::VISIBILITY_MESSAGES;
        if (! $sent) {
            return $this->answer($request, ['ok' => false, 'message' => $messages['notSent']], self::PAGE);
        }
        $session = HubSession::caller();
        $userId = HubSession::userId();
        if ($session === null || $userId === null) {
            return $this->answer($request, ['ok' => false, 'message' => $messages['signedOut']], self::PAGE);
        }
        $state = $write($session, $userId);
        if ($state['ok'] && $request->input('onSuccess') === 'moderation') {
            return redirect(self::PAGE.'?visibility='.$state['flash']);
        }

        return $this->answer($request, $state, self::PAGE);
    }
}
