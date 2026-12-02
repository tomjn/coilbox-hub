<?php

namespace App\Domain\Maps;

use App\Domain\Assets\AssetPicturesApi;
use App\Domain\Assets\AssetResolver;
use App\Domain\Gallery\GalleryQuery;
use App\Domain\Gallery\SearchParams;
use App\Supabase\Client;
use App\Supabase\Supabase;
use App\Supabase\SupabaseException;

/**
 * `GET /api/v1/maps`, the public catalogue listing (#537), in the envelope
 * `/api/v1/items` uses.
 *
 * A page is three reads: the page's rows from `map_browse`, their archive
 * filenames and water coverage from `map` in one `in` query, and their minimaps
 * in one asset lookup. The page size is the items page size, because the local
 * `map_browse` works out every map on each read, so a larger page would not be
 * cheaper per map.
 */
final class MapIndex
{
    public const FORMAT = 'coilbox-hub-maps-list';

    public const VERSION = 1;

    public const PAGE_SIZE = GalleryQuery::PAGE_SIZE;

    public const SORTS = ['name', 'newest', 'featured'];

    private const KEYS = ['q', 'tag', 'author', 'sort', 'page'];

    private const SINGLE_VALUE_KEYS = ['q', 'sort', 'page'];

    private const COLUMNS = 'id,map_name,slug,display_name,map_version,width_elmos,height_elmos,tags,start_positions,author_names,featured_at';

    /**
     * @return array{ok: true, filters: array{q: string|null, tag: list<string>, author: list<string>, sort: string, page: int}}|array{ok: false, error: string}
     */
    public static function parse(SearchParams $params): array
    {
        foreach ($params->keys() as $key) {
            if (! in_array($key, self::KEYS, true)) {
                return ['ok' => false, 'error' => 'Unknown query parameter: '.$key];
            }
        }
        foreach (self::SINGLE_VALUE_KEYS as $key) {
            if (count($params->getAll($key)) > 1) {
                return ['ok' => false, 'error' => $key.' takes one value, not several. Send it once.'];
            }
        }
        $sort = $params->get('sort');
        if ($sort !== null && $sort !== '' && ! in_array($sort, self::SORTS, true)) {
            return ['ok' => false, 'error' => 'Unknown sort: '.$sort];
        }
        if (GalleryQuery::isPageTooLarge($params->get('page'), self::PAGE_SIZE)) {
            return ['ok' => false, 'error' => 'page is too large. The highest page is '.GalleryQuery::maxPage(self::PAGE_SIZE).'.'];
        }

        $q = Js::trim($params->get('q') ?? '');

        return ['ok' => true, 'filters' => [
            'q' => $q !== '' ? $q : null,
            // Lower cased, because the derived tags are. A size band is an ordinary tag here.
            'tag' => array_map(mb_strtolower(...), self::trimmed($params->getAll('tag'))),
            'author' => self::trimmed($params->getAll('author')),
            'sort' => $sort !== null && $sort !== '' ? $sort : 'name',
            'page' => GalleryQuery::parsePage($params->get('page'), self::PAGE_SIZE) ?? 1,
        ]];
    }

