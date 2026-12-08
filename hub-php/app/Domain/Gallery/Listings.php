<?php

namespace App\Domain\Gallery;

use App\Data\Data;
use App\Data\DataException;
use App\Domain\Profile\Author;
use App\Domain\Skins\Skins;
use App\Domain\Widgets\Widgets;
use App\Support\HubCache;
use Carbon\CarbonImmutable;

/**
 * The gallery's cached reads, from the Next app's `lib/gallery/cached.ts`.
 *
 * Everything here is what the public may see, read with the anonymous client,
 * so one visitor's copy serves the next. Publishing invalidates `items`, so
 * the hour is only the floor under a write nobody made through the hub.
 */
final class Listings
{
    private const NO_CARDS = ['pictures' => [], 'shapes' => [], 'counts' => [], 'titles' => []];

    /** How many cards the landing page's Newest row holds: full rows at every grid width. */
    private const NEWEST = 6;

    /**
     * The newest six items, widgets and skins for the landing page, by date alone
     * (#727). Widgets and skins are read fresh, as on the gallery.
     */
    public static function newest(): array
    {
        $items = self::newestItems();
        $listings = self::inOrder(Widgets::newest(self::NEWEST), Skins::newest(self::NEWEST), 'newest');
        $cards = [];
        $next = 0;
        foreach ($items['items'] as $item) {
            while ($next < count($listings) && self::newer($listings[$next], $item)) {
                $cards[] = self::card($listings[$next++]);
            }
            $cards[] = ['item' => $item];
        }
        while ($next < count($listings)) {
            $cards[] = self::card($listings[$next++]);
        }

        return [...$items, 'cards' => array_slice($cards, 0, self::NEWEST)];
    }

    private static function newestItems(): array
    {
        return HubCache::remember('gallery:newest:v2', [HubCache::ITEMS, HubCache::ASSETS], HubCache::HOURS, function () {
            $client = Data::anon();
            try {
                $items = $client->from('item')->select(GalleryQuery::ITEM_SUMMARY_COLUMNS)
                    ->order('created_at', ascending: false)->limit(self::NEWEST)->get();
            } catch (DataException) {
                $items = [];
            }

            return ['items' => $items, ...Cards::forPage($client, $items)];
        });
    }

    /** The top three a moderator has featured (#399). Widgets and skins cannot be featured. */
    public static function featured(): array
    {
        $items = HubCache::remember('gallery:featured:v2', [HubCache::ITEMS, HubCache::ASSETS], HubCache::HOURS, function () {
            $client = Data::anon();
            try {
                $items = $client->from('item')->select(GalleryQuery::ITEM_SUMMARY_COLUMNS)
                    ->not('featured_at', 'is', 'null')
                    ->order('featured_at', ascending: false)->limit(3)->get();
            } catch (DataException) {
                $items = [];
            }

            return ['items' => $items, ...Cards::forPage($client, $items)];
        });

        return [...$items, 'cards' => array_map(fn (array $item) => ['item' => $item], $items['items'])];
    }

    /**
     * One page of the gallery for these filters, items, widgets and skins in one
     * order (#727). Widgets and skins are few, so every one the filters keep is
     * read fresh, and items keep their ranged, cached query. The item rows read
     * start early enough to hold every widget that could come before this
     * page, which places each widget exactly without counting what is ahead of it.
     *
     * @return array{cards: list<array{widget?: array<string, mixed>, skin?: array<string, mixed>, item?: array<string, mixed>}>, count: int, error: string|null, pictures: array, shapes: array, counts: array, titles: array}
     */
    public static function page(Filters $filters): array
    {
        return self::mixed($filters, fn (int $start, int $size) => self::itemRows($filters, $start, $size));
    }

