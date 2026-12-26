<?php

namespace App\Domain\Og;

use App\Domain\Account\Caller;
use App\Domain\Assets\Bucket;
use App\Domain\Assets\StagedGameArt;
use App\Domain\Gallery\ItemPage;
use App\Domain\Gallery\Labels as GalleryLabels;
use App\Domain\Games\Cached as GamesCached;
use App\Domain\Games\GameArt;
use App\Domain\Games\Labels as GameLabels;
use App\Domain\Maps\Labels as MapLabels;
use App\Domain\Maps\MapPage;
use App\Domain\Skins\Skins;
use App\Domain\Widgets\Widgets;
use App\Support\HubCache;
use App\Support\Site;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * The link preview for each page. Each card is drawn once and its PNG held under the
 * tags of what it shows, so an edit clears the card with the page.
 *
 * Each reads through the loader its page uses, so a withdrawn item, a map the
 * hub may not publish or a hidden game gets the generic card rather than
 * advertising what the site does not show.
 */
final class Cards
{
    /** Logo types GD can draw. */
    private const LOGO_TYPES = ['image/png', 'image/apng', 'image/jpeg', 'image/gif', 'image/webp'];

    /**
     * The card a page links to, by its path. Every page under an item, a map,
     * a game, a widget or a skin uses that card and every other page uses the
     * hub's own.
     */
    public static function urlFor(string $path): string
    {
        $path = trim($path, '/');
        if (preg_match('#^(item|map|games|widget|skin)/([^/]+)#', $path, $match)) {
            return Site::absolute($match[1].'/'.$match[2].'/opengraph-image');
        }

        return Site::absolute('opengraph-image');
    }

    public static function home(): string
    {
        return HubCache::remember('og:home', [], HubCache::WEEKS, fn () => Card::home());
    }

    public static function item(string $id): string
    {
        return HubCache::remember('og:item:'.$id, [HubCache::ITEMS, HubCache::item($id)], HubCache::HOURS, function () use ($id) {
            $item = ItemPage::public($id)['item'] ?? null;
            if ($item === null) {
                return Card::standard('', 'Coilbox Hub', '', 'Coilbox Hub');
            }
            $facts = implode('  ·  ', array_filter([$item['game_name'] ?? null, $item['map_name'] ?? null]));
            $credit = ($item['author_name'] ?? null) ? 'by '.$item['author_name'] : 'Coilbox Hub';

            return Card::standard(GalleryLabels::item($item['kind'], $item['mode'] ?? null), (string) $item['title'], $facts, $credit);
        });
    }

    public static function map(string $slug): string
    {
        return HubCache::remember('og:map-card:'.$slug, [HubCache::MAPS, HubCache::map($slug), HubCache::ASSETS], HubCache::WEEKS, function () use ($slug) {
            $page = MapPage::cached($slug);
            if ($page === null) {
                return Card::standard('Map', 'Coilbox Hub', '', 'Coilbox Hub');
            }
            $facts = $page['facts'];
            $measures = implode('  ·  ', array_filter([
                MapLabels::size($facts['width_elmos'], $facts['height_elmos']),
                MapLabels::players(count($facts['points']['start'] ?? [])),
            ]));
            $credit = implode(', ', array_map(fn ($author) => $author['name'], $facts['authors'] ?? []));

            $picture = self::minimap($page['picture'] ?? null);
            $minimap = $picture !== null && $facts['height_elmos'] > 0
                ? ['bytes' => $picture, 'ratio' => $facts['width_elmos'] / $facts['height_elmos']]
                : null;

            return Card::standard('Map', MapLabels::title($facts['display_name'] ?? null, $page['mapName'], $page['mapVersion'] ?? null), $measures, $credit !== '' ? 'by '.$credit : 'Coilbox Hub', null, $minimap);
        });
    }

    /** A server error may pass, so a card drawn without that picture is not kept. */
    private static function fetch(string $url): Response
    {
        $response = Http::timeout(10)->get($url);
        if ($response->serverError()) {
            HubCache::doNotKeep();
        }

        return $response;
    }

