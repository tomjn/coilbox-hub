<?php

namespace App\Domain\Widgets;

use App\Domain\Container\Container;
use App\Domain\Links\Fetched;
use App\Domain\Links\SafeFetch;
use Carbon\CarbonImmutable;

/**
 * Fetches a widget's source address once and checks the file is a widget that
 * names that address (#711). A gist or GitHub file page is read from its raw
 * address ({@see WidgetAddress}). It writes nothing, so {@see WidgetRefetch}
 * calls it too. The file itself is never kept.
 */
final class WidgetSource
{
    public function __construct(private readonly SafeFetch $fetch) {}

    /**
     * What the file says, or why the hub refuses it. `reason` is one of the
     * codes in `docs/widget-listings.md`. A `header_mismatch` also gives the
     * address the file names, as `named`.
     *
     * With the ETag of a file that passed before, the server may answer that it
     * has not changed. The answer is then `unchanged`, with nothing else read.
     *
     * @return array{ok: true, sha256: string, size: int, etag: ?string, fetched_at: string, details: array{title: ?string, description: ?string, author: ?string, licence: ?string}}|array{ok: true, unchanged: true, fetched_at: string}|array{ok: false, reason: string, message: string, named?: string}
     */
    public function check(string $url, ?string $etag = null): array
    {
        if (! WidgetFile::isHttps($url)) {
            return self::refuse('not_https', WidgetAdd::NOT_HTTPS);
        }
        $max = Container::MAX_CONTAINER_BYTES;
        $from = WidgetAddress::page($url)['raw'] ?? $url;
        $fetched = $this->fetch->fetch($from, 'text/plain, */*', $max, null, true, $etag === null ? [] : ['If-None-Match' => $etag]);
        if ($etag !== null && $fetched->failure === Fetched::STATUS && $fetched->status === 304) {
            return ['ok' => true, 'unchanged' => true, 'fetched_at' => self::now()];
        }
        if ($fetched->failure !== null) {
            return self::failed($fetched, $from);
        }
        $reply = $fetched->reply;
        if (WidgetFile::isWebPage($reply->body)) {
            return self::refuse('not_a_widget', 'That address is a web page, not the widget file. Use the address of the raw file, a gist\'s own address or a GitHub file page.');
        }
        if ($reply->truncated) {
            return self::refuse('too_large', 'The file is larger than '.intdiv($max, 1024).' KiB. Make it smaller and try again.');
        }
        $body = $reply->body;
        if (! WidgetFile::isText($body)) {
            return self::refuse('not_a_widget', 'The file is not UTF-8 text. Save it as UTF-8 text and try again.');
        }
        if (WidgetFile::getInfoAt($body) === null) {
            return self::refuse('not_a_widget', 'The file has no GetInfo function, so it is not a widget. Check you gave the widget file, and that it defines widget:GetInfo().');
        }
        $named = WidgetFile::updateUrl($body);
        if ($named === null || ! WidgetFile::isHttps($named)) {
            return self::refuse('no_header', $named === null
                ? 'The file has no "-- @updateURL https://..." line. Add that line, with the address you gave, and try again.'
                : 'The file\'s first @updateURL line names '.$named.', which is not https. Change it to the https:// address you gave.');
        }
        if ($named !== $url) {
            return self::refuse('header_mismatch', 'The file\'s @updateURL line names '.$named.', but you gave a different address. Make the line and the address the same.') + ['named' => $named];
        }

        return [
            'ok' => true,
            'sha256' => hash('sha256', $body),
            'size' => strlen($body),
            'etag' => $reply->header('etag'),
            'fetched_at' => self::now(),
            'details' => WidgetFile::details($body),
        ];
    }

    private static function now(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
    }

    /** @return array{ok: false, reason: string, message: string} */
    private static function failed(Fetched $fetched, string $url): array
    {
        $redirected = $fetched->url !== $url;
        $unreadable = ' Use an https:// address with no user name, password or port number.';

        return match ($fetched->failure) {
            Fetched::NOT_HTTPS => self::refuse('not_https', 'The address redirects to '.$fetched->url.', which is not https. Give the https:// address the file is served from.'),
            Fetched::PRIVATE => self::refuse('private_address', ($redirected ? 'The address redirects to '.$fetched->url.', which is' : 'The address is')
                .' on a private or local network. The hub cannot read those. Host the file somewhere public, such as a gist or a GitHub repository.'),
            Fetched::REFUSED => self::refuse('bad_address', ($redirected ? 'The address redirects to one the hub cannot read.' : 'The hub cannot read that address.').$unreadable),
            Fetched::STATUS => self::refuse('unreachable', self::statusMessage($fetched->status)),
            Fetched::REDIRECTS => self::refuse('unreachable', 'The address redirects more than '.SafeFetch::MAX_REDIRECTS.' times. Open it in your browser and use the address you end up on.'),
            default => self::refuse('unreachable', 'The hub could not connect to that address. Check it is spelled correctly and the site is online, then try again.'),
        };
    }

    /** What to check for the status the address answered with. */
    private static function statusMessage(?int $status): string
    {
        return match (true) {
            $status === 404, $status === 410 => 'Nothing was found at that address. Check it opens in your browser and that the gist or repository is public.',
            $status === 401, $status === 403 => 'The address would not let the hub read it. Check the gist or repository is public and the file does not need a sign in.',
            $status === 429 => 'The site asked the hub to slow down. Try again in a few minutes.',
            $status !== null && $status >= 500 => 'The site that holds the file had an error (HTTP '.$status.'). Try again later, and check the file opens in your browser.',
            default => 'The address answered HTTP '.$status.', not the file. Check it opens in your browser and shows the widget file.',
        };
    }

    /** @return array{ok: false, reason: string, message: string} */
    private static function refuse(string $reason, string $message): array
    {
        return ['ok' => false, 'reason' => $reason, 'message' => $message];
    }
}
