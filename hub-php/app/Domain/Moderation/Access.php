<?php

namespace App\Domain\Moderation;

use App\Auth\HubSession;
use App\Domain\Account\Caller;
use App\Domain\Account\Capabilities;
use App\Http\Controllers\Auth\AccountController;
use Illuminate\Http\RedirectResponse;

/**
 * Who may open a moderation page, `lib/access/secondFactor.ts` in the Next app.
 *
 * {@see Capabilities} is the authority. `isModerator()` says yes or no for
 * this session, and `access()` says why not: `granted`, `verify` (a second
 * factor exists and this session has not entered a code), `enrol` (everybody
 * must have one and this account has none) or `none`.
 */
final class Access
{
    public const ANSWERS = ['granted', 'verify', 'enrol', 'none'];

    /** Where an account sets up a second factor. */
    public const ENROL_PATH = '/account#second-factor';

    /** Anything that is not one of the answers is `none`. */
    public static function toCapabilityAccess(mixed $value): string
    {
        return in_array($value, self::ANSWERS, true) ? $value : 'none';
    }

    /** Whether this client's session may moderate. An error is a no. */
    public static function isModerator(?Caller $client): bool
    {
        return Capabilities::isModerator($client);
    }

    /**
     * The signed in visitor's own client when they may moderate, otherwise
     * null. Every page and every action asks this first.
     */
    public static function moderatorCaller(): ?Caller
    {
        $client = HubSession::caller();

        return self::isModerator($client) ? $client : null;
    }

    /** What the visitor may do with one capability. Signed out, or an error, is `none`. */
    public static function capabilityAccess(string $capability): string
    {
        return Capabilities::access(HubSession::caller(), $capability);
    }

    /**
     * What a moderation page does once `is_moderator()` has said no. A
     * moderator who has not entered a code this session is sent to enter one,
     * and one who must enrol is sent to do that. Everybody else gets a 404,
     * because whether these pages exist is not something a stranger needs to
     * learn. `$next` is the page to come back to.
     */
    public static function refuse(string $next): RedirectResponse
    {
        $access = self::capabilityAccess('can_moderate');
        if ($access === 'verify') {
            return redirect(AccountController::stepUpPath($next));
        }
        if ($access === 'enrol') {
            return redirect(self::ENROL_PATH);
        }
        abort(404);
    }
}
