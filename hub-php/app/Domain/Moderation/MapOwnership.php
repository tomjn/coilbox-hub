<?php

namespace App\Domain\Moderation;

use App\Data\Client;
use App\Data\Tables;
use App\Data\Values;
use App\Domain\Account\Capabilities;
use App\Domain\Profile\Author;
use App\Support\HubCache;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Requests to own a map or every map by an author, in `map_ownership_request`,
 * and who owns an author, in `author_owner`. They moved off the data client in
 * #1011, so the rules Postgres held are here:
 *
 * - A signed in account asks only for itself, and only one open request per
 *   map and per author at a time.
 * - Signed out visitors read no requests, an account reads its own, and a
 *   moderator reads them all.
 * - Only a moderator decides, changing the state and who decided when.
 *
 * Only the hub's own code reads `author_owner`, and only an approval writes it.
 */
final class MapOwnership
{
    /**
     * Ask to own a map or every map by an author. Exactly one of `$mapId` and
     * `$authorKey` is given. `sent`, `already` when this account already has
     * an open request for it, or `notSaved`, which is also the answer for a
     * session that is not `$userId`'s own.
     */
    public static function ask(?Client $session, string $userId, ?string $mapId, ?string $authorKey, ?string $note): string
    {
        if ($session?->role() !== 'authenticated' || $session->knownUserId() !== $userId) {
            return 'notSaved';
        }
        $row = [
            'map_id' => $mapId,
            'author_key' => $authorKey,
            'requested_by' => $userId,
            // The column's default in Postgres was `current_author_name()`.
            'requested_by_name' => Author::currentName($userId),
            'note' => $note,
            'state' => 'open',
        ];
        if (! self::keepsTheChecks($row)) {
            return 'notSaved';
        }
        try {
            return DB::transaction(function () use ($row, $userId, $mapId, $authorKey) {
                // One open request per person per map and per author. MariaDB has no partial unique index,
                // so the asker's account row is locked and two requests from one account wait in turn.
                DB::table('auth_user')->where('id', $userId)->lockForUpdate()->value('id');
                $open = DB::table('map_ownership_request')->where('requested_by', $userId)->where('state', 'open');
                $mapId !== null ? $open->where('map_id', $mapId) : $open->where('author_key', $authorKey);
                if ($open->exists()) {
                    return 'already';
                }
                DB::table('map_ownership_request')->insert($row + ['created_at' => Values::now()]);

                return 'sent';
            });
        } catch (QueryException $e) {
            Log::error('askMapOwnership: the request was not saved', ['error' => $e->getMessage()]);

            return 'notSaved';
        }
    }

    /**
     * The table's checks from Postgres: a map or an author but not both, the
     * trimmed lengths and a note of at most 2000 characters.
     *
     * @param  array<string, string|null>  $row
     */
    private static function keepsTheChecks(array $row): bool
    {
        $trimmed = fn (?string $value) => $value === null || (($length = mb_strlen(Tables::btrim($value))) >= 1 && $length <= 256);

        return ($row['map_id'] === null) !== ($row['author_key'] === null)
            && $trimmed($row['author_key']) && $trimmed($row['requested_by_name'])
            && ($row['note'] === null || mb_strlen($row['note']) <= 2000);
    }

    /**
     * The requests this visitor may read, as `r`: none signed out, their own
     * signed in, and every one for a moderator.
     */
    public static function requests(?Client $viewer): Builder
    {
        $query = DB::table('map_ownership_request as r');
        $userId = $viewer?->role() === 'authenticated' ? $viewer->knownUserId() : null;
        if ($userId === null) {
            return $query->whereRaw('1 = 0');
        }

        return Capabilities::isModerator($viewer) ? $query : $query->where('r.requested_by', $userId);
    }

    /**
     * Who owns each of these author keys, key => account id. Keys nobody owns
     * are left out.
     *
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    public static function authorOwners(array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        return array_map('strval', DB::table('author_owner')->whereIn('key', $keys)->pluck('user_id', 'key')->all());
    }

    /**
     * Approving moves ownership with the state. An author request makes the
     * requester that author's only owner, replacing any owner there was.
     * Silent, as games are, except that this returns false when the request was
     * approved and ownership still did not move. A session that may not
     * moderate changes nothing.
     */
    public static function decideRequest(?Client $session, string $userId, string $id, bool $approve): bool
    {
        if ($id === '' || ! ctype_digit($id) || ! Capabilities::isModerator($session)) {
            return true;
        }
        try {
            $request = DB::table('map_ownership_request as r')->leftJoin('map as m', 'm.id', '=', 'r.map_id')
                ->where('r.id', (int) $id)->first(['r.map_id', 'r.author_key', 'r.state', 'r.requested_by', 'm.slug']);
            if ($request === null || $request->state !== 'open') {
                return true;
            }
            // Only while it is open, so a second moderator deciding at the same moment changes nothing.
            $decided = DB::table('map_ownership_request')->where('id', (int) $id)->where('state', 'open')->update([
                'state' => $approve ? 'approved' : 'declined',
                'decided_by' => $userId,
                'decided_at' => Values::now(),
            ]);
        } catch (QueryException) {
            return true;
        }
        if ($decided === 0 || ! $approve) {
            return true;
        }
        try {
            if ($request->map_id !== null) {
                DB::table('map')->where('id', $request->map_id)->update(['owner_user_id' => $request->requested_by, 'updated_at' => Values::now()]);
                HubCache::invalidate([HubCache::map((string) ($request->slug ?? ''))]);
            } else {
                DB::table('author_owner')->upsert(
                    [['key' => $request->author_key, 'user_id' => $request->requested_by, 'created_at' => Values::now()]],
                    ['key'], ['user_id', 'created_at'],
                );
                // The author's maps are not known here, and every page credited to them caches who owns them.
                HubCache::invalidate([HubCache::MAPS]);
            }
        } catch (QueryException $e) {
            Log::error("decideMapOwnership: request {$id} was approved but ownership did not move", ['error' => $e->getMessage()]);

            return false;
        }

        return true;
    }
}
