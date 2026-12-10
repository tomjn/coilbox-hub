<?php

namespace App\Domain\Maps;

use Illuminate\Support\Facades\DB;

/**
 * Who may edit a map's download sources (#994, the Postgres function
 * `can_edit_map`): a moderator, the map's owner, or the owner of a person it
 * credits. Nobody signed in may edit none.
 */
final class MapEditors
{
    public static function canEdit(?string $userId, bool $moderator, string $mapId): bool
    {
        $editable = self::editableMapIds($userId, $moderator);

        return $editable === null || in_array($mapId, $editable, true);
    }

    /**
     * The maps an account may edit, or null for every map.
     *
     * @return list<string>|null
     */
    public static function editableMapIds(?string $userId, bool $moderator): ?array
    {
        if ($userId === null) {
            return [];
        }
        if ($moderator) {
            return null;
        }
        $ids = DB::table('map')->where('owner_user_id', $userId)->pluck('id')->all();
        $owned = array_map('strval', DB::table('author_owner')->where('user_id', $userId)->pluck('key')->all());
        if ($owned !== []) {
            // The people owned, and every credit key that is filed under one of them.
            $aliases = AuthorNames::aliases($owned);
            $people = array_values(array_unique(array_map(fn (string $key) => Authors::resolve($key, $aliases), $owned)));
            $keys = array_values(array_unique([
                ...$people,
                ...array_map('strval', DB::table('author_alias')->whereIn('to_key', $people)->pluck('from_key')->all()),
            ]));
            $aliases = AuthorNames::aliases($keys);
            $wanted = array_flip($people);
            foreach (DB::table('map_author')->whereIn('key', $keys)->get(['map_id', 'key']) as $author) {
                if (isset($wanted[Authors::resolve((string) $author->key, $aliases)])) {
                    $ids[] = $author->map_id;
                }
            }
        }

        return array_values(array_unique(array_map('strval', $ids)));
    }
}
