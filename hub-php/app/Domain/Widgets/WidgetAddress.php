<?php

namespace App\Domain\Widgets;

use App\Domain\Container\Container;
use App\Domain\Links\SafeFetch;

/**
 * The raw file address behind a gist page or a GitHub file page (#722), which
 * is what people copy from the browser. Only adding a listing uses it. A
 * listing keeps the raw address, so a refetch reads that one.
 */
final class WidgetAddress
{
    /** A gist's page, with or without a revision, file anchor or query. */
    private const GIST_PAGE = '~^https://gist\.github\.com/([A-Za-z0-9-]+)/([0-9a-fA-F]+)(?:/[0-9a-f]{40})?/?(?:[?#].*)?$~Di';

    /** A file's page in a repository, as owner, repository, then ref and path. */
    private const FILE_PAGE = '~^https://github\.com/([A-Za-z0-9-]+)/([A-Za-z0-9_.-]+)/blob/([^/?#]+/[^?#]*[^/?#])/?(?:[?#].*)?$~Di';

    /**
     * The listing holds every file's text. A widget at the size ceiling takes at
     * most six times that as JSON, when every byte is escaped, and the last
     * seventh is room for the rest of the answer.
     */
    private const MAX_LISTING_BYTES = 7 * Container::MAX_CONTAINER_BYTES;

    private const ASK_RAW = 'Give the raw address of the widget file.';

    public function __construct(private readonly SafeFetch $fetch) {}

    /**
     * The address to read the widget from. An address that is not one of these
     * pages comes back as it is.
     *
     * @return array{ok: true, url: string}|array{ok: false, reason: string, message: string}
     */
    public function resolve(string $url): array
    {
        if (preg_match(self::FILE_PAGE, $url, $m) === 1) {
            return ['ok' => true, 'url' => 'https://raw.githubusercontent.com/'.$m[1].'/'.$m[2].'/'.$m[3]];
        }
        if (preg_match(self::GIST_PAGE, $url, $m) === 1) {
            return $this->gist($m[1], $m[2]);
        }

        return ['ok' => true, 'url' => $url];
    }

    /**
     * The gist's widget file, at the address with no commit in it, which is the
     * one an `@updateURL` line names to always get the latest version.
     *
     * @return array{ok: true, url: string}|array{ok: false, reason: string, message: string}
     */
    private function gist(string $user, string $id): array
    {
        $fetched = $this->fetch->fetch('https://api.github.com/gists/'.$id, 'application/vnd.github+json', self::MAX_LISTING_BYTES, null, true);
        if ($fetched->failure !== null) {
            return self::refuse('unreachable', match ($fetched->status) {
                404 => 'GitHub has no gist at that address (HTTP 404).',
                403, 429 => 'GitHub would not list the gist\'s files (HTTP '.$fetched->status.'). It may be limiting how often the hub asks. Try again later, or give the raw address of the widget file.',
                null => 'The hub could not reach GitHub to list the gist\'s files. Try again later, or give the raw address of the widget file.',
                default => 'The hub could not list the gist\'s files on GitHub (HTTP '.$fetched->status.'). Try again later, or give the raw address of the widget file.',
            });
        }
        if ($fetched->reply->truncated) {
            return self::refuse('too_large', 'The gist is too large for the hub to list its files. '.self::ASK_RAW);
        }
        $gist = json_decode($fetched->reply->body, true);
        $files = is_array($gist) && is_array($gist['files'] ?? null) ? array_filter($gist['files'], fn ($f) => is_array($f) && is_string($f['filename'] ?? null)) : [];
        if ($files === []) {
            return self::refuse('unreachable', 'GitHub did not answer with a list of the gist\'s files. '.self::ASK_RAW);
        }
        // GitHub's own spelling of the owner, which is the one in the raw address.
        $owner = $gist['owner']['login'] ?? null;
        $base = 'https://gist.githubusercontent.com/'.(is_string($owner) ? $owner : $user).'/'.$id.'/raw/';
        $raw = fn (array $file) => $base.rawurlencode($file['filename']);
        if (count($files) === 1) {
            return ['ok' => true, 'url' => $raw(reset($files))];
        }
        $own = array_values(array_filter($files, fn (array $f) => str_ends_with(strtolower($f['filename']), '.lua')
            && is_string($f['content'] ?? null) && WidgetFile::updateUrl($f['content']) === $raw($f)));
        if (count($own) !== 1) {
            return self::refuse('bad_address', 'The gist holds more than one file, and the hub needs exactly one .lua file whose @updateURL line names its own raw address. Give the raw address of the widget file instead.');
        }

        return ['ok' => true, 'url' => $raw($own[0])];
    }

    /** @return array{ok: false, reason: string, message: string} */
    private static function refuse(string $reason, string $message): array
    {
        return ['ok' => false, 'reason' => $reason, 'message' => $message];
    }
}
