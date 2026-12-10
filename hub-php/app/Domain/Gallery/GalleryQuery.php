<?php

namespace App\Domain\Gallery;

use App\Domain\Container\Container;
use App\Domain\Skins\Skins;
use App\Domain\Widgets\Widgets;
use App\Support\TextOrder;
use Illuminate\Database\Query\Builder;

/**
 * How a gallery listing reads the database, the PHP side of the Next app's
 * `lib/gallery/query.ts`. The `/gallery` page and `GET /api/v1/items` both
 * build their query through {@see applyFilters()} and {@see applyOrder()} so
 * the two never filter or sort differently.
 */
final class GalleryQuery
{
    /** How many fit on a page. */
    public const PAGE_SIZE = 24;

    /** A break in a pager's run of numbers, drawn as an ellipsis. */
    public const PAGE_GAP = 'gap';

    /** How many pages either side of the current one a pager always offers. */
    private const AROUND = 2;

    /** JavaScript's `Number.MAX_SAFE_INTEGER`, the bound the Next app pages within. */
    private const MAX_SAFE_INTEGER = 9007199254740991;

    /** The container is left out on purpose: it is the largest column and no card reads it. */
    public const ITEM_SUMMARY_COLUMNS = 'id,kind,mode,title,description,game_name,game_key,map_name,tags,author_name,author_id,created_at,featured_at';

    public const SORT_ORDERS = ['newest', 'title'];

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    /**
     * The highest page whose first row number is still a safe integer in
     * JavaScript, so a page number the Next app refused is refused here too.
     */
    public static function maxPage(int $pageSize): int
    {
        return intdiv(self::MAX_SAFE_INTEGER, $pageSize);
    }

    /** A page number from a query string, or null when it is not one: not a number, below one, or past {@see maxPage()}. */
    public static function parsePage(?string $value, int $pageSize): ?int
    {
        $page = self::parseInt($value);

        return $page !== null && $page > 0 && $page <= self::maxPage($pageSize) ? (int) $page : null;
    }

    /** A positive number that {@see parsePage()} refuses only for being too large. */
    public static function isPageTooLarge(?string $value, int $pageSize): bool
    {
        $page = self::parseInt($value);

        return $page !== null && $page > 0 && self::parsePage($value, $pageSize) === null;
    }

    /**
     * The pages a numbered pager offers: the first, the last, and a short run
     * around the current one, with a gap only where pages are really missing.
     *
     * @return list<int|string>
     */
    public static function pageNumbers(int $current, int $lastPage): array
    {
        $last = max(1, $lastPage);
        $page = min($last, max(1, $current));

        $wanted = [1 => true, $last => true];
        for ($near = $page - self::AROUND; $near <= $page + self::AROUND; $near++) {
            if ($near >= 1 && $near <= $last) {
                $wanted[$near] = true;
            }
        }
        $numbers = array_keys($wanted);
        sort($numbers);

        $steps = [];
        $previous = 0;
        foreach ($numbers as $number) {
            if ($previous && $number - $previous > 1) {
                $steps[] = self::PAGE_GAP;
            }
            $steps[] = $number;
            $previous = $number;
        }

        return $steps;
    }

    /** @return array{column: string, ascending: bool} */
    public static function orderBy(string $sort): array
    {
        return $sort === 'title'
            ? ['column' => 'title', 'ascending' => true]
            : ['column' => 'created_at', 'ascending' => false];
    }

    /**
     * Featured first, then the reader's order, then the id so paging never
     * shows one item twice. Featured items go first because their
     * `featured_at` is set: a descending column would otherwise put the nulls
     * first in Postgres and last in MariaDB. Titles sort as {@see TextOrder}
     * gives them. `$query` reads `item`.
     */
    public static function applyOrder(Builder $query, string $sort): Builder
    {
        $query->orderByRaw('item.featured_at is null')->orderByDesc('item.featured_at');
        $sort === 'title' ? TextOrder::orderBy($query, 'item.title') : $query->orderByDesc('item.created_at');

        return $query->orderBy('item.id');
    }

    /**
     * Read filters out of the query string. Forgiving on purpose: anything
     * unrecognised is dropped, so a typo in a shared link shows an unfiltered
     * gallery rather than an error.
     *
     * @param  array<string, string|list<string>|null>  $params
     */
    public static function parseFilters(array $params): Filters
    {
        $sort = self::one($params['sort'] ?? null);

        return new Filters(
            kind: array_values(array_filter(self::many($params['kind'] ?? null), fn ($k) => in_array($k, [...Container::GALLERY_KINDS, Widgets::KIND, Skins::KIND], true))),
            game: self::one($params['game'] ?? null),
            map: self::one($params['map'] ?? null),
            tag: array_map(mb_strtolower(...), self::many($params['tag'] ?? null)),
            author: self::many($params['author'] ?? null),
            // Anything that is not a uuid is dropped. Postgres would reject it
            // for a uuid column and fail the whole page.
            account: array_values(array_filter(
                array_map(strtolower(...), self::many($params['account'] ?? null)),
                fn ($id) => preg_match(self::UUID, $id) === 1,
            )),
            q: self::one($params['q'] ?? null),
            sort: $sort !== null && in_array($sort, self::SORT_ORDERS, true) ? $sort : 'newest',
            page: self::parsePage(self::one($params['page'] ?? null), self::PAGE_SIZE) ?? 1,
        );
    }

