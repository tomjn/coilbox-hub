<?php

namespace App\Domain\Seo;

/**
 * Tells a crawler from a person by its user agent, so a crawler's download
 * is not counted (#965).
 *
 * The names are the user agent tokens the search engines, link preview
 * fetchers and AI crawlers publish for their bots, plus every name in
 * `Robots::BLOCKED_CRAWLERS`. Most bots also say "bot", "crawl" or "spider"
 * in their user agent, which catches the many smaller ones. "bot" must end a
 * word, so a phone such as `CUBOT_X30` is not taken for one.
 *
 * A request with no user agent is not a crawler here, because Coilbox and
 * download tools may send none.
 */
final class Crawlers
{
    public const NAMES = [
        'Googlebot',
        'Google-InspectionTool',
        'GoogleOther',
        'Storebot-Google',
        'AdsBot-Google',
        'Mediapartners-Google',
        'bingbot',
        'BingPreview',
        'Slurp',
        'DuckDuckBot',
        'Baiduspider',
        'YandexBot',
        'Applebot',
        'PetalBot',
        'SeznamBot',
        'AhrefsBot',
        'SemrushBot',
        'MJ12bot',
        'DotBot',
        'facebookexternalhit',
        'Twitterbot',
        'Discordbot',
        'Slackbot',
        'TelegramBot',
        'WhatsApp',
        'LinkedInBot',
        'OAI-SearchBot',
        'ChatGPT-User',
        'Claude-User',
        'Claude-SearchBot',
        'Perplexity-User',
        'Google-Extended',
    ];

    /** The generic words a bot's user agent usually holds. */
    private const WORDS = '[a-z]bot\b|crawl|spider';

    public static function is(?string $userAgent): bool
    {
        if ($userAgent === null || $userAgent === '') {
            return false;
        }
        $names = array_map(fn (string $name) => preg_quote($name, '/'), [...self::NAMES, ...Robots::BLOCKED_CRAWLERS]);

        return preg_match('/'.implode('|', $names).'|'.self::WORDS.'/i', $userAgent) === 1;
    }
}
