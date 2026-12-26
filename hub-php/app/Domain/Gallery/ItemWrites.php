<?php

namespace App\Domain\Gallery;

use App\Domain\Account\Caller;
use App\Domain\Account\Capabilities;
use App\Domain\Account\NotAllowed;
use App\Support\Dates;
use App\Support\Text;
use App\Support\Values;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Every write to `item` (#991), and the rules on it:
 *
 * - A signed in account publishes items as itself, at most
 *   {@see PUBLISH_PER_HOUR} an hour.
 * - Only the author or a moderator changes an item, and only its title,
 *   description, tags and whether it is withdrawn ({@see COLUMNS}). Each
 *   change checks who may make it again in its own statement.
 * - Only a moderator features an item, and only a live one.
 * - Titles, descriptions, kinds and containers pass the checks in
 *   {@see refusal()}, which MariaDB also holds as check constraints.
 */
final class ItemWrites
{
    /** `enforce_publish_rate_limit`: items one account may publish in an hour. */
    public const PUBLISH_PER_HOUR = 20;

    /** The columns an author or a moderator may change. */
    public const COLUMNS = ['title', 'description', 'tags', 'deleted_at'];

    /** `item_kind_check`. */
    public const KINDS = ['preset', 'challenge', 'setup-pack', 'scenario', 'blueprint', 'mod-project', 'module'];

    public const TOO_MANY = 'Too many published in the last hour. Try again later.';

    /** The rate limiter's key for an account's publishes. */
    public static function publishKey(string $authorId): string
    {
        return 'publish-item|'.$authorId;
    }

    /**
     * Stores a new item by `$authorId` and answers its summary row.
     * `$item` holds the columns {@see Publisher} worked out.
     *
     * @param  array{kind: string, kind_version: int|float, title: string, description: string, game_name: ?string, game_key: ?string, map_name: ?string, tags: list<string>, container: mixed}  $item
     * @return array<string, mixed>
     *
     * @throws TooManyPublished past the hour's limit
     * @throws ItemRefused when a check refuses the item
     */
    public static function publish(string $authorId, array $item): array
    {
        $key = self::publishKey($authorId);
        if (RateLimiter::tooManyAttempts($key, self::PUBLISH_PER_HOUR)) {
            throw new TooManyPublished(self::TOO_MANY);
        }
        $item['description'] = Text::unixLines((string) $item['description']);
        $refused = self::refusal($item) ?? ItemContainer::violation($item['kind'], $item['container']);
        if ($refused !== null) {
            throw new ItemRefused($refused);
        }
        $id = (string) Str::uuid();
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        DB::table('item')->insert([
            'id' => $id,
            'kind' => $item['kind'],
            'kind_version' => (int) $item['kind_version'],
            'title' => $item['title'],
            'description' => $item['description'],
            'game_name' => $item['game_name'],
            'map_name' => $item['map_name'],
            'tags' => Values::json($item['tags']),
            'container' => Values::json($item['container']),
            'author_id' => $authorId,
            // What `public.current_author_name()` gave as the default.
            'author_name' => DB::table('profile')->where('user_id', $authorId)->value('display_name') ?? 'Unknown',
            'created_at' => $now,
            'updated_at' => $now,
            'mode' => ItemContainer::mode($item['container']),
            'game_key' => $item['game_key'],
            'import_count' => 0,
        ]);
        RateLimiter::hit($key, 3600);

        return Items::summaries(DB::table('item')->where('item.id', $id))[0];
    }

    /**
     * Changes an item the visitor may change, where it also matches `$where`.
     * Answers the row's `id` and `deleted_at` after the change, or null when
     * no row changed: the item is gone, it no longer matches, or the visitor
     * is neither its author nor a moderator.
     *
     * @param  array<string, mixed>  $values  only {@see COLUMNS}, times as `Y-m-d H:i:s.u` or ISO
     * @param  array<string, string|null>  $where  time column => the time it must hold, null for none
     * @return array{id: string, deleted_at: CarbonImmutable|null}|null
     *
     * @throws ItemRefused when a check refuses the change
     */
    public static function update(string $itemId, string $userId, bool $moderator, array $values, array $where = []): ?array
    {
        $refused = array_diff(array_keys($values), self::COLUMNS);
        if ($refused !== []) {
            throw new InvalidArgumentException('An author may not change item.'.implode(', ', $refused).'.');
        }
        if (array_key_exists('description', $values)) {
            $values['description'] = Text::unixLines((string) $values['description']);
        }
        if (($name = self::refusal($values)) !== null) {
            throw new ItemRefused($name);
        }
        if (array_key_exists('tags', $values)) {
            $values['tags'] = Values::json($values['tags']);
        }
        if (array_key_exists('deleted_at', $values) && $values['deleted_at'] !== null) {
            $values['deleted_at'] = Carbon::parse((string) $values['deleted_at'])->utc()->format('Y-m-d H:i:s.u');
        }
        $values['updated_at'] = now('UTC')->format('Y-m-d H:i:s.u');

        return DB::transaction(function () use ($itemId, $userId, $moderator, $values, $where) {
            $query = DB::table('item')->where('id', $itemId);
            if (! $moderator) {
                $query->where('author_id', $userId);
            }
            foreach ($where as $column => $value) {
                $value === null ? $query->whereNull($column) : $query->where($column, Carbon::parse((string) $value)->utc()->format('Y-m-d H:i:s.u'));
            }
            if ($query->lockForUpdate()->doesntExist()) {
                return null;
            }
            DB::table('item')->where('id', $itemId)->update($values);
            $row = DB::table('item')->where('id', $itemId)->first(['id', 'deleted_at']);

            return ['id' => (string) $row->id, 'deleted_at' => Dates::stored($row->deleted_at)];
        });
    }

    /**
     * `set_item_featured`: a moderator puts a live item at the top of the
     * gallery, or takes any item off it. True when a row changed.
     *
     * @throws NotAllowed unless the session may moderate now
     */
    public static function feature(string $itemId, ?Caller $session, bool $featured): bool
    {
        $userId = $session?->userId();
        if ($userId === null || ! Capabilities::isModerator($session)) {
            throw new NotAllowed('Featuring a gallery item needs can_moderate.');
        }
        $query = DB::table('item')->where('id', strtolower($itemId));
        if ($featured) {
            $query->whereNull('deleted_at');
        }
        $now = now('UTC')->format('Y-m-d H:i:s.u');

        return $query->update([
            'featured_at' => $featured ? $now : null,
            'featured_by' => $featured ? $userId : null,
            'updated_at' => $now,
        ]) > 0;
    }

    /**
     * The check a new or changed item breaks, by its check name, or null.
     * Only the columns given are checked.
     *
     * @param  array<string, mixed>  $item
     */
    public static function refusal(array $item): ?string
    {
        if (array_key_exists('kind', $item) && ! in_array($item['kind'], self::KINDS, true)) {
            return 'item_kind_check';
        }
        if (array_key_exists('kind_version', $item) && (int) $item['kind_version'] <= 0) {
            return 'item_kind_version_check';
        }
        if (array_key_exists('title', $item)) {
            $length = mb_strlen(trim((string) $item['title'], ' '));
            if ($length < 1 || $length > 120) {
                return 'item_title_check';
            }
        }
        if (array_key_exists('description', $item) && mb_strlen((string) $item['description']) > 2000) {
            return 'item_description_check';
        }

        return null;
    }
}
