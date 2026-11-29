<?php

namespace App\Supabase;

use App\Supabase\Local\SignInStore;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Builds Supabase clients from `config/hub.php`. See {@see Client} for which
 * one to use where.
 */
class Supabase
{
    /** Whether the Supabase project is set, as sign in through Supabase needs. */
    public static function configured(): bool
    {
        return self::url() !== '' && config('hub.supabase.publishable_key') !== '';
    }

    /**
     * Whether the hub can read its data: from Supabase, or with every area in
     * MariaDB, as on a developer's machine with no Supabase set (#723).
     */
    public static function readable(): bool
    {
        return self::configured() || self::allLocal();
    }

    public static function anon(): Client
    {
        return new Client(self::url(), (string) config('hub.supabase.publishable_key'), null, self::timeout());
    }

    /** `$userId` saves the local store asking Supabase Auth who the token is. */
    public static function forToken(string $accessToken, ?string $userId = null): Client
    {
        return new Client(self::url(), (string) config('hub.supabase.publishable_key'), $accessToken, self::timeout(), $userId);
    }

    /**
     * A signed in browser once sign in runs on the hub (#602): the account's
     * id and authenticator level, and no Supabase token. Only the tables in
     * MariaDB know who it is.
     */
    public static function forUser(string $userId, string $aal): Client
    {
        return new Client(self::url(), (string) config('hub.supabase.publishable_key'), null, self::timeout(), $userId, false, $aal);
    }

    public static function admin(): Client
    {
        $key = (string) config('hub.supabase.service_role_key');
        if ($key === '' && ! self::allLocal()) {
            throw new SupabaseException('SUPABASE_SERVICE_ROLE_KEY is not set', 500, 'CONFIG');
        }

        return new Client(self::url(), $key, null, self::timeout(), admin: true);
    }

    /**
     * Who an access token belongs to, asked of Supabase Auth, the same check
     * the Next app's `authenticateBearer` makes with `auth.getUser(token)`.
     * Returns the user object, or null when the token is not valid.
     *
     * @return array<string, mixed>|null
     */
    public static function userForToken(string $accessToken): ?array
    {
        try {
            $response = Http::withHeaders([
                'apikey' => (string) config('hub.supabase.publishable_key'),
                'Authorization' => 'Bearer '.$accessToken,
            ])->acceptJson()->timeout(self::timeout())->get(self::url().'/auth/v1/user');
        } catch (ConnectionException $e) {
            throw new SupabaseException('Could not reach Supabase Auth: '.$e->getMessage(), 0, 'CONNECTION');
        }
        if ($response->status() === 401 || $response->status() === 403) {
            return null;
        }
        if (! $response->successful()) {
            throw SupabaseException::fromResponse($response->status(), is_array($response->json()) ? $response->json() : null, 'Supabase Auth request failed');
        }
        $user = $response->json();

        return is_array($user) && isset($user['id']) ? $user : null;
    }

    /** Every area the hub reads is in MariaDB, so the clients never reach Supabase for them. */
    private static function allLocal(): bool
    {
        foreach (SignInStore::NEEDS as $store) {
            if (! $store::local()) {
                return false;
            }
        }

        return true;
    }

    public static function url(): string
    {
        return (string) config('hub.supabase.url');
    }

    private static function timeout(): int
    {
        return (int) config('hub.supabase.timeout', 10);
    }
}
