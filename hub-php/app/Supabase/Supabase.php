<?php

namespace App\Supabase;

use App\Supabase\Local\GameStore;
use App\Supabase\Local\ItemStore;
use App\Supabase\Local\MapStore;
use App\Supabase\Local\MirrorStore;
use App\Supabase\Local\PictureStore;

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

    /** `$userId` is who the token belongs to. Without it the local store refuses the token (#636). */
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

    /** Every area the hub reads is in MariaDB, so the clients never reach Supabase for them. */
    private static function allLocal(): bool
    {
        foreach ([GameStore::class, PictureStore::class, MapStore::class, MirrorStore::class, ItemStore::class] as $store) {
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
