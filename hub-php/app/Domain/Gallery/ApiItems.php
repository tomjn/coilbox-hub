<?php

namespace App\Domain\Gallery;

use App\Domain\Container\Container;
use App\Domain\Skins\Skins;
use App\Domain\Widgets\Widgets;
use Illuminate\Support\Str;

/**
 * The desktop app's item list and item bodies, and the strict reading of their
 * query string.
 *
 * Each body carries its own `format` and `version`, so a desktop build that
 * sits on disk for months can tell a newer service from a shape it misreads.
 */
final class ApiItems
{
    public const ITEMS_FORMAT = 'coilbox-hub-items';

    public const ITEMS_VERSION = 1;

    public const ITEM_FORMAT = 'coilbox-hub-item';

    public const ITEM_VERSION = 1;

    public const FILTER_KEYS = ['kind', 'game', 'map', 'tag', 'author', 'account', 'q', 'sort', 'page', 'widgets'];

    /** Everything else may repeat. A second value of one of these is a client bug, so it is rejected. */
    public const SINGLE_VALUE_KEYS = ['game', 'map', 'q', 'sort', 'page', 'widgets'];

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array<string, mixed>
     */
    public static function listBody(array $items, int $page, int $total): array
    {
        return [
            'format' => self::ITEMS_FORMAT,
            'version' => self::ITEMS_VERSION,
            'page' => $page,
            'page_size' => GalleryQuery::PAGE_SIZE,
            'total' => $total,
            'items' => $items,
        ];
    }

    /**
     * A widget or skin as a row of the list, in the item summary's shape so an
     * app that reads items reads it too. `game_name` and `game_key` are set
     * only for a listing made for one game. `widget_url` or `skin_url` is where
     * Coilbox reads the listing to add it, as `docs/widget-listings.md` and
     * `docs/skin-listings.md` say.
     *
     * @param  array<string, mixed>  $listing  From {@see Widgets::forGallery()} or {@see Skins::forGallery()}.
     * @param  string  $kind  {@see Widgets::KIND} or {@see Skins::KIND}.
     * @return array<string, mixed>
     */
    public static function listingRow(array $listing, string $kind, string $site): array
    {
        $games = $listing['games'] ?? [];
        $only = count($games) === 1 ? $games[0] : null;

        return [
            'id' => $listing['id'],
            'kind' => $kind,
            'mode' => null,
            'title' => $listing['title'],
            'description' => (string) ($listing['description'] ?? ''),
            'game_name' => $only['name'] ?? null,
            'game_key' => $only['shortname'] ?? null,
            'map_name' => null,
            'tags' => [],
            'author_name' => (string) ($listing['author'] ?? ''),
            'author_id' => null,
            'created_at' => $listing['created_at'],
            'featured_at' => null,
            'image_url' => $listing['image_url'] !== null ? $site.$listing['image_url'] : null,
            $kind.'_url' => $site."/api/v1/{$kind}s/".rawurlencode($listing['id']),
        ];
    }

    /**
     * The summary plus a pointer at the container, `/i/<id>`, rather than the
     * container itself, which is the largest column and has its own cache rules.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    public static function itemBody(array $item, string $containerUrl): array
    {
        return [
            'format' => self::ITEM_FORMAT,
            'version' => self::ITEM_VERSION,
            'item' => [...$item, 'container_url' => $containerUrl],
        ];
    }

    /**
     * The gallery's own parser forgives a typo in a shared link. A client that
     * asked for `kind=challeng` and got everything back would show it as only
     * challenges, so here an unknown name, a repeated single value, an unknown
     * kind or sort, an account that is not a UUID and a page too large are all
     * errors.
     *
     * Widgets are listed only when the client asks for them, with `widgets=1`
     * or a `kind=widget`, because copies of Coilbox from before them open every
     * row as an item. Skins are listed only with a `kind=skin`, for the same
     * reason.
     *
     * @return array{ok: true, filters: Filters, widgets: bool, skins: bool}|array{ok: false, error: string}
     */
    public static function parseFilters(SearchParams $params): array
    {
        foreach ($params->keys() as $key) {
            if (! in_array($key, self::FILTER_KEYS, true)) {
                return ['ok' => false, 'error' => 'Unknown query parameter: '.$key];
            }
        }

        foreach (self::SINGLE_VALUE_KEYS as $key) {
            if (count($params->getAll($key)) > 1) {
                return ['ok' => false, 'error' => $key.' takes one value, not several. Send it once.'];
            }
        }

        foreach ($params->getAll('kind') as $kind) {
            if (! in_array($kind, [...Container::GALLERY_KINDS, Widgets::KIND, Skins::KIND], true)) {
                $hint = str_contains($kind, ',') ? '. Repeat kind for more than one, e.g. kind=preset&kind=blueprint.' : '';

                return ['ok' => false, 'error' => 'Unknown kind: '.$kind.$hint];
            }
        }

        foreach ($params->getAll('account') as $account) {
            if (! Str::isUuid(Container::trim($account))) {
                return ['ok' => false, 'error' => 'Unknown account: '.$account.'. An account is a UUID.'];
            }
        }

        $widgets = $params->get('widgets');
        if ($widgets !== null && $widgets !== '1') {
            return ['ok' => false, 'error' => 'Unknown widgets: '.$widgets.'. Send widgets=1 to list widgets.'];
        }

        $sort = $params->get('sort');
        if ($sort !== null && $sort !== '' && ! in_array($sort, GalleryQuery::SORT_ORDERS, true)) {
            return ['ok' => false, 'error' => 'Unknown sort: '.$sort];
        }

        if (GalleryQuery::isPageTooLarge($params->get('page'), GalleryQuery::PAGE_SIZE)) {
            return ['ok' => false, 'error' => 'page is too large. The highest page is '.GalleryQuery::maxPage(GalleryQuery::PAGE_SIZE).'.'];
        }

        return [
            'ok' => true,
            'filters' => GalleryQuery::parseFilters($params->toRecord()),
            'widgets' => $widgets === '1' || in_array(Widgets::KIND, $params->getAll('kind'), true),
            'skins' => in_array(Skins::KIND, $params->getAll('kind'), true),
        ];
    }
}