    /**
     * The map page's minimap bytes, or null to draw the card without one. The
     * drawn placeholder is not a picture of the map, so it is left off. A
     * minimap still in the staging bucket is read from there, as a logo is.
     *
     * @param  array<string, mixed>|null  $picture
     */
    private static function minimap(?array $picture): ?string
    {
        if ($picture === null || ($picture['from'] ?? null) === 'placeholder' || ! is_string($picture['url'] ?? null)) {
            return null;
        }
        $url = $picture['url'];
        try {
            $staged = Bucket::tierUrl('');
            if ($picture['from'] === 'bucket' && str_starts_with($url, $staged)) {
                $art = Bucket::fetchApprovedStagedPicture(Caller::server(), substr($url, strlen($staged)));
                if (isset($art['bytes'])) {
                    return $art['bytes'];
                }
                if (! isset($art['promoted'])) {
                    return null;
                }
                $url = $art['promoted'];
            }
            $response = self::fetch($url);

            return $response->ok() ? $response->body() : null;
        } catch (Throwable) {
            HubCache::doNotKeep();

            return null;
        }
    }

    /**
     * Null when no listed widget has the id, as its page then answers 404. That
     * is asked before the cache, because nothing clears it on a takedown.
     */
    public static function widget(string $id): ?string
    {
        if (Widgets::find($id) === null) {
            return null;
        }

        return HubCache::remember('og:widget:'.$id, [HubCache::widget($id), HubCache::GAMES], HubCache::WEEKS, function () use ($id) {
            $widget = Widgets::find($id);
            if ($widget === null) {
                return null;
            }
            $games = implode('  ·  ', array_column($widget['games'], 'name'));

            return Card::standard('Widget', $widget['title'], $games, 'by '.$widget['author'], null, self::listingImage($widget, Widgets::image(...)));
        });
    }

    /**
     * The listing's image at its own proportions, so the card shows all of it,
     * or null to draw the card without one.
     *
     * @param  array<string, mixed>  $listing  A widget or a skin, from its `find()`.
     * @param  callable(string, string): ?array{bytes: string, mime: string}  $read  Its `image()`.
     * @return array{bytes: string, ratio: float}|null
     */
    private static function listingImage(array $listing, callable $read): ?array
    {
        $image = $listing['image_url'] === null ? null : $read($listing['id'], basename($listing['image_url']));
        $size = $image === null ? false : @getimagesizefromstring($image['bytes']);

        return $size === false || $size[1] === 0 ? null : ['bytes' => $image['bytes'], 'ratio' => $size[0] / $size[1]];
    }

    /** Null when no listed skin has the id. Asked before the cache, as {@see widget()} does. */
    public static function skin(string $id): ?string
    {
        if (Skins::find($id) === null) {
            return null;
        }

        return HubCache::remember('og:skin:'.$id, [HubCache::skin($id)], HubCache::WEEKS, function () use ($id) {
            $skin = Skins::find($id);
            if ($skin === null) {
                return null;
            }

            return Card::standard('Skin', $skin['title'], '', $skin['author'] !== null ? 'by '.$skin['author'] : 'Coilbox Hub', null, self::listingImage($skin, Skins::image(...)));
        });
    }

    public static function game(string $shortname): string
    {
        return HubCache::remember('og:game:'.$shortname, [HubCache::GAMES, HubCache::ASSETS], HubCache::WEEKS, function () use ($shortname) {
            $page = GamesCached::gamePage($shortname);
            if ($page === null) {
                return Card::standard('Game', 'Coilbox Hub', '', 'Coilbox Hub');
            }

            return Card::standard('Game', GameLabels::gameTitle($page), GameLabels::gameCountLabel($page), 'Coilbox Hub', self::logo($page));
        });
    }

    /**
     * The game's logo bytes, or null to draw the card without one. A logo still
     * in the staging bucket is read from there, through the same checks its
     * route makes, rather than by the hub fetching its own URL.
     *
     * @param  array<string, mixed>  $page
     */
    private static function logo(array $page): ?string
    {
        try {
            if (($page['logo_staged_tier'] ?? null) === 'bucket' && ($page['logo_hash'] ?? null)) {
                $art = StagedGameArt::fetch(Caller::server(), $page['shortname'], 'logo', $page['logo_hash']);

                return isset($art['bytes']) && in_array($art['mime'], self::LOGO_TYPES, true) ? $art['bytes'] : null;
            }
            $url = GameArt::fromRow($page, 'logo');
            if ($url === null) {
                return null;
            }
            $response = self::fetch($url);
            if (! $response->ok()) {
                return null;
            }
            $type = strtolower(trim(explode(';', $response->header('Content-Type') ?: 'image/png')[0]));

            return in_array($type, self::LOGO_TYPES, true) ? $response->body() : null;
        } catch (Throwable) {
            HubCache::doNotKeep();

            return null;
        }
    }
}
