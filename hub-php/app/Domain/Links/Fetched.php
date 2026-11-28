<?php

namespace App\Domain\Links;

/**
 * What {@see SafeFetch::fetch()} got: the final URL and its 2xx reply, or why
 * there is none. `url` is the address the failure happened at, which after a
 * redirect is not the one asked for.
 */
final readonly class Fetched
{
    /** The address is not one the hub fetches: a bad URL, another scheme or port, or a user name in it. */
    public const REFUSED = 'refused';

    /** The address, or a redirect, is not `https` when only `https` was allowed. */
    public const NOT_HTTPS = 'not_https';

    /** The host resolves to a private, loopback, link local or other address that is not public. */
    public const PRIVATE = 'private';

    /** The host has no DNS answer. */
    public const NO_ADDRESS = 'no_address';

    /** The connection failed or timed out. */
    public const UNREACHABLE = 'unreachable';

    /** The server answered with a status that is not 2xx or a redirect. */
    public const STATUS = 'status';

    /** More than {@see SafeFetch::MAX_REDIRECTS} redirects. */
    public const REDIRECTS = 'redirects';

    public function __construct(
        public ?string $url,
        public ?Reply $reply,
        public ?string $failure = null,
        public ?int $status = null,
    ) {}

    public static function failed(string $failure, string $url, ?int $status = null): self
    {
        return new self($url, null, $failure, $status);
    }
}
