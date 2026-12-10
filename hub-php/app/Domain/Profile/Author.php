<?php

namespace App\Domain\Profile;

use App\Data\Client;
use App\Data\DataException;
use Illuminate\Support\Facades\DB;

/** An account's name as other people see it, from the Next app's `lib/author.ts`. */
final class Author
{
    /** The display name on the account's `profile` row, or null when it has none or the read fails. */
    public static function displayName(Client $client, string $userId): ?string
    {
        try {
            $row = $client->from('profile')->select('display_name')->eq('user_id', $userId)->maybeSingle();
        } catch (DataException) {
            return null;
        }

        return $row === null ? null : $row['display_name'];
    }

    /**
     * The name to keep beside something an account asks for or publishes, as it
     * stands now: its display name, or `Unknown` when it has none or nobody is
     * signed in. It was the Postgres function `current_author_name` until #994.
     */
    public static function currentName(?string $userId): string
    {
        $name = $userId === null ? null : DB::table('profile')->where('user_id', $userId)->value('display_name');

        return is_string($name) ? $name : 'Unknown';
    }

    /**
     * The account with this display name, ignoring capitals as the unique
     * index on `lower(display_name)` does. Null when nobody has it or the read fails.
     */
    public static function idForName(Client $client, string $name): ?string
    {
        $pattern = addcslashes($name, '\\%_');
        try {
            $rows = $client->from('profile')->select('user_id,display_name')->ilike('display_name', $pattern)->limit(2)->get();
        } catch (DataException) {
            return null;
        }

        return count($rows) === 1 ? (string) $rows[0]['user_id'] : null;
    }

    /**
     * The address of an account's profile, by name when the name can stand in
     * a path. A name with a slash, a name of dots, or one shaped like an
     * account id uses the id, because the browser or the route reads those differently.
     */
    public static function profileHref(string $userId, ?string $name): string
    {
        if ($name === null || trim($name, '.') === '' || str_contains($name, '/') || Contributions::parseAccountId($name) !== null) {
            return '/profile/'.$userId;
        }

        return '/profile/'.rawurlencode($name);
    }
}
