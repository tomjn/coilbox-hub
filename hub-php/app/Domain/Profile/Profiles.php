<?php

namespace App\Domain\Profile;

use App\Data\Client;
use App\Data\Tables;
use App\Data\Values;
use App\Domain\Account\NotAllowed;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Display names, in `profile` (#1012). Anybody may read an account's id and
 * name, and nothing else of the row. Only the account itself may change its
 * name. The unique key on `name_key`, the lower cased name, keeps two
 * accounts from holding the same name, even when both save at once.
 *
 * Supabase had a `profile_on_sign_up` trigger that gave every new account a
 * profile through `seed_profile`. MariaDB has no such trigger, so the hub
 * calls {@see seed()} whenever it sees an account sign in or use an access
 * token (#601).
 */
final class Profiles
{
    /** What {@see rename()} answers when the name is taken, as Postgres coded it. */
    public const TAKEN = '23505';

    /** What {@see rename()} answers when the name is too short or too long. */
    public const OUT_OF_RANGE = '23514';

    /** What {@see rename()} answers when the account has no profile. */
    public const MISSING = 'missing';

    /** The sign in provider's fields tried for a name, in order. */
    private const NAME_FIELDS = ['full_name', 'name', 'preferred_username', 'user_name'];

    private const MIN = 2;

    private const MAX = 40;

    /** An account's display name, or null when it has none. */
    public static function name(string $userId): ?string
    {
        $name = DB::table('profile')->where('user_id', $userId)->value('display_name');

        return is_string($name) ? $name : null;
    }

    /**
     * Display names by account id, in one read. Accounts with no profile are
     * left out, so a missing key is a closed account.
     *
     * @param  list<string>  $userIds
     * @return array<string, string>
     */
    public static function names(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return DB::table('profile')->whereIn('user_id', array_values(array_unique($userIds)))
            ->pluck('display_name', 'user_id')->all();
    }

    /**
     * The account with this display name, ignoring capitals as `name_key`
     * does. Null when nobody has it.
     */
    public static function idForName(string $name): ?string
    {
        $id = DB::table('profile')->whereRaw('name_key = lower(?)', [$name])->value('user_id');

        return is_string($id) ? $id : null;
    }

    /**
     * Changes an account's display name. Only that account's own signed in
     * session may. Answers null when saved, else {@see TAKEN},
     * {@see OUT_OF_RANGE} or {@see MISSING}.
     *
     * @throws NotAllowed for anybody else, signed out visitors included
     */
    public static function rename(?Client $session, string $userId, string $name): ?string
    {
        if ($session?->role() !== 'authenticated' || $session->knownUserId() !== $userId) {
            throw new NotAllowed('Only the account itself may change its display name.');
        }
        if (! self::fits(Tables::btrim($name))) {
            return self::OUT_OF_RANGE;
        }
        // An update that changes nothing counts no rows in MariaDB, so the
        // row is looked for first.
        if (! DB::table('profile')->where('user_id', $userId)->exists()) {
            return self::MISSING;
        }
        try {
            DB::table('profile')->where('user_id', $userId)->update(['display_name' => $name, 'updated_at' => Values::now()]);
        } catch (UniqueConstraintViolationException) {
            return self::TAKEN;
        }

        return null;
    }

    /**
     * Makes sure this account has a profile and answers its display name.
     * Answers null when the user has no id. A database failure is reported,
     * not thrown, so it never stops a sign in.
     *
     * @param  array<string, mixed>  $user  in the shape Supabase Auth gave users: `id`, `email`, `user_metadata`
     */
    public static function seed(array $user): ?string
    {
        try {
            if (! isset($user['id'])) {
                return null;
            }

            return self::insert($user);
        } catch (QueryException $e) {
            report($e);

            return null;
        }
    }

    /** @param array<string, mixed> $user */
    private static function insert(array $user): string
    {
        $userId = strtolower((string) $user['id']);
        $metadata = is_array($user['user_metadata'] ?? null) ? $user['user_metadata'] : [];
        $base = self::base($userId, $metadata, is_string($user['email'] ?? null) ? $user['email'] : null);

        for ($number = 1; ; $number++) {
            $held = self::name($userId);
            if ($held !== null) {
                return $held;
            }
            $suffix = $number === 1 ? '' : ' '.$number;
            $candidate = $suffix === '' ? $base : rtrim(mb_substr($base, 0, self::MAX - mb_strlen($suffix)), ' ').$suffix;
            $now = Values::now();
            $inserted = DB::table('profile')->insertOrIgnore([
                'user_id' => $userId, 'display_name' => $candidate, 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($inserted > 0) {
                return $candidate;
            }
        }
    }

    /**
     * The name to start from: the provider's, then the part of the email
     * before the `@`, then `Coilbox user` and the start of the id.
     *
     * @param  array<string, mixed>  $metadata
     */
    public static function base(string $userId, array $metadata, ?string $email): string
    {
        foreach (self::NAME_FIELDS as $field) {
            $value = $metadata[$field] ?? null;
            if (is_string($value) && self::fits($name = Tables::btrim($value))) {
                return $name;
            }
        }
        if ($email !== null && self::fits($local = Tables::btrim(explode('@', $email)[0]))) {
            return $local;
        }

        return 'Coilbox user '.substr(str_replace('-', '', $userId), 0, 8);
    }

    private static function fits(string $name): bool
    {
        $length = mb_strlen($name);

        return $length >= self::MIN && $length <= self::MAX;
    }
}
