<?php

namespace App\Data;

/**
 * Builds data clients. See {@see Client} for which one to use where.
 */
class Data
{
    public static function anon(): Client
    {
        return new Client;
    }

    /** A signed in account: its id and authenticator level, `aal1` or `aal2`. */
    public static function forUser(string $userId, string $aal): Client
    {
        return new Client($userId, $aal);
    }

    public static function admin(): Client
    {
        return new Client(admin: true);
    }
}
