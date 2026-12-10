<?php

namespace App\Domain\Gallery;

use App\Data\TextSearch;
use App\Data\Values;
use App\Domain\Games\Stored;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Gallery items read with the query builder (#991), in the shape pages and
 * `/api/v1/items` had from the old data layer: tags decoded, times as
 * `2026-11-19T10:00:00.123+00:00` and the container as jsonb text.
 *
 * Who sees what is the rule Postgres had as `item_read_live` and
 * `item_read_moderators`:
 *
 * - Anybody sees a live item, one with no `deleted_at`.
 * - A signed in author also sees their own withdrawn items.
 * - A moderator who has entered their code sees every item.
 */
final class Items
{
    /** Columns holding times. */
    private const TIMES = ['created_at', 'updated_at', 'deleted_at', 'featured_at'];

    /** Columns holding whole numbers. */
    private const NUMBERS = ['kind_version', 'import_count'];

    /** Live items, which is all anybody signed out sees. */
    public static function live(): Builder
    {
        return DB::table('item')->whereNull('item.deleted_at');
    }

    /** The items a visitor may see. */
    public static function visibleTo(?string $userId, bool $moderator): Builder
    {
        $query = DB::table('item');
        if ($moderator && $userId !== null) {
            return $query;
        }

        return $query->where(function (Builder $visible) use ($userId) {
            $visible->whereNull('item.deleted_at');
            if ($userId !== null) {
                $visible->orWhere('item.author_id', $userId);
            }
        });
    }

    /**
     * The rows of a query, each column in the shape the old data layer gave.
     * Select `container` with {@see containerText()} to get it as text.
     *
     * @return list<array<string, mixed>>
     */
    public static function rows(Builder $query): array
    {
        return $query->get()->map(fn (object $row) => self::row($row))->all();
    }

    /** @return array<string, mixed>|null */
    public static function first(Builder $query): ?array
    {
        $row = $query->first();

        return $row === null ? null : self::row($row);
    }

    /** @return array<string, mixed> */
    public static function row(object $row): array
    {
        $row = Stored::row($row, ['tags'], self::TIMES);
        foreach (self::NUMBERS as $column) {
            if (isset($row[$column])) {
                $row[$column] = (int) $row[$column];
            }
        }
        if (isset($row['container'])) {
            $row['container'] = Values::jsonbText(json_decode((string) $row['container'], false, 512, JSON_THROW_ON_ERROR));
        }
        unset($row['listing_total']);

        return $row;
    }

    /**
     * The summary columns of the items a query keeps, as a list a card or
     * `/api/v1/items` shows.
     *
     * @return list<array<string, mixed>>
     */
    public static function summaries(Builder $query): array
    {
        return self::rows($query->select(self::summaryColumns()));
    }

    /** @return list<string> */
    public static function summaryColumns(): array
    {
        return array_map(fn (string $column) => 'item.'.$column, explode(',', GalleryQuery::ITEM_SUMMARY_COLUMNS));
    }

    /**
     * One page of the live items the filters keep, from row `$start`, with the
     * count of them all.
     *
     * @return array{items: list<array<string, mixed>>, count: int}
     */
    public static function page(Filters $filters, int $start, int $size): array
    {
        $query = GalleryQuery::applyOrder(GalleryQuery::applyFilters(self::live(), $filters), $filters->sort);
        $rows = $query->select(self::summaryColumns())->selectRaw('count(*) over () as listing_total')
            ->offset($start)->limit($size)->get()->all();
        if ($rows !== []) {
            return ['items' => array_map(self::row(...), $rows), 'count' => (int) $rows[0]->listing_total];
        }

        // Past the last page the window has no row to give the count on.
        return ['items' => [], 'count' => $start > 0 ? GalleryQuery::applyFilters(self::live(), $filters)->count() : 0];
    }

    /**
     * The ids of the items a query keeps whose title or description matches
     * a search, as the `search` column of Postgres matched them, until #989.
     *
     * @return list<string>
     */
    public static function searched(Builder $query, string $search): array
    {
        $ids = [];
        foreach ($query->select(['item.id', 'item.title', 'item.description'])->get() as $item) {
            if (TextSearch::matches(TextSearch::vector([$item->title, $item->description]), $search)) {
                $ids[] = (string) $item->id;
            }
        }

        return $ids;
    }

    /**
     * Parts of the containers of these live items, by id, each decoded from
     * the JSON at its path, or null where the path is missing. `$paths` is
     * name => path such as `$.payload.edits`. The parts named in `$objects`
     * keep their objects as `stdClass`.
     *
     * @param  list<string>  $ids
     * @param  array<string, string>  $paths
     * @param  list<string>  $objects
     * @return array<string, array<string, mixed>>
     */
    public static function parts(array $ids, array $paths, array $objects = []): array
    {
        if ($ids === []) {
            return [];
        }
        $query = self::live()->whereIn('item.id', $ids)->select('item.id');
        foreach ($paths as $name => $path) {
            $query->selectRaw(Stored::jsonAt('item.container', $path).' as '.$query->getGrammar()->wrap($name));
        }
        $parts = [];
        foreach ($query->get() as $row) {
            $part = ['id' => (string) $row->id];
            foreach (array_keys($paths) as $name) {
                $part[$name] = $row->{$name} === null ? null : json_decode((string) $row->{$name}, ! in_array($name, $objects, true), 512, JSON_THROW_ON_ERROR);
            }
            $parts[$part['id']] = $part;
        }

        return $parts;
    }

    /**
     * Each game key, map name and kind some live item has, for the gallery's
     * filter chips. This was the `item_facet` view.
     *
     * @return list<array{facet: string, value: string}>
     */
    public static function facets(): array
    {
        $rows = [];
        foreach (['game' => 'game_key', 'map' => 'map_name', 'kind' => 'kind'] as $facet => $column) {
            $values = self::live()->whereNotNull($column)->where($column, '<>', '')->distinct()->pluck($column)->all();
            foreach ($values as $value) {
                $rows[] = ['facet' => $facet, 'value' => (string) $value];
            }
        }

        return $rows;
    }

    /**
     * What Postgres's foreign keys to `auth.users` did to the gallery when an
     * account was deleted: its items and the reports on them go, and it is
     * taken off the reports and featured items it only touched.
     */
    public static function forgetAuthor(string $userId): void
    {
        DB::transaction(function () use ($userId) {
            $items = DB::table('item')->where('author_id', $userId)->pluck('id')->all();
            if ($items !== []) {
                DB::table('report')->whereIn('item_id', $items)->delete();
                DB::table('item')->whereIn('id', $items)->delete();
            }
            DB::table('report')->where('reporter_id', $userId)->update(['reporter_id' => null]);
            DB::table('report')->where('handled_by', $userId)->update(['handled_by' => null]);
            DB::table('item')->where('featured_by', $userId)->update(['featured_by' => null, 'updated_at' => Values::now()]);
        });
    }
}
