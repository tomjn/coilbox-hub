<?php

namespace App\Domain\Account;

use App\Auth\Factors;
use App\Data\Client;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * What a signed in session may do with a capability (#994). These were the
 * Postgres functions `capability_access`, `has_capability` and `is_moderator`.
 *
 * An account holds a capability in `user_capability`. A session uses it only
 * when it has entered a code from one of the account's authenticator apps, or
 * when the account has none. Nobody signed in, and the admin client, hold
 * nothing. A database error is a no.
 */
final class Capabilities
{
    /** Every answer {@see access()} gives. */
    public const ANSWERS = ['granted', 'verify', 'enrol', 'none'];

    /**
     * `none` without the capability, `granted` in a session that entered a
     * second factor or for an account with none, otherwise `verify`. `enrol`
     * would follow from a rule that every holder must have a second factor,
     * which the hub does not have.
     */
    public static function access(?Client $session, string $capability): string
    {
        $userId = $session?->knownUserId();
        if ($userId === null || $session->role() !== 'authenticated') {
            return 'none';
        }
        try {
            if (! self::holds($userId, $capability)) {
                return 'none';
            }
            if ($session->aal() === 'aal2') {
                return 'granted';
            }

            return Factors::hasVerified($userId) ? 'verify' : 'granted';
        } catch (QueryException) {
            return 'none';
        }
    }

    /** Whether this session may use the capability now. */
    public static function granted(?Client $session, string $capability): bool
    {
        return self::access($session, $capability) === 'granted';
    }

    /** Whether this session may moderate now. */
    public static function isModerator(?Client $session): bool
    {
        return self::granted($session, 'can_moderate');
    }

    /** Whether an account holds a capability, whatever its session. */
    public static function holds(string $userId, string $capability): bool
    {
        return DB::table('user_capability')->where('user_id', $userId)->where('capability', $capability)->exists();
    }
}
