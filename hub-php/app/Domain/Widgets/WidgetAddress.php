<?php

namespace App\Domain\Widgets;

/**
 * The web pages that are a widget's address (#725): a gist's own address and a
 * GitHub file page. A listing keeps the page, and the file is read from the
 * page's `/raw` address, which GitHub redirects to the file. This is Coilbox's
 * `widget_page()` in `crates/coilbox-springlua/src/widget.rs`. Keep the two the
 * same.
 */
final class WidgetAddress
{
    /** A gist's own address, with no revision after the id. */
    private const GIST = '~^https://gist\.github\.com/([A-Za-z0-9-]+)/([0-9a-fA-F]+)/?$~D';

    /** A file's page in a repository. A ref may hold slashes, so where it ends and the path starts is left to GitHub. */
    private const FILE = '~^https://github\.com/([^/]+)/([^/]+)/blob/([^/]+(?:/[^/]+)+)$~D';

    /**
     * The address as it is kept and compared, without a query, an anchor or a
     * gist's trailing slash, and the address its file is read from. Null for
     * any other address, raw file addresses included.
     *
     * @return array{address: string, raw: string}|null
     */
    public static function page(string $address): ?array
    {
        $kept = substr($address, 0, strcspn($address, '?#'));
        if (preg_match(self::GIST, $kept, $m) === 1) {
            $gist = 'https://gist.github.com/'.$m[1].'/'.$m[2];

            return ['address' => $gist, 'raw' => $gist.'/raw'];
        }
        if (preg_match(self::FILE, $kept, $m) === 1) {
            return ['address' => $kept, 'raw' => 'https://github.com/'.$m[1].'/'.$m[2].'/raw/'.$m[3]];
        }

        return null;
    }
}
