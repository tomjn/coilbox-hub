<?php

namespace App\Auth;

/**
 * Signing in on a developer's machine without Supabase or an OAuth app
 * (#723). The routes exist only when `APP_ENV` is `local`, and only answer a
 * browser on the same machine, so a production hub never offers it. A name
 * signs in to the same account each time, as a `local` provider account.
 */
final class LocalSignIn
{
    public const PROVIDER = 'local';

    /** Whether this request may use it. */
    public static function allowed(?string $ip): bool
    {
        return app()->environment('local') && in_array($ip, ['127.0.0.1', '::1'], true);
    }

    /** Signs the name in and answers the hub account's id. */
    public static function signIn(string $name): string
    {
        $id = mb_strtolower($name);

        return HubAccounts::signIn([
            'provider' => self::PROVIDER,
            'id' => $id,
            'email' => null,
            'verified' => false,
            'data' => [
                'name' => $name,
                'full_name' => $name,
                'sub' => $id,
                'provider_id' => $id,
                'email_verified' => false,
                'phone_verified' => false,
            ],
        ]);
    }
}
