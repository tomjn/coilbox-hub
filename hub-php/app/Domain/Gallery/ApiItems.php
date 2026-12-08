<?php

namespace App\Domain\Gallery;

use App\Domain\Container\Container;
use App\Domain\Skins\Skins;
use App\Domain\Widgets\Widgets;

/**
 * The desktop app's item list and item bodies, and the strict reading of their
 * query string, from the Next app's `lib/api/items.ts`.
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

    private const ACCOUNT_ID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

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
     * A widget as a row of the list, in the item summary's shape so an app
     * that reads items reads it too. `game_name` and `game_key` are set only
     * for a widget made for one game. `widget_url` is where Coilbox reads the
     * listing to add it, as `docs/widget-listings.md` says.
     *
     * @param  array<string, mixed>  $widget  From {@see Widgets::forGallery()}.
     * @return array<string, mixed>
     */
    public static function widgetRow(array $widget, string $site): array
    {
        $only = count($widget['games']) === 1 ? $widget['games'][0] : null;

        return [
            'id' => $widget['id'],
            'kind' => Widgets::KIND,
            'mode' => null,
            'title' => $widget['title'],
            'description' => (string) ($widget['description'] ?? ''),
            'game_name' => $only['name'] ?? null,
            'game_key' => $only['shortname'] ?? null,
            'map_name' => null,
            'tags' => [],
            'author_name' => $widget['author'],
            'author_id' => null,
            'created_at' => $widget['created_at'],
            'featured_at' => null,
            'image_url' => $widget['image_url'] !== null ? $site.$widget['image_url'] : null,
            'widget_url' => $site.'/api/v1/widgets/'.rawurlencode($widget['id']),
        ];
    }

    /**
     * A skin as a row of the list, in the item summary's shape. `skin_url` is
     * where Coilbox reads the listing, as `docs/skin-listings.md` says.
     *
     * @param  array<string, mixed>  $skin  From {@see Skins::forGallery()}.
     * @return array<string, mixed>
     */
    public static function skinRow(array $skin, string $site): array
    {
        return [
            'id' => $skin['id'],
            'kind' => Skins::KIND,
            'mode' => null,
            'title' => $skin['title'],
            'description' => (string) ($skin['description'] ?? ''),
            'game_name' => null,
            'game_key' => null,
            'map_name' => null,
            'tags' => [],
            'author_name' => (string) ($skin['author'] ?? ''),
            'author_id' => null,
            'created_at' => $skin['created_at'],
            'featured_at' => null,
            'image_url' => null,
            'skin_url' => $site.'/api/v1/skins/'.rawurlencode($skin['id']),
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
            if (preg_match(self::ACCOUNT_ID, Container::trim($account)) !== 1) {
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
            // The web gallery's parser drops `skin`, which it has no card for yet (#975).
            // Every kind here passed the check above, so the list is taken as sent.
            'filters' => GalleryQuery::parseFilters($params->toRecord())->with(['kind' => array_values(array_unique($params->getAll('kind')))]),
            'widgets' => $widgets === '1' || in_array(Widgets::KIND, $params->getAll('kind'), true),
            'skins' => in_array(Skins::KIND, $params->getAll('kind'), true),
        ];
    }
}
