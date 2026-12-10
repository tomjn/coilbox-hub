<?php

namespace App\Support;

use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * The PHP side of the Next app's `"use cache"` loaders and `lib/cache/tags.ts`.
 *
 * A loader caches what it read under a key and the tags it depends on. A write
 * calls {@see invalidate()} with the tags it touched. Each tag has a version
 * number, and the version of every tag is part of the cache key, so bumping a
 * tag makes every entry that named it unreachable. That works on any cache
 * store, including the file store, which has no tag support of its own.
 *
 * Tag names match `lib/cache/tags.ts`: `items`, `item:<id>`, `maps`,
 * `map:<slug>`, `games`, `unit:<shortname>/<unit>`, `assets`. The hub's own are
 * `downloads`, for game entries that carry download lists, `widget:<id>` and
 * `skin:<id>`.
 */
final class HubCache
{
    /** The Next app's `cacheLife("hours")`. */
    public const HOURS = 3600;

    /** The Next app's `cacheLife("weeks")`. */
    public const WEEKS = 604800;

    /**
     * How long a map listing that counts downloads or replays is served as it
     * is. Neither invalidates it. With {@see DOWNLOAD_COUNTS_STALE} it adds up
     * to the 10 minutes these listings could be out of date before #996.
     */
    public const DOWNLOAD_COUNTS_FRESH = 300;

    /** How much longer such a listing is served while the hub rebuilds it after the response. */
    public const DOWNLOAD_COUNTS_STALE = 300;

    public const ITEMS = 'items';

    public const MAPS = 'maps';

    public const GAMES = 'games';

    public const ASSETS = 'assets';

    /**
     * Game entries holding download lists, which mirror copies join. A mirror
     * change clears these rather than every game entry, so unit pages, which
     * list no downloads, stay cached (#590).
     */
    public const DOWNLOADS = 'downloads';

    public static function item(string $id): string
    {
        return 'item:'.$id;
    }

    public static function map(string $slug): string
    {
        return 'map:'.$slug;
    }

    public static function widget(string $id): string
    {
        return 'widget:'.$id;
    }

    public static function skin(string $id): string
    {
        return 'skin:'.$id;
    }

    public static function unit(string $shortname, string $unit): string
    {
        return 'unit:'.$shortname.'/'.$unit;
    }

    /**
     * @template T
     *
     * @param  list<string>  $tags
     * @param  Closure(): T  $load
     * @return T
     */
    public static function remember(string $key, array $tags, int $seconds, Closure $load): mixed
    {
        // Wrapped so a loader that legitimately returns null is cached too.
        $hit = true;
        $entry = Cache::remember(self::versionedKey($key, $tags), $seconds, function () use ($load, &$hit) {
            $hit = false;

            return ['value' => $load()];
        });
        app(RequestTiming::class)->cache($hit);

        return $entry['value'];
    }

    /**
     * As {@see remember()}, but an entry older than `$fresh` seconds is still
     * served for `$stale` seconds more, while `Cache::flexible` rebuilds it
     * after the response. A stale read counts as a hit. Invalidating a tag
     * changes the key, so an invalidated entry is rebuilt before it is served.
     *
     * @template T
     *
     * @param  list<string>  $tags
     * @param  Closure(): T  $load
     * @return T
     */
    public static function flexible(string $key, array $tags, int $fresh, int $stale, Closure $load): mixed
    {
        $hit = true;
        // The rebuild lock lasts the stale period. Memcached keeps a lock with no time on it forever, so a rebuild that died holding one would stop every later rebuild.
        $entry = Cache::flexible(self::versionedKey($key, $tags), [$fresh, $fresh + $stale], function () use ($load, &$hit) {
            $hit = false;

            return ['value' => $load()];
        }, ['seconds' => $stale]);
        app(RequestTiming::class)->cache($hit);

        return $entry['value'];
    }

    /** @param list<string> $tags */
    public static function invalidate(array $tags): void
    {
        foreach (array_unique($tags) as $tag) {
            Cache::forever(self::tagKey($tag), self::newVersion());
        }
    }

    /** @param list<string> $tags */
    private static function versionedKey(string $key, array $tags): string
    {
        $versions = [];
        foreach ($tags as $tag) {
            $versions[] = $tag.'='.self::version($tag);
        }

        return 'hub:'.sha1($key.'|'.implode('|', $versions));
    }

    /**
     * A random version, never a counter. Memcached may evict a version key at
     * any time, and a counter would restart at a number older entries were
     * stored under, bringing stale pages back. A fresh random version for a
     * missing key matches nothing already stored.
     */
    private static function version(string $tag): string
    {
        $version = Cache::get(self::tagKey($tag));
        if (! is_string($version)) {
            $version = self::newVersion();
            Cache::forever(self::tagKey($tag), $version);
        }

        return $version;
    }

    private static function newVersion(): string
    {
        return bin2hex(random_bytes(8));
    }

    private static function tagKey(string $tag): string
    {
        return 'hub-tag:'.sha1($tag);
    }
}
