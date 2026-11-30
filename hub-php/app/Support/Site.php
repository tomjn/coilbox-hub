<?php

namespace App\Support;

/** The hub's own address, `siteUrl()` and `importOrigin()` in `lib/site.ts`. */
final class Site
{
    /** The hub's origin with no trailing slash, from `APP_URL`. */
    public static function url(): string
    {
        return rtrim((string) config('app.url'), '/');
    }

    /** The origin an import link carries. The same as {@see url()} here: there are no preview deployments. */
    public static function importOrigin(): string
    {
        return self::url();
    }

    public static function absolute(string $path): string
    {
        return self::url().'/'.ltrim($path, '/');
    }

    /**
     * True for a link that stays on the hub: a path from the root, or a full
     * http or https address on the hub's own host. False for anything else,
     * such as `//elsewhere`, `/\elsewhere`, which browsers also read as
     * another host, or `javascript:`.
     */
    public static function isOwnLink(string $url): bool
    {
        if (str_starts_with($url, '/')) {
            return ! str_starts_with($url, '//') && ! str_starts_with($url, '/\\');
        }
        $parts = parse_url($url);
        if ($parts === false || ! in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) || isset($parts['user'])) {
            return false;
        }

        return strcasecmp($parts['host'] ?? '', (string) parse_url(self::url(), PHP_URL_HOST)) === 0;
    }
}
