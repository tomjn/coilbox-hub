<?php

namespace App\Domain\Profile;

/** An account's name as other people see it. */
final class Author
{
    /**
     * The name to keep beside something an account asks for or publishes, as it
     * stands now: its display name, or `Unknown` when it has none or nobody is
     * signed in.
     */
    public static function currentName(?string $userId): string
    {
        return ($userId === null ? null : Profiles::name($userId)) ?? 'Unknown';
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
