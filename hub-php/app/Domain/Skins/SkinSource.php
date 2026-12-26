<?php

namespace App\Domain\Skins;

use App\Domain\Container\Container;
use App\Domain\Links\Fetched;
use App\Domain\Links\SafeFetch;
use App\Domain\Widgets\WidgetAdd;
use App\Support\Text;
use Carbon\CarbonImmutable;
use stdClass;

/**
 * Fetches the `skin.json` of a repo's latest release once and reads it (#974).
 * It writes nothing, so a refetch can call it too. It asks `github.com` for the
 * release file and never calls the GitHub API.
 */
final class SkinSource
{
    /** `skin.json` keys, by the listing field each fills. */
    private const FIELDS = ['title' => 'name', 'description' => 'description', 'author' => 'author', 'licence' => 'licence'];

    public function __construct(private readonly SafeFetch $fetch) {}

    public static function url(string $repo): string
    {
        return 'https://github.com/'.$repo.'/releases/latest/download/skin.json';
    }

    /**
     * What `skin.json` says, or why the hub refuses it. `reason` is one of the
     * codes in `docs/skin-listings.md`.
     *
     * With the ETag of a file that passed before, GitHub may answer that it has
     * not changed. The answer is then `unchanged`, with nothing else read.
     *
     * @return array{ok: true, unchanged: true, fetched_at: string}|array{ok: true, sha256: string, size: int, etag: ?string, fetched_at: string, details: array{title: string, description: ?string, author: ?string, licence: ?string}}|array{ok: false, reason: string, message: string}
     */
    public function check(string $repo, ?string $etag = null): array
    {
        $max = Container::MAX_CONTAINER_BYTES;
        $fetched = $this->fetch->fetch(self::url($repo), 'application/json, */*', $max, null, true, $etag === null ? [] : ['If-None-Match' => $etag]);
        if ($etag !== null && $fetched->failure === Fetched::STATUS && $fetched->status === 304) {
            return ['ok' => true, 'unchanged' => true, 'fetched_at' => self::now()];
        }
        if ($fetched->failure !== null) {
            return self::refuse('unreachable', $fetched->failure === Fetched::STATUS && $fetched->status === 404
                ? 'There is no skin.json to read. Check the repo is public, has a release that is not a draft or a pre-release, and that the release has a file called skin.json.'
                : 'The hub could not read skin.json from GitHub. Try again in a few minutes.');
        }
        $reply = $fetched->reply;
        if ($reply->truncated) {
            return self::refuse('too_large', 'skin.json is larger than '.intdiv($max, 1024).' KiB. Make it smaller and publish a new release.');
        }
        $json = json_decode($reply->body);
        if (! $json instanceof stdClass) {
            return self::refuse('not_a_skin', 'skin.json is not a JSON object.');
        }
        if (($json->version ?? null) !== 1) {
            return self::refuse('not_a_skin', 'skin.json needs "version": 1.');
        }
        $details = [];
        foreach (self::FIELDS as $field => $key) {
            $value = $json->{$key} ?? null;
            $value = is_string($value) ? trim(Text::unixLines($value)) : '';
            if (mb_strlen($value) > WidgetAdd::MAX[$field]) {
                return self::refuse('invalid', 'The "'.$key.'" in skin.json may be at most '.WidgetAdd::MAX[$field].' characters.');
            }
            $details[$field] = $value === '' ? null : $value;
        }
        if ($details['title'] === null) {
            return self::refuse('not_a_skin', 'skin.json needs a "name".');
        }

        return [
            'ok' => true,
            'sha256' => hash('sha256', $reply->body),
            'size' => strlen($reply->body),
            'etag' => $reply->header('etag'),
            'fetched_at' => self::now(),
            'details' => $details,
        ];
    }

    private static function now(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
    }

    /** @return array{ok: false, reason: string, message: string} */
    private static function refuse(string $reason, string $message): array
    {
        return ['ok' => false, 'reason' => $reason, 'message' => $message];
    }
}