    /**
     * The same filter chain everywhere a listing is built. More than one
     * value for `kind`, `tag`, `author` or `account` always means "any of
     * these". `$query` reads `item`.
     */
    public static function applyFilters(Builder $query, Filters $filters): Builder
    {
        if ($filters->kind !== []) {
            $query->whereIn('item.kind', $filters->kind);
        }
        // The grouping key, not the display name (#50). A display name can be
        // an archive name no other row shares.
        if ($filters->game !== null) {
            $query->where('item.game_key', $filters->game);
        }
        if ($filters->map !== null) {
            $query->where('item.map_name', $filters->map);
        }
        if ($filters->tag !== []) {
            $query->where(function (Builder $any) use ($filters) {
                foreach ($filters->tag as $tag) {
                    $any->orWhereJsonContains('item.tags', $tag);
                }
            });
        }
        if ($filters->author !== []) {
            $query->whereIn('item.author_name', $filters->author);
        }
        if ($filters->account !== []) {
            $query->whereIn('item.author_id', $filters->account);
        }
        // Searched last, over what the other filters keep.
        if ($filters->q !== null) {
            $query->whereIn('item.id', Items::searched(clone $query, $filters->q));
        }

        return $query;
    }

    /**
     * A gallery link that keeps the current filters and changes some. A
     * filter change goes back to the first page, a page change keeps the rest.
     *
     * @param  array<string, mixed>  $change
     */
    public static function filterHref(Filters $current, array $change): string
    {
        $next = $current->with($change);
        $pairs = [];
        foreach ($next->kind as $kind) {
            $pairs[] = ['kind', $kind];
        }
        if ($next->game !== null && $next->game !== '') {
            $pairs[] = ['game', $next->game];
        }
        if ($next->map !== null && $next->map !== '') {
            $pairs[] = ['map', $next->map];
        }
        foreach ($next->tag as $tag) {
            $pairs[] = ['tag', $tag];
        }
        foreach ($next->author as $author) {
            $pairs[] = ['author', $author];
        }
        foreach ($next->account as $account) {
            $pairs[] = ['account', $account];
        }
        if ($next->q !== null && $next->q !== '') {
            $pairs[] = ['q', $next->q];
        }
        if ($next->sort !== 'newest') {
            $pairs[] = ['sort', $next->sort];
        }
        if ($next->page > 1 && array_key_exists('page', $change)) {
            $pairs[] = ['page', (string) $next->page];
        }

        $query = self::queryString($pairs);

        return $query !== '' ? '/gallery?'.$query : '/gallery';
    }

    /**
     * `URLSearchParams.toString()`: form encoding, spaces as `+`, and `*`
     * left alone where PHP's `urlencode` would escape it.
     *
     * @param  list<array{0: string, 1: string}>  $pairs
     */
    public static function queryString(array $pairs): string
    {
        $encode = fn (string $s) => str_replace('%2A', '*', urlencode($s));

        return implode('&', array_map(fn ($pair) => $encode($pair[0]).'='.$encode($pair[1]), $pairs));
    }

    /** JavaScript's `Number.parseInt(value, 10)` as far as a page number needs: the leading integer, or null. */
    private static function parseInt(?string $value): ?float
    {
        if ($value === null || ! preg_match('/^\s*([+-]?)(\d+)/u', $value, $m)) {
            return null;
        }

        return (float) ($m[1].$m[2]);
    }

    /** @param string|list<string>|null $value */
    private static function one(string|array|null $value): ?string
    {
        $first = is_array($value) ? ($value[0] ?? null) : $value;
        if ($first === null) {
            return null;
        }
        $trimmed = Container::trim($first);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * Every value given for a repeatable filter, trimmed, without blanks, each once.
     *
     * @param  string|list<string>|null  $value
     * @return list<string>
     */
    private static function many(string|array|null $value): array
    {
        $values = is_array($value) ? $value : ($value === null ? [] : [$value]);
        $seen = [];
        foreach ($values as $raw) {
            $trimmed = Container::trim($raw);
            if ($trimmed !== '' && ! in_array($trimmed, $seen, true)) {
                $seen[] = $trimmed;
            }
        }

        return $seen;
    }
}
