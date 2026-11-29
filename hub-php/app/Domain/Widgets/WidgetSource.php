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
            return self::refuse('not_https', 'The address must start with https://.');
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
            return self::refuse('not_a_widget', 'That address is a web page, not the widget file. Give the raw address of the widget file, a gist\'s own address or a GitHub file page.');
        }
        if ($reply->truncated) {
            return self::refuse('too_large', 'The file is larger than '.intdiv($max, 1024).' KiB.');
        }
        $body = $reply->body;
        if (! WidgetFile::isText($body)) {
            return self::refuse('not_a_widget', 'The file is not UTF-8 text.');
        }
        if (WidgetFile::getInfoAt($body) === null) {
            return self::refuse('not_a_widget', 'The file has no GetInfo function, so it is not a widget.');
        }
        $named = WidgetFile::updateUrl($body);
        if ($named === null || ! WidgetFile::isHttps($named)) {
            return self::refuse('no_header', $named === null
                ? 'The file has no "-- @updateURL https://..." line.'
                : 'The file\'s first @updateURL line names '.$named.', which is not https.');
        }
        if ($named !== $url) {
            return self::refuse('header_mismatch', 'The file\'s @updateURL line names '.$named.', not this address.') + ['named' => $named];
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

        return match ($fetched->failure) {
            Fetched::NOT_HTTPS => self::refuse('not_https', 'The address redirects to '.$fetched->url.', which is not https.'),
            Fetched::PRIVATE => self::refuse('private_address', ($redirected ? 'The address redirects to '.$fetched->url.', which points' : 'The address points')
                .' at a private, loopback or link local network address.'),
            Fetched::REFUSED => self::refuse('bad_address', ($redirected ? 'The address redirects to one the hub does not fetch.' : 'The hub does not fetch that address.')
                .' It must be https on the usual port, with no user name or password.'),
            Fetched::STATUS => self::refuse('unreachable', 'The address answered HTTP '.$fetched->status.'.'),
            Fetched::REDIRECTS => self::refuse('unreachable', 'The address redirects more than '.SafeFetch::MAX_REDIRECTS.' times.'),
            default => self::refuse('unreachable', 'The address could not be reached.'),
        };
    }

    /** @return array{ok: false, reason: string, message: string} */
    private static function refuse(string $reason, string $message): array
    {
        return ['ok' => false, 'reason' => $reason, 'message' => $message];
    }
}
