<?php

namespace App\Domain\Games;

use App\Domain\Account\Caller;
use App\Domain\Moderation\Access;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Whether a signed in account may change a game, `lib/games/editor.ts`. The
 * owner may, and so may a moderator, on any game. The client must be the
 * visitor's own, never the secret key, because it answers whether they
 * moderate. Null for a game that does not exist, which callers treat the
 * same as one the visitor may not change.
 */
final class Editor
{
    /** @return array{id: string}|null */
    public static function editableGame(Caller $client, string $userId, string $shortname): ?array
    {
        $editor = self::editable($client, $userId, $shortname);

        return $editor === null ? null : ['id' => $editor['id']];
    }

    /**
     * As {@see editableGame()}, with whether the visitor may change it as a
     * moderator rather than as its owner. {@see GameWrites} takes this.
     *
     * @return array{id: string, moderator: bool}|null
     */
    public static function editable(Caller $client, string $userId, string $shortname): ?array
    {
        // An error asking whether they moderate still leaves the owner check below.
        $moderator = Access::isModerator($client);
        try {
            $query = DB::table('game')->where('shortname', $shortname);
            if (! $moderator) {
                $query->where('owner_user_id', $userId);
            }
            $id = $query->value('id');
        } catch (QueryException) {
            return null;
        }

        return $id !== null ? ['id' => (string) $id, 'moderator' => $moderator] : null;
    }
}
