<?php

namespace App\Domain\Moderation;

use App\Domain\Account\Caller;
use App\Domain\Account\Capabilities;
use App\Domain\Account\NotAllowed;
use App\Domain\Games\DownloadOffers;
use App\Domain\Games\Editor;
use App\Domain\Points\CommunityPoints;
use App\Support\HubCache;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The writes `/moderation/games` makes: deciding an ownership request,
 * hiding or showing a game or a release, featuring a game, and deciding an
 * offered download.
 */
final class GameDecisions
{
    public const VISIBILITY_MESSAGES = [
        'signedOut' => 'You are signed out. Sign in, then try again.',
        'notAllowed' => "You can no longer change this. Only the game's owner or a moderator can hide or show it.",
        'notSaved' => 'That could not be saved. Try again in a few minutes.',
        'notSent' => 'The form did not reach the hub. Reload the page and try again.',
    ];

    /**
     * The confirmations a hide or show redirect carries, by key. The URL
     * carries the key and never the words, so nobody can hand a moderator a
     * link that puts their own words on the hub's page.
     */
    public const VISIBILITY_FLASH_MESSAGES = [
        'game-hidden' => 'Game hidden.',
        'game-shown' => 'Game shown again.',
        'release-hidden' => 'Release hidden.',
        'release-shown' => 'Release shown again.',
    ];

    public const FEATURED_MESSAGES = [
        'featured' => 'Game featured.',
        'unfeatured' => 'Game no longer featured.',
        'signedOut' => 'You are signed out. Sign in, then try again.',
        'notAllowed' => 'Only a moderator can feature a game.',
        'notFound' => 'No game with that shortname.',
        'notSaved' => 'That could not be saved. Try again in a few minutes.',
        'notSent' => 'The form did not reach the hub. Reload the page and try again.',
    ];

    public const OFFER_MESSAGES = [
        'accepted' => "Added to this game's downloads.",
        'declined' => 'Offer turned down.',
        'signedOut' => 'You are signed out. Sign in, then decide again.',
        'notAllowed' => "Only the game's owner or a moderator can decide an offered download.",
        'gone' => 'Somebody has already decided that one.',
        'notSaved' => 'That could not be saved. Try again in a few minutes.',
        'notSent' => 'The form did not reach the hub. Reload the page and try again.',
    ];

