<?php

namespace App\Domain\Maps;

use App\Data\Data;
use App\Data\DataException;
use App\Data\Values;
use App\Domain\Assets\AssetPicturesApi;
use App\Domain\Assets\AssetResolver;
use App\Domain\Gallery\GalleryQuery;
use App\Domain\Gallery\SearchParams;
use App\Support\TextOrder;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * `GET /api/v1/maps`, the public catalogue listing (#537), in the envelope
 * `/api/v1/items` uses.
 *
 * A page is one query on `map` for the page's rows and the count, then the
 * page's author names and their minimaps in one asset lookup (#988). The page
 * size is the items page size.
 */
final class MapIndex
{
    public const FORMAT = 'coilbox-hub-maps-list';

    public const VERSION = 1;

    public const PAGE_SIZE = GalleryQuery::PAGE_SIZE;

    public const SORTS = ['name', 'newest', 'featured'];

    private const KEYS = ['q', 'tag', 'author', 'sort', 'page'];

    private const SINGLE_VALUE_KEYS = ['q', 'sort', 'page'];

    /** The `map` columns a row reads, beside those {@see MapTags} reads. */
    private const COLUMNS = ['id', 'map_name', 'slug', 'display_name', 'map_version', 'width_elmos', 'height_elmos', 'start_positions', 'featured_at', 'water_coverage', 'archive_filename'];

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
     * One page of the catalogue. Null when the catalogue cannot be read, which is a 503 and never a short list.
     *
     * @param  array{q: string|null, tag: list<string>, author: list<string>, sort: string, page: int}  $filters
     * @return array{page: int, page_size: int, total: int, maps: list<array<string, mixed>>}|null
     */
    public static function page(array $filters): ?array
    {
        try {
            $keys = self::authorKeys($filters['author']);
            $offset = ($filters['page'] - 1) * self::PAGE_SIZE;
            $query = self::filtered($filters, $keys);
            match ($filters['sort']) {
                'newest' => $query->orderByDesc('m.created_at'),
                'featured' => $query->orderByDesc('m.featured_at'),
                default => null,
            };
            $columns = array_unique([...self::COLUMNS, ...MapTags::COLUMNS]);
            $rows = TextOrder::orderBy($query, 'm.map_name')->select(array_map(fn (string $column) => 'm.'.$column, $columns))
                ->selectRaw('count(*) over () as listing_total')
                ->offset($offset)->limit(self::PAGE_SIZE)->get()->all();
            // Past the last page the window has no row to give the count on.
            $total = $rows !== [] ? (int) $rows[0]->listing_total : ($offset > 0 ? self::filtered($filters, $keys)->count() : 0);

            return [
                'page' => $filters['page'],
                'page_size' => self::PAGE_SIZE,
                'total' => $total,
                'maps' => self::rows($rows),
            ];
        } catch (QueryException|DataException) {
            return null;
        }
    }

    /**
     * Listed maps with every tag and every author asked for, matching the search, unordered.
     *
     * @param  array{q: string|null, tag: list<string>, author: list<string>, sort: string, page: int}  $filters
     * @param  list<string>  $keys
     */
    private static function filtered(array $filters, array $keys): Builder
    {
        $query = DB::table('map as m')->where('m.listed', true);
        foreach ($filters['tag'] as $tag) {
            [$sql, $bindings] = MapTags::has($tag);
            $query->whereRaw($sql, $bindings);
        }
        foreach (array_unique($keys) as $key) {
            Browse::creditedTo($query, $key);
        }
        if ($filters['q']) {
            $query->whereIn('m.id', Browse::searched(clone $query, $filters['q']));
        }

        return $query;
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
     * The page's rows in their wire shape, with the author names and the
     * minimaps read once for the whole page.
     *
     * @param  list<object>  $rows
     * @return list<array<string, mixed>>
     *
     * @throws DataException
     */
    private static function rows(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $people = AuthorNames::ofMaps(array_map(fn (object $row) => (string) $row->id, $rows));
        $names = AuthorNames::displayNames(array_merge([], ...array_values($people)));
        $identities = array_map(fn (object $row) => AssetResolver::map((string) $row->map_name), $rows);
        $held = AssetResolver::fetchHeldAssets(Data::anon(), $identities);

        $maps = [];
        foreach ($rows as $index => $row) {
            $maps[] = [
                'map_name' => (string) $row->map_name,
                'slug' => (string) $row->slug,
                'display_name' => Values::read('text', $row->display_name),
                'width_elmos' => (int) $row->width_elmos,
                'height_elmos' => (int) $row->height_elmos,
                'start_positions' => (int) $row->start_positions,
                'water_coverage' => Values::read('float', $row->water_coverage),
                'tags' => MapTags::of($row),
                'author_names' => array_map(fn (string $key) => $names[$key] ?? '', $people[(string) $row->id] ?? []),
                'featured_at' => Values::read('ts', $row->featured_at),
                'map_version' => Values::read('text', $row->map_version),
                'archive_filename' => Values::read('text', $row->archive_filename),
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
     */
    private static function authorKeys(array $authors): array
    {
        // A name that folds to nothing, such as a clan tag alone, filters nothing, as it did on the old view.
        $folded = array_values(array_filter(array_map(Authors::key(...), $authors), fn (string $key) => $key !== ''));
        $aliases = AuthorNames::aliases($folded);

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
