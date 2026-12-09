<?php

namespace App\Domain\Maps;

use App\Data\MapArchives;
use App\Data\MirrorSources;
use App\Data\TextSearch;
use App\Data\Values;
use App\Domain\Downloads\Downloads;
use App\Domain\Replays\MapTotals;
use App\Support\TextOrder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The `/maps` grid and rows as MariaDB queries on `map` (#987). Each filter
 * keeps the meaning it had as a column of the old `map_browse` view. Only the
 * maps on screen are read, with a window count of every map the filters keep,
 * so a page is one query plus the mirror links.
 *
 * Search still matches in PHP with {@see TextSearch}, over the maps the other
 * filters keep, until #989.
 */
final class Browse
{
    /** The columns of `map` a card shows. */
    public const CARD_COLUMNS = ['id', 'map_name', 'slug', 'display_name', 'map_version', 'width_elmos', 'height_elmos', 'start_positions', 'featured_at'];

    /** Which column each plain order reads, and whether it goes up. */
    private const SORTS = [
        'size' => ['(case when m.width_elmos >= m.height_elmos then m.width_elmos else m.height_elmos end)', false],
        'players' => ['m.start_positions', false],
        'added' => ['m.created_at', false],
        'uploaded' => ['u.uploaded_at', false],
    ];

    /**
     * One page of cards and the count of every map the filters keep.
     *
     * @param  array<string, mixed>  $filters  as {@see Listing::parseFilters} gives them
     * @param  array{popular?: int, played?: int}  $windows  days each counted sort reads
     * @return array{maps: list<array<string, mixed>>, count: int}
     */
    public static function page(array $filters, ?string $authorKey, array $windows, int $size): array
    {
        $offset = ($filters['page'] - 1) * $size;
        $query = self::order(self::filtered($filters, $authorKey, $windows), $filters['sort'], $windows);
        $rows = $query->select(array_map(fn (string $column) => 'm.'.$column, self::CARD_COLUMNS))
            ->selectRaw('count(*) over () as listing_total')
            ->offset($offset)->limit($size)->get()->all();

        if ($rows !== []) {
            return ['maps' => self::cards($rows), 'count' => (int) $rows[0]->listing_total];
        }

        // Past the last page the window has no row to give the count on.
        return ['maps' => [], 'count' => $offset > 0 ? self::filtered($filters, $authorKey, $windows)->count() : 0];
    }

    /**
     * The newest maps by `featured_at` or `uploaded_at`, for the rows above
     * the first page.
     *
     * @return list<array<string, mixed>>
     */
    public static function newest(string $which, int $limit): array
    {
        $query = DB::table('map as m')->where('m.listed', true);
        if ($which === 'featured') {
            $query->whereNotNull('m.featured_at')->orderByDesc('m.featured_at');
        } else {
            $query->joinSub(MirrorSources::mapUploads(), 'u', 'u.internal_name', '=', 'm.map_name')->orderByDesc('u.uploaded_at');
        }
        $rows = self::byName($query)->select(array_map(fn (string $column) => 'm.'.$column, self::CARD_COLUMNS))->limit($limit)->get()->all();

        return self::cards($rows);
    }

    /**
     * Listed maps the filters keep, with the joins the sort needs, unordered.
     *
     * @param  array<string, mixed>  $filters
     * @param  array{popular?: int, played?: int}  $windows
     */
    private static function filtered(array $filters, ?string $authorKey, array $windows): Builder
    {
        $query = DB::table('map as m')->where('m.listed', true);
        // A size band is a derived tag, so `size=small` and `tag=small` are one question.
        foreach ([...$filters['tag'], ...($filters['size'] ? [$filters['size']] : [])] as $tag) {
            [$sql, $bindings] = MapTags::has($tag);
            $query->whereRaw($sql, $bindings);
        }
        // A credit that folds to nothing filters nothing, as it did on the old view.
        if ($authorKey !== null && $authorKey !== '') {
            self::creditedTo($query, $authorKey);
        }
        // A minimum: somebody after an eight player map will take a twelve.
        if ($filters['players'] !== null) {
            $query->where('m.start_positions', '>=', $filters['players']);
        }
        if ($filters['featured']) {
            $query->whereNotNull('m.featured_at');
        }
        // A map that plays either type matches, so ticking both widens the list.
        if ($filters['play']) {
            $query->where(function (Builder $either) use ($filters) {
                foreach ($filters['play'] as $type) {
                    $type === '1v1'
                        ? $either->orWhereRaw('(m.start_positions = 2 or '.self::curatedOneVsOne().')')
                        : $either->orWhere('m.start_positions', '>=', 4);
                }
            });
        }
        // Newest upload first only makes sense for maps that have an upload date.
        if ($filters['sort'] === 'uploaded') {
            $query->joinSub(MirrorSources::mapUploads(), 'u', 'u.internal_name', '=', 'm.map_name');
        }
        if (isset($windows['popular'])) {
            $query->leftJoinSub(Downloads::ranking('map', $windows['popular']), 'd', 'd.target_id', '=', 'm.id');
        }
        if (isset($windows['played']) || $filters['played'] !== null) {
            // The window only matters to the played sorts. The team size counts every match.
            $played = MapTotals::played($windows['played'] ?? 0, $filters['played']);
            $filters['played'] !== null
                ? $query->joinSub($played, 'p', 'p.map', '=', 'm.map_name')
                : $query->leftJoinSub($played, 'p', 'p.map', '=', 'm.map_name');
        }
        if ($filters['q']) {
            $query->whereIn('m.id', self::searched(clone $query, $filters['q']));
        }

        return $query;
    }

    /** Keep the maps `m` that credit a person, by their key after any merge. */
    public static function creditedTo(Builder $query, string $authorKey): Builder
    {
        return $query->whereExists(fn (Builder $credit) => $credit->selectRaw('1')->from('map_author as ma')
            ->leftJoin('author_alias as aa', 'aa.from_key', '=', 'ma.key')
            ->whereColumn('ma.map_id', 'm.id')
            ->whereRaw('coalesce(aa.to_key, ma.key) = ?', [$authorKey]));
    }

    /**
     * The reader's order, then the name. The name makes every order total, so
     * paging never shows one map twice or skips one.
     *
     * @param  array{popular?: int, played?: int}  $windows
     */
    private static function order(Builder $query, string $sort, array $windows): Builder
    {
        if (isset($windows['popular'])) {
            $query->orderByRaw('coalesce(d.downloads, 0) desc');
        } elseif (isset($windows['played'])) {
            $query->orderByRaw('coalesce(p.recent, 0) desc');
        } elseif (isset(self::SORTS[$sort])) {
            [$column, $ascending] = self::SORTS[$sort];
            $query->orderByRaw($column.($ascending ? ' asc' : ' desc'));
        }

        return self::byName($query);
    }

    /** Name order, as {@see TextOrder} gives it. */
    private static function byName(Builder $query): Builder
    {
        return TextOrder::orderBy($query, 'm.map_name');
    }

    /**
     * The ids of the maps whose text matches a search, among those the query
     * keeps: name, display name, description and author names, as the old
     * `map_browse.search` column held them. `/api/v1/maps` searches with it too.
     *
     * @return list<string>
     */
    public static function searched(Builder $query, string $search): array
    {
        $maps = $query->select('m.id', 'm.map_name', 'm.display_name', 'm.description')->get()->all();
        $people = AuthorNames::ofMaps(array_map(fn (object $map) => (string) $map->id, $maps));
        $names = AuthorNames::displayNames(array_merge([], ...array_values($people)));

        $ids = [];
        foreach ($maps as $map) {
            $authorNames = array_map(fn ($key) => $names[$key] ?? '', $people[(string) $map->id] ?? []);
            $vector = TextSearch::vector([$map->map_name, $map->display_name, $map->description, implode(' ', $authorNames)]);
            if (TextSearch::matches($vector, $search)) {
                $ids[] = (string) $map->id;
            }
        }

        return $ids;
    }

    /** Whether the curators tagged a map 1v1, in any case, which makes it a 1v1 map whatever its starts. */
    private static function curatedOneVsOne(): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "exists (select 1 from json_each(m.curated_tags) where lower(json_each.value) = '1v1')"
            : "json_contains(lower(m.curated_tags), '\"1v1\"')";
    }

    /**
     * Cards for the rows read, in their order, with the mirror links of only
     * these maps. Each row holds {@see CARD_COLUMNS}.
     *
     * @param  list<object>  $rows
     * @return list<array<string, mixed>>
     */
    public static function cards(array $rows): array
    {
        $archives = MapArchives::listed(array_map(fn (object $row) => (string) $row->map_name, $rows));

        return array_map(fn (object $row) => [
            'id' => (string) $row->id,
            'map_name' => (string) $row->map_name,
            'slug' => (string) $row->slug,
            'display_name' => $row->display_name === null ? null : (string) $row->display_name,
            'map_version' => $row->map_version === null ? null : (string) $row->map_version,
            'width_elmos' => (int) $row->width_elmos,
            'height_elmos' => (int) $row->height_elmos,
            'start_positions' => (int) $row->start_positions,
            'featured_at' => Values::read('ts', $row->featured_at),
            'mirror_urls' => $archives[(string) $row->map_name]['urls'] ?? [],
        ], $rows);
    }
}
