<?php

namespace App\Auth;

use App\Supabase\Client;
use App\Supabase\Local\Profiles;
use App\Supabase\Supabase;
use App\Supabase\SupabaseException;

/**
 * The signed in visitor, kept in the Laravel session: the account's id and
 * its authenticator level, nothing more. The hub signs people in itself
 * (#602), and every area's rules are the hub's, so no token is needed.
 *
 * The `nav` entry is only for drawing the header.
 */
final class HubSession
{
    /** Where a browser signed in through Supabase kept its tokens, removed on sight (#636). */
    private const SUPABASE = 'supabase';

    private const HUB = 'hub';

    /** Starts a session for an account the hub signed in. */
    public static function startHub(string $userId): void
    {
        session()->regenerate();
        session()->forget(self::SUPABASE);
        session()->put(self::HUB, ['user_id' => $userId, 'aal' => 'aal1']);
        request()->attributes->remove('hub.session');
        Profiles::seed(HubAccounts::user($userId) ?? []);
        self::refreshNav();
    }

    /** Whether this browser is signed in. */
    public static function onHub(): bool
    {
        return self::hub() !== null;
    }

    public static function userId(): ?string
    {
        return self::hub()['user_id'] ?? null;
    }

    public static function signedIn(): bool
    {
        return self::hub() !== null;
    }

    /** A client acting as the signed in account, or null when signed out. */
    public static function client(): ?Client
    {
        $hub = self::hub();

        return $hub === null ? null : Supabase::forUser($hub['user_id'], $hub['aal']);
    }

    /** The authenticator level of this session, `aal1` or `aal2`. */
    public static function aal(): string
    {
        return self::hub()['aal'] ?? 'aal1';
    }

    /**
     * Rewrites the header's view of the visitor: their display name and their
     * access to moderation, `writeNav` in the Next app. Call it after anything
     * that changes either.
     */
    public static function refreshNav(): void
    {
        $client = self::client();
        $id = self::userId();
        if ($client === null || $id === null) {
            session()->forget('nav');

            return;
        }
        $name = null;
        try {
            $row = $client->from('profile')->select('display_name')->eq('user_id', $id)->maybeSingle();
            $name = $row['display_name'] ?? null;
        } catch (SupabaseException) {
        }
        $moderation = 'none';
        try {
            $answer = $client->rpc('capability_access', ['capability' => 'can_moderate']);
            $moderation = in_array($answer, ['granted', 'verify', 'enrol', 'none'], true) ? $answer : 'none';
        } catch (SupabaseException) {
        }
        session()->put('nav', ['id' => $id, 'name' => $name, 'moderation' => $moderation]);
    }

    /** Raises the session to `aal2`, after a code from an authenticator app. */
    public static function upgrade(): void
    {
        $hub = self::hub();
        if ($hub === null) {
            return;
        }
        session()->migrate(true);
        session()->put(self::HUB, ['user_id' => $hub['user_id'], 'aal' => 'aal2']);
        request()->attributes->remove('hub.session');
        self::refreshNav();
    }

    public static function signOut(): void
    {
        session()->forget([self::SUPABASE, self::HUB, 'nav']);
        request()->attributes->remove('hub.session');
        session()->invalidate();
        session()->regenerateToken();
    }

    /**
     * The hub session, checked once a request: the account must still exist
     * and not be banned. A browser still holding Supabase tokens counts as
     * signed out.
     *
     * @return array{user_id: string, aal: string}|null
     */
    private static function hub(): ?array
    {
        $attributes = request()->attributes;
        if ($attributes->has('hub.session')) {
            return $attributes->get('hub.session');
        }
        if (session()->has(self::SUPABASE)) {
            session()->forget([self::SUPABASE, 'nav']);
        }
        $hub = session(self::HUB);
        $valid = null;
        if (is_array($hub)) {
            if (HubAccounts::active((string) $hub['user_id'])) {
                $valid = ['user_id' => (string) $hub['user_id'], 'aal' => $hub['aal'] === 'aal2' ? 'aal2' : 'aal1'];
            } else {
                session()->forget([self::HUB, 'nav']);
            }
        }
        $attributes->set('hub.session', $valid);

        return $valid;
    }
}