    /**
     * Approve or decline an ownership request. Approving moves ownership in
     * the same breath as the state, so an approved ask never sits beside an
     * unowned game. Silent, as maps are in {@see MapOwnership::decideRequest()},
     * except that this returns false when the request was approved and
     * ownership still did not move.
     */
    public static function decideRequest(Caller $session, string $userId, string $id, bool $approve): bool
    {
        if ($id === '' || ! Access::isModerator($session)) {
            return true;
        }
        try {
            $request = DB::table('game_ownership_request')->where('id', (int) $id)->first(['game_id', 'state', 'requested_by']);
            if ($request === null || $request->state !== 'open') {
                return true;
            }
            // Only while it is open, so a second moderator deciding at the same moment changes nothing.
            $decided = DB::table('game_ownership_request')->where('id', (int) $id)->where('state', 'open')->update([
                'state' => $approve ? 'approved' : 'declined',
                'decided_by' => $userId,
                'decided_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        } catch (QueryException) {
            return true;
        }
        if ($decided === 0 || ! $approve) {
            return true;
        }
        $request = (array) $request;
        try {
            $moved = DB::table('game')->where('id', $request['game_id'])
                ->update(['owner_user_id' => $request['requested_by'], 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
        } catch (QueryException) {
            return false;
        }
        if ($moved === 0) {
            return false;
        }
        // The cached game page holds the owner, which decides who sees the edit controls.
        HubCache::invalidate([HubCache::GAMES]);
        // Ownership pays one account at a time, so the old owner's points go first.
        CommunityPoints::revoke(CommunityPoints::GAME_OWNER, (string) $request['game_id']);
        CommunityPoints::award($request['requested_by'], CommunityPoints::GAME_OWNER, (string) $request['game_id']);

        return true;
    }

    /**
     * Hide or show a game, as its owner or a moderator. `$flash` is the key
     * of the confirmation, set when the write landed.
     *
     * @return array{ok: bool, message: string, flash?: string}
     */
    public static function setGameVisibility(Caller $session, string $userId, string $shortname, bool $hidden): array
    {
        if ($shortname === '') {
            return ['ok' => false, 'message' => self::VISIBILITY_MESSAGES['notSent']];
        }
        $game = Editor::editableGame($session, $userId, $shortname);
        if ($game === null) {
            return ['ok' => false, 'message' => self::VISIBILITY_MESSAGES['notAllowed']];
        }
        try {
            DB::table('game')->where('id', $game['id'])->update(self::stored(self::who('hidden', $hidden, $userId)) + ['updated_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
        } catch (QueryException $e) {
            Log::error("setGameVisibility: {$shortname} was not updated", ['error' => $e->getMessage()]);

            return ['ok' => false, 'message' => self::VISIBILITY_MESSAGES['notSaved']];
        }
        HubCache::invalidate([HubCache::GAMES]);
        $flash = $hidden ? 'game-hidden' : 'game-shown';

        return ['ok' => true, 'message' => self::VISIBILITY_FLASH_MESSAGES[$flash], 'flash' => $flash];
    }

    /** @return array{ok: bool, message: string, flash?: string} */
    public static function setVersionVisibility(Caller $session, string $userId, string $shortname, string $version, bool $hidden): array
    {
        $version = mb_substr($version, 0, 64);
        if ($shortname === '' || $version === '') {
            return ['ok' => false, 'message' => self::VISIBILITY_MESSAGES['notSent']];
        }
        $game = Editor::editableGame($session, $userId, $shortname);
        if ($game === null) {
            return ['ok' => false, 'message' => self::VISIBILITY_MESSAGES['notAllowed']];
        }
        try {
            DB::table('game_version')->where('game_id', $game['id'])->where('version', $version)
                ->update(self::stored(self::who('hidden', $hidden, $userId)));
        } catch (QueryException $e) {
            Log::error("setVersionVisibility: {$shortname} {$version} was not updated", ['error' => $e->getMessage()]);

            return ['ok' => false, 'message' => self::VISIBILITY_MESSAGES['notSaved']];
        }
        HubCache::invalidate([HubCache::GAMES]);
        $flash = $hidden ? 'release-hidden' : 'release-shown';

        return ['ok' => true, 'message' => self::VISIBILITY_FLASH_MESSAGES[$flash], 'flash' => $flash];
    }

    /**
     * Put a game above the rule on the listing. Asks `is_moderator` and
     * nothing else, because an owner may hide their game but not feature it.
     *
     * @return array{ok: bool, message: string}
     */
    public static function setGameFeatured(Caller $session, string $userId, string $shortname, bool $featured): array
    {
        $shortname = trim($shortname);
        if ($shortname === '') {
            return ['ok' => false, 'message' => self::FEATURED_MESSAGES['notSent']];
        }
        if (! Access::isModerator($session)) {
            return ['ok' => false, 'message' => self::FEATURED_MESSAGES['notAllowed']];
        }
        try {
            // The updated time always changes, so a matched row always counts.
            $rows = DB::table('game')->where('shortname', $shortname)
                ->update(self::stored(self::who('featured', $featured, $userId)) + ['updated_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
        } catch (QueryException $e) {
            Log::error("setGameFeatured: {$shortname} was not updated", ['error' => $e->getMessage()]);

            return ['ok' => false, 'message' => self::FEATURED_MESSAGES['notSaved']];
        }
        // The form takes a shortname by hand, so a typo is the ordinary way here.
        if ($rows === 0) {
            return ['ok' => false, 'message' => self::FEATURED_MESSAGES['notFound']];
        }
        HubCache::invalidate([HubCache::GAMES]);

        return ['ok' => true, 'message' => self::FEATURED_MESSAGES[$featured ? 'featured' : 'unfeatured']];
    }

    /**
     * Accept or turn down an offered download. {@see DownloadOffers::decide()}
     * decides whether this caller may.
     *
     * @return array{ok: bool, message: string}
     */
    public static function decideOffer(Caller $session, int $offerId, bool $accept): array
    {
        $userId = $session->userId();
        try {
            $decided = DownloadOffers::decide($userId, Capabilities::isModerator($session), $offerId, $accept);
        } catch (NotAllowed) {
            return ['ok' => false, 'message' => self::OFFER_MESSAGES['notAllowed']];
        } catch (QueryException $e) {
            Log::error("decideDownloadOffer: offer {$offerId} was not decided", ['error' => $e->getMessage()]);

            return ['ok' => false, 'message' => self::OFFER_MESSAGES['notSaved']];
        }
        if ($decided !== true) {
            return ['ok' => false, 'message' => self::OFFER_MESSAGES['gone']];
        }
        if ($accept) {
            HubCache::invalidate([HubCache::GAMES]);
        }

        return ['ok' => true, 'message' => self::OFFER_MESSAGES[$accept ? 'accepted' : 'declined']];
    }

    /** An offer id off a form field, or null unless it is a positive whole number. */
    public static function offerId(mixed $value): ?int
    {
        return ApprovedConflicts::conflictId($value);
    }

    /**
     * Who and when ride one update, and clearing clears both, so a row never
     * carries a stale name.
     *
     * @return array<string, string|null>
     */
    public static function who(string $column, bool $on, string $userId): array
    {
        return $on
            ? ["{$column}_at" => Meters::iso(new \DateTimeImmutable), "{$column}_by" => $userId]
            : ["{$column}_at" => null, "{$column}_by" => null];
    }

    /**
     * {@see who()}'s values as stored.
     *
     * @param  array<string, string|null>  $values
     * @return array<string, string|null>
     */
    public static function stored(array $values): array
    {
        foreach ($values as $column => $value) {
            if ($value !== null && str_ends_with($column, '_at')) {
                $values[$column] = Carbon::parse((string) $value)->utc()->format('Y-m-d H:i:s.u');
            }
        }

        return $values;
    }
}