    /**
     * {@see page()} with the item rows read by `$itemRows($start, $size)`, which
     * returns at least `items` and `count`. The desktop app's list reads them
     * without the cards' pictures and titles, and leaves skins out unless the
     * client asked for them. Skins are placed as widgets are.
     *
     * @param  callable(int, int): array{items: list<array<string, mixed>>, count: int}  $itemRows
     * @return array<string, mixed> What `$itemRows` returned, with `cards` and a `count` that takes in the widgets.
     */
    public static function mixed(Filters $filters, callable $itemRows, bool $skins = true): array
    {
        $listings = self::inOrder(Widgets::forGallery($filters), $skins ? Skins::forGallery($filters) : [], $filters->sort);
        $offset = ($filters->page - 1) * GalleryQuery::PAGE_SIZE;
        $start = $offset - min(count($listings), $offset);
        $size = GalleryQuery::PAGE_SIZE + $offset - $start;
        $items = $itemRows($start, $size);

        return [
            ...$items,
            'cards' => self::mix($items['items'], $listings, $start, $size, $offset, $filters->sort),
            'count' => $items['count'] + count($listings),
        ];
    }

    /**
     * Widgets and skins as one list in the gallery's order.
     *
     * @param  list<array<string, mixed>>  $widgets
     * @param  list<array<string, mixed>>  $skins
     * @return list<array<string, mixed>>
     */
    private static function inOrder(array $widgets, array $skins, string $sort): array
    {
        if ($skins === []) {
            return $widgets;
        }
        $listings = [...$widgets, ...$skins];
        usort($listings, fn (array $a, array $b) => $sort === 'title'
            ? strcmp(mb_strtolower($a['title']), mb_strtolower($b['title']))
            : $b['created_at'] <=> $a['created_at']);

        return $listings;
    }

    /** @param array<string, mixed> $listing A widget or a skin. Only a skin has a repo. */
    private static function card(array $listing): array
    {
        return [isset($listing['repo']) ? Skins::KIND : Widgets::KIND => $listing];
    }

    /**
     * Cards from `$offset` on, for one page. `$items` are the item rows from
     * row `$start` on, `$size` of them asked for, and `$widgets` every widget and
     * skin the filters keep, both in the gallery's order.
     *
     * @param  list<array<string, mixed>>  $items
     * @param  list<array<string, mixed>>  $widgets
     * @return list<array{widget?: array<string, mixed>, item?: array<string, mixed>}>
     */
    public static function mix(array $items, array $widgets, int $start, int $size, int $offset, string $sort): array
    {
        $cards = [];
        $at = $start;
        $next = 0;
        if ($start > 0) {
            // Widgets ahead of the first item read are on an earlier page.
            while ($next < count($widgets) && (! isset($items[0]) || self::widgetFirst($widgets[$next], $items[0], $sort))) {
                $next++;
                $at++;
            }
        }
        foreach ($items as $item) {
            while ($next < count($widgets) && self::widgetFirst($widgets[$next], $item, $sort)) {
                $cards[] = self::card($widgets[$next++]);
            }
            $cards[] = ['item' => $item];
        }
        // Widgets after the last item read come next only when the items ran out.
        // Otherwise there are already enough cards ahead of them to fill the page.
        if (count($items) < $size) {
            while ($next < count($widgets)) {
                $cards[] = self::card($widgets[$next++]);
            }
        }

        return array_slice($cards, $offset - $at, GalleryQuery::PAGE_SIZE);
    }

    /**
     * Whether a widget sorts ahead of an item, by {@see GalleryQuery::applyOrder()}.
     * Widgets are never featured, so featured items stay first. A tie goes to the item.
     *
     * @param  array<string, mixed>  $widget
     * @param  array<string, mixed>  $item
     */
    private static function widgetFirst(array $widget, array $item, string $sort): bool
    {
        if ($item['featured_at'] !== null) {
            return false;
        }
        if ($sort === 'title') {
            return strcmp(mb_strtolower($widget['title']), mb_strtolower((string) $item['title'])) < 0;
        }

        return self::newer($widget, $item);
    }

    /**
     * @param  array<string, mixed>  $widget
     * @param  array<string, mixed>  $item
     */
    private static function newer(array $widget, array $item): bool
    {
        return CarbonImmutable::parse($widget['created_at'])->greaterThan(CarbonImmutable::parse((string) $item['created_at']));
    }