    /**
     * One page of the catalogue. Null when the licence rule or the catalogue
     * cannot be read, which is a 503 and never a short list.
     *
     * @param  array{q: string|null, tag: list<string>, author: list<string>, sort: string, page: int}  $filters
     * @return array{page: int, page_size: int, total: int, maps: list<array<string, mixed>>}|null
     */
    public static function page(array $filters): ?array
    {
        try {
            $anon = Supabase::anon();
            $rule = Lookup::listingRule(Supabase::admin());
            if ($rule === null) {
                return null;
            }

            $keys = self::authorKeys($anon, $filters['author']);
            $filtered = function (string $columns) use ($anon, $filters, $keys, $rule) {
                $query = $anon->from('map_browse')->select($columns, 'exact');
                if ($filters['tag']) {
                    $query->contains('tags', $filters['tag']);
                }
                if ($keys) {
                    $query->contains('author_keys', $keys);
                }
                if ($filters['q']) {
                    $query->textSearch('search', $filters['q'], null, 'websearch');
                }

                return Lookup::applyListingRule($query, $rule);
            };
            $start = ($filters['page'] - 1) * self::PAGE_SIZE;

            $read = GalleryQuery::fetchPage(
                function () use ($filtered, $filters, $start) {
                    $query = $filtered(self::COLUMNS);
                    match ($filters['sort']) {
                        'newest' => $query->order('created_at', false),
                        'featured' => $query->order('featured_at', false, false),
                        default => null,
                    };

                    return $query->order('map_name', true)->range($start, $start + self::PAGE_SIZE - 1)->getWithCount();
                },
                fn () => $filtered('id')->range(0, 0)->getWithCount(),
            );
            if ($read['error'] !== null) {
                return null;
            }

            return [
                'page' => $filters['page'],
                'page_size' => self::PAGE_SIZE,
                'total' => $read['count'],
                'maps' => self::rows($anon, $read['data']),
            ];
        } catch (SupabaseException) {
            return null;
        }
    }

    /**
     * @param  array{page: int, page_size: int, total: int, maps: list<array<string, mixed>>}  $page
     * @return array<string, mixed>
     */
    public static function body(array $page): array
    {
        return ['format' => self::FORMAT, 'version' => self::VERSION] + $page;
    }

    /**
     * The page's rows in their wire shape, with the two columns the view lacks
     * and the minimaps read once for the whole page.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function rows(Client $anon, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $extra = [];
        foreach ($anon->from('map')->select('id,archive_filename,water_coverage')->in('id', array_column($rows, 'id'))->get() as $map) {
            $extra[$map['id']] = $map;
        }
        $identities = array_map(fn (array $row) => AssetResolver::map($row['map_name']), $rows);
        $held = AssetResolver::fetchHeldAssets($anon, $identities);

        $maps = [];
        foreach ($rows as $index => $row) {
            $maps[] = [
                'map_name' => $row['map_name'],
                'slug' => $row['slug'],
                'display_name' => $row['display_name'],
                'width_elmos' => $row['width_elmos'],
                'height_elmos' => $row['height_elmos'],
                'start_positions' => $row['start_positions'],
                'water_coverage' => $extra[$row['id']]['water_coverage'] ?? null,
                'tags' => $row['tags'],
                'author_names' => $row['author_names'],
                'featured_at' => $row['featured_at'],
                'map_version' => $row['map_version'],
                'archive_filename' => $extra[$row['id']]['archive_filename'] ?? null,
                'picture' => AssetPicturesApi::pictureFor($identities[$index], $held),
            ];
        }

        return $maps;
    }

    /**
     * The keys the author filters match on, as {@see Listing::resolveAuthorKey()}
     * works them out, but with every alias read in one query. An alias read that
     * fails throws. The `/maps` page falls back to the folded key, but a client
     * would get a short list with a 200 that is held for a minute.
     *
     * @param  list<string>  $authors
     * @return list<string>
     *
     * @throws SupabaseException
     */
    private static function authorKeys(Client $anon, array $authors): array
    {
        $folded = array_map(Authors::key(...), $authors);
        $aliases = [];
        $lookups = array_values(array_unique(array_filter($folded, fn (string $key) => $key !== '')));
        if ($lookups !== []) {
            foreach ($anon->from('author_alias')->select('from_key,to_key')->in('from_key', $lookups)->get() as $alias) {
                $aliases[(string) $alias['from_key']] = (string) $alias['to_key'];
            }
        }

        // A key that folds to nothing stays empty, which matches no map.
        return array_map(fn (string $key) => $aliases[$key] ?? $key, $folded);
    }

    /**
     * Values trimmed, blanks dropped, repeats removed.
     *
     * @param  list<string>  $values
     * @return list<string>
     */
    private static function trimmed(array $values): array
    {
        $kept = [];
        foreach ($values as $value) {
            $trimmed = Js::trim($value);
            if ($trimmed !== '') {
                $kept[] = $trimmed;
            }
        }

        return array_values(array_unique($kept));
    }
}
