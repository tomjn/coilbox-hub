<?php

namespace App\Domain\Links;

use App\Support\Site;
use Closure;

/**
 * Fetches a URL somebody posted in chat without letting it reach the hub
 * itself or the network the hub runs on. Only `http` and `https` on their
 * default ports. Every address the host resolves to must be public, the
 * connection goes to the address that was checked, and each redirect is
 * checked the same way.
 */
final class SafeFetch
{
    public const MAX_REDIRECTS = 3;

    public function __construct(private readonly Network $network) {}

    /** Names the hub and nothing about the player who posted the link. */
    public static function userAgent(): string
    {
        return 'CoilboxHub/1.0 (+'.Site::url().')';
    }

    /**
     * The final URL and its 2xx reply, or null when the URL is refused, the
     * fetch fails or the redirects run out.
     *
     * @param  (Closure(string): bool)|null  $enough
     * @return array{url: string, reply: Reply}|null
     */
    public function get(string $url, string $accept, int $maxBytes, ?Closure $enough = null): ?array
    {
        $fetched = $this->fetch($url, $accept, $maxBytes, $enough);

        return $fetched->failure === null ? ['url' => (string) $fetched->url, 'reply' => $fetched->reply] : null;
    }

    /**
     * Like {@see get()}, but says why nothing came back. With `$httpsOnly`
     * the URL and every redirect must be `https`. `$headers` go with every
     * request.
     *
     * @param  (Closure(string): bool)|null  $enough
     * @param  array<string, string>  $headers
     */
    public function fetch(string $url, string $accept, int $maxBytes, ?Closure $enough = null, bool $httpsOnly = false, array $headers = []): Fetched
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = $this->check($url, $httpsOnly);
            if (is_string($target)) {
                return Fetched::failed($target, $url);
            }

            $reply = $this->network->get(
                $target['url'],
                $target['host'],
                $target['port'],
                $target['ip'],
                ['User-Agent' => self::userAgent(), 'Accept' => $accept] + $headers,
                $maxBytes,
                $enough,
            );
            if ($reply === null) {
                return Fetched::failed(Fetched::UNREACHABLE, $target['url']);
            }

            if (in_array($reply->status, [301, 302, 303, 307, 308], true)) {
                $next = Urls::resolve($target['url'], (string) $reply->header('location'));
                if ($next === null) {
                    return Fetched::failed(Fetched::REFUSED, $target['url'], $reply->status);
                }
                $url = $next;

                continue;
            }

            return $reply->status >= 200 && $reply->status < 300
                ? new Fetched($target['url'], $reply)
                : Fetched::failed(Fetched::STATUS, $target['url'], $reply->status);
        }

        return Fetched::failed(Fetched::REDIRECTS, $url);
    }

    /**
     * The URL rebuilt from its checked parts, its host, port and the address
     * to connect to. Null when any part is refused.
     *
     * @return array{url: string, host: string, port: int, ip: string}|null
     */
    public function target(string $url, bool $httpsOnly = false): ?array
    {
        $checked = $this->check($url, $httpsOnly);

        return is_array($checked) ? $checked : null;
    }

    /**
     * {@see target()}, or the {@see Fetched} failure that refused it.
     *
     * @return array{url: string, host: string, port: int, ip: string}|string
     */
    private function check(string $url, bool $httpsOnly): array|string
    {
        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return Fetched::REFUSED;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'https' && ($httpsOnly || $scheme !== 'http')) {
            return $httpsOnly ? Fetched::NOT_HTTPS : Fetched::REFUSED;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return Fetched::REFUSED;
        }
        $port = $scheme === 'https' ? 443 : 80;
        if (isset($parts['port']) && $parts['port'] !== $port) {
            return Fetched::REFUSED;
        }

        $host = strtolower(rtrim($parts['host'], '.'));
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $literal = substr($host, 1, -1);
            if (filter_var($literal, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return Fetched::REFUSED;
            }
            $ips = [$literal];
            $urlHost = $host;
        } elseif (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $ips = [$host];
            $urlHost = $host;
        } else {
            if (preg_match('/[^\x21-\x7e]/', $host) === 1) {
                $ascii = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
                if ($ascii === false) {
                    return Fetched::REFUSED;
                }
                $host = strtolower($ascii);
            }
            if (preg_match('/^[a-z0-9_.-]+$/D', $host) !== 1) {
                return Fetched::REFUSED;
            }
            $ips = $this->network->resolve($host);
            $urlHost = $host;
        }

        if ($ips === []) {
            return Fetched::NO_ADDRESS;
        }
        // One private answer refuses the host, so no answer can be picked to reach it.
        foreach ($ips as $ip) {
            if (! Addresses::isPublic($ip)) {
                return Fetched::PRIVATE;
            }
        }
        // IPv4 first, for a server with no IPv6 route.
        usort($ips, fn (string $a, string $b) => str_contains($a, ':') <=> str_contains($b, ':'));

        $rebuilt = $scheme.'://'.$urlHost.($parts['path'] ?? '/');
        if (isset($parts['query'])) {
            $rebuilt .= '?'.$parts['query'];
        }

        return ['url' => $rebuilt, 'host' => trim($urlHost, '[]'), 'port' => $port, 'ip' => $ips[0]];
    }
}