    /**
     * Item rows from row `$start` on, with their card details. The filters and
     * the range are the cache key.
     *
     * @return array{items: list<array<string, mixed>>, count: int, error: string|null, pictures: array, shapes: array, counts: array, titles: array, units: array}
     */
    private static function itemRows(Filters $filters, int $start, int $size): array
    {
        $key = 'gallery:page:v2:'.json_encode($filters->toArray()).':'.$start.':'.$size;

        return HubCache::remember($key, [HubCache::ITEMS, HubCache::ASSETS], HubCache::HOURS, function () use ($filters, $start, $size) {
            $client = Data::anon();
            $page = GalleryQuery::fetchPage(
                fn () => GalleryQuery::applyFilters(
                    GalleryQuery::applyOrder($client->from('item')->select(GalleryQuery::ITEM_SUMMARY_COLUMNS, 'exact'), $filters->sort)
                        ->range($start, $start + $size - 1),
                    $filters,
                )->getWithCount(),
                fn () => GalleryQuery::applyFilters(
                    $client->from('item')->select(GalleryQuery::ITEM_SUMMARY_COLUMNS, 'exact')->range(0, 0),
                    $filters,
                )->getWithCount(),
            );
            $items = $page['data'];

            // Titles are worked out per page, because twins only matter side by side.
            return ['items' => $items, 'count' => $page['count'], 'error' => $page['error'], ...Cards::forPage($client, $items)];
        });
    }

    /**
     * The chips above the gallery: every game, map and kind a visible item carries,
     * from `public.item_facet`. Game chips use `game_key`, never an archive name.
     *
     * @return array{games: list<string>, maps: list<string>, kinds: list<string>}
     */
    public static function facets(): array
    {
        $facets = self::itemFacets();
        // Widgets are read fresh: they are few, and nothing invalidates a cache for them yet.
        $facets['games'] = self::distinct([...$facets['games'], ...Widgets::gameKeys()]);
        if (Widgets::anyListed()) {
            $facets['kinds'][] = Widgets::KIND;
        }
        if (Skins::anyListed()) {
            $facets['kinds'][] = Skins::KIND;
        }

        return $facets;
    }

    /** @return array{games: list<string>, maps: list<string>, kinds: list<string>} */
    private static function itemFacets(): array
    {
        // The key carries a version so a cached value from before `kinds` existed is never served.
        return HubCache::remember('gallery:facets:v2', [HubCache::ITEMS], HubCache::HOURS, function () {
            try {
                // One request holds at most 1000 rows. Ordering by facet first means a long list of maps, the facet
                // that can grow without limit, is the part cut off, never the kinds or games.
                $rows = Data::anon()->from('item_facet')->select('facet,value')->order('facet')->order('value')->get();
            } catch (DataException) {
                $rows = null;
            }

            return self::facetsFromRows($rows);
        });
    }

    /**
     * @param  list<array{facet: string, value: string|null}>|null  $rows
     * @return array{games: list<string>, maps: list<string>, kinds: list<string>}
     */
    public static function facetsFromRows(?array $rows): array
    {
        $valuesOf = fn (string $facet) => $rows === null ? null : array_map(
            fn ($row) => $row['value'],
            array_values(array_filter($rows, fn ($row) => $row['facet'] === $facet)),
        );

        return ['games' => self::distinct($valuesOf('game')), 'maps' => self::distinct($valuesOf('map')), 'kinds' => self::distinct($valuesOf('kind'))];
    }

    /**
     * Present, unique, sorted, and few enough to be a row of chips.
     *
     * @param  list<string|null>|null  $values
     * @return list<string>
     */
    public static function distinct(?array $values): array
    {
        $kept = array_values(array_unique(array_filter($values ?? [], fn ($v) => is_string($v) && $v !== '')));
        // JavaScript's default sort compares UTF-16 code units, which for
        // these names is the same order as comparing bytes.
        usort($kept, strcmp(...));

        return array_slice($kept, 0, 20);
    }

    /** An account's current name, for the heading of a gallery filtered to it. */
    public static function accountName(string $userId): ?string
    {
        return HubCache::remember('gallery:account:'.$userId, [HubCache::ITEMS], HubCache::HOURS, function () use ($userId) {
            return Author::displayName(Data::anon(), $userId);
        });
    }
}
