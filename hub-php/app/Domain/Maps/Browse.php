<?php

namespace App\Domain\Maps;

use App\Data\MapArchives;
use App\Data\MapViews;
use App\Data\MirrorSources;
use App\Data\TextSearch;
use App\Data\Values;
use App\Domain\Downloads\Downloads;
use App\Domain\Replays\MapTotals;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The `/maps` grid and rows as MariaDB queries on `map` (#987). Each filter
 * keeps the meaning it had as a column of the old `map_browse` view, worked out
 * in {@see MapViews}. Only the maps on screen are read, with a window count of
 * every map the filters keep, so a page is one query plus the mirror links.
 *
 * Search still matches in PHP with {@see TextSearch}, over the maps the other
 * filters keep, until #989.
 */
final class Browse
{
    /** The columns of `map` a card shows. */
    public const CARD_COLUMNS = ['id', 'map_name', 'slug', 'display_name', 'map_version', 'width_elmos', 'height_elmos', 'start_positions', 'featured_at'];

    /** `constant.solar_collector_energy` in `map_listing`. */
    private const SOLAR_COLLECTOR_ENERGY = 20;

    /** `constant.elmos_per_square` in `map_listing`. */
    private const ELMOS_PER_SQUARE = 512;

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
            [$sql, $bindings] = self::hasTag($tag);
            $query->whereRaw($sql, $bindings);
        }
        // A credit that folds to nothing filters nothing, as it did on the old view.
        if ($authorKey !== null && $authorKey !== '') {
            $query->whereExists(fn (Builder $credit) => $credit->selectRaw('1')->from('map_author as ma')
                ->leftJoin('author_alias as aa', 'aa.from_key', '=', 'ma.key')
                ->whereColumn('ma.map_id', 'm.id')
                ->whereRaw('coalesce(aa.to_key, ma.key) = ?', [$authorKey]));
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

    /**
     * Name order as {@see MapViews::compareText} gives it, the `en_US.UTF-8`
     * collation Supabase sorted by. MariaDB's UCA 14 collation with accents and
     * case gives the same order, and the bytes settle names it calls equal.
     * SQLite's NOCASE stands in for it in tests.
     */
    private static function byName(Builder $query): Builder
    {
        $collation = DB::connection()->getDriverName() === 'sqlite' ? 'nocase' : 'utf8mb4_uca1400_as_cs';

        return $query->orderByRaw('m.map_name collate '.$collation)->orderBy('m.map_name');
    }

    /**
     * The ids of the maps whose text matches a search, among those the query
     * keeps: name, display name, description and author names, as the old
     * `map_browse.search` column held them.
     *
     * @return list<string>
     */
    private static function searched(Builder $query, string $search): array
    {
        $maps = $query->select('m.id', 'm.map_name', 'm.display_name', 'm.description')->get()->all();
        $aliases = MapViews::aliases();
        $names = MapViews::displayNames();
        $credits = [];
        foreach (DB::table('map_author')->whereIn('map_id', array_column($maps, 'id'))->orderBy('credit_index')->get(['map_id', 'key']) as $author) {
            // One entry per person per map, at their first credit.
            $credits[$author->map_id][$aliases[$author->key] ?? (string) $author->key] ??= true;
        }

        $ids = [];
        foreach ($maps as $map) {
            $authorNames = array_map(fn ($key) => $names[$key] ?? '', array_keys($credits[$map->id] ?? []));
            $vector = TextSearch::vector([$map->map_name, $map->display_name, $map->description, implode(' ', $authorNames)]);
            if (TextSearch::matches($vector, $search)) {
                $ids[] = (string) $map->id;
            }
        }

        return $ids;
    }

    /**
     * Whether a map has a tag, as `map_listing.tags` derives it from the facts
     * or the curators gave it, as SQL with its bindings. The derived rules are
     * {@see MapViews::tags}, with Postgres `real` arithmetic.
     *
     * @return array{0: string, 1: list<string>}
     */
    private static function hasTag(string $tag): array
    {
        $void = 'm.void_water = 1';
        $notVoid = '(m.void_water is null or m.void_water = 0)';
        $windKnown = 'm.min_wind is not null and m.max_wind is not null';
        $wind = self::real(self::real('m.min_wind').' + '.self::real('m.max_wind')).' / 2';
        $longer = '(case when m.width_elmos >= m.height_elmos then m.width_elmos else m.height_elmos end)';
        $small = 12 * self::ELMOS_PER_SQUARE;
        $medium = 20 * self::ELMOS_PER_SQUARE;

        $derived = match ($tag) {
            'void map' => $void,
            'water map' => "$notVoid and m.water_coverage is not null and ".self::real('m.water_coverage').' > '.self::real('0.20'),
            'windy' => "$windKnown and $wind > ".self::SOLAR_COLLECTOR_ENERGY,
            'tidal' => "$notVoid and ".self::real('m.world_height_min').' < 0 and m.tidal_strength is not null and '
                .self::real('m.tidal_strength').' > '.self::SOLAR_COLLECTOR_ENERGY." and $windKnown and ".self::real('m.tidal_strength')." > $wind",
            'small' => "$longer <= $small",
            'medium' => "$longer > $small and $longer <= $medium",
            'large' => "$longer > $medium",
            default => null,
        };
        $curated = DB::connection()->getDriverName() === 'sqlite'
            ? 'exists (select 1 from json_each(m.curated_tags) where json_each.value = ?)'
            : 'json_contains(m.curated_tags, json_quote(?))';

        return [$derived === null ? $curated : "(($derived) or $curated)", [$tag]];
    }

    /** Whether the curators tagged a map 1v1, in any case, which makes it a 1v1 map whatever its starts. */
    private static function curatedOneVsOne(): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "exists (select 1 from json_each(m.curated_tags) where lower(json_each.value) = '1v1')"
            : "json_contains(lower(m.curated_tags), '\"1v1\"')";
    }

    /** A value rounded to a Postgres `real`, single precision, as the old view's columns were. SQLite has no such type. */
    private static function real(string $sql): string
    {
        return DB::connection()->getDriverName() === 'sqlite' ? "($sql)" : "cast($sql as float)";
    }

    /**
     * Cards for the rows read, in their order, with the mirror links of only
     * these maps.
     *
     * @param  list<object>  $rows
     * @return list<array<string, mixed>>
     */
    private static function cards(array $rows): array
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
