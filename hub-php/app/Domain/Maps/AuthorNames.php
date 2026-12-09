<?php

namespace App\Domain\Maps;

use App\Support\TextOrder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The people maps credit, by their key after any merge, as the old
 * `author_spelling`, `author_display_name` and `author_map_count` views gave
 * them. Each read takes only the keys or maps it is asked about.
 *
 * An alias resolves once and stops ({@see Authors::resolve}), so a credit's
 * key is `coalesce(author_alias.to_key, map_author.key)`.
 */
final class AuthorNames
{
    /** The SQL for a credit's key after any merge. */
    private const KEY = 'coalesce(aa.to_key, ma.key)';

    /**
     * Where the aliases point, from key to key: of the keys given, or of every key.
     *
     * @param  list<string>|null  $from
     * @return array<string, string>
     */
    public static function aliases(?array $from = null): array
    {
        $query = DB::table('author_alias');
        if ($from !== null) {
            if ($from === []) {
                return [];
            }
            $query->whereIn('from_key', array_values(array_unique($from)));
        }

        return array_map('strval', $query->pluck('to_key', 'from_key')->all());
    }

    /**
     * Each map's people, in credit order: one key per person, at their first credit.
     *
     * @param  list<string>  $mapIds
     * @return array<string, list<string>>
     */
    public static function ofMaps(array $mapIds): array
    {
        if ($mapIds === []) {
            return [];
        }
        $first = [];
        $rows = self::credits()->whereIn('ma.map_id', array_values(array_unique($mapIds)))
            ->orderBy('ma.credit_index')->get(['ma.map_id', DB::raw(self::KEY.' as author_key'), 'ma.credit_index']);
        foreach ($rows as $row) {
            $first[(string) $row->map_id][(string) $row->author_key] ??= (int) $row->credit_index;
        }
        $keys = [];
        foreach ($first as $mapId => $credits) {
            asort($credits);
            $keys[$mapId] = array_map('strval', array_keys($credits));
        }

        return $keys;
    }

    /**
     * Each key's spellings and how often each is credited. A key no map credits has none.
     *
     * @param  list<string>  $keys
     * @return list<array{key: string, raw: string, credits: int}>
     */
    public static function spellings(array $keys): array
    {
        if ($keys === []) {
            return [];
        }
        $rows = self::credits()->whereIn(DB::raw(self::KEY), array_values(array_unique($keys)))
            ->groupBy(DB::raw(self::KEY), 'ma.raw')
            ->get([DB::raw(self::KEY.' as author_key'), 'ma.raw', DB::raw('count(*) as credits')]);

        return array_map(fn (object $row) => ['key' => (string) $row->author_key, 'raw' => (string) $row->raw, 'credits' => (int) $row->credits], $rows->all());
    }

    /**
     * The name each key is shown under: the one a moderator chose, or else its
     * most credited spelling. A key no map credits has no name.
     *
     * @param  list<string>  $keys
     * @return array<string, string>
     */
    public static function displayNames(array $keys): array
    {
        $best = [];
        foreach (self::spellings($keys) as $spelling) {
            $held = $best[$spelling['key']] ?? null;
            if ($held === null || $spelling['credits'] > $held['credits']
                || ($spelling['credits'] === $held['credits'] && TextOrder::compare($spelling['raw'], $held['raw']) < 0)) {
                $best[$spelling['key']] = $spelling;
            }
        }
        if ($best === []) {
            return [];
        }
        $chosen = DB::table('author_name')->whereIn('key', array_keys($best))->pluck('name', 'key')->all();
        $names = [];
        foreach ($best as $key => $spelling) {
            $names[(string) $key] = (string) ($chosen[$key] ?? $spelling['raw']);
        }

        return $names;
    }

    /**
     * Keys with their shown name and how many maps credit them, the busiest
     * first and the key breaking ties. Only keys matching a `like` pattern
     * when one is given, matched without case, and only the keys given when
     * a list is given.
     *
     * @param  list<string>|null  $keys
     * @return list<array{key: string, name: string, maps: int}>
     */
    public static function mapCounts(?string $pattern, ?array $keys, int $limit): array
    {
        if ($keys === []) {
            return [];
        }
        $query = self::credits()->groupBy(DB::raw(self::KEY))
            ->select(DB::raw(self::KEY.' as author_key'), DB::raw('count(distinct ma.map_id) as maps'));
        if ($pattern !== null) {
            // A backslash escapes `%` and `_`, as it does in MariaDB. SQLite has no escape character unless told.
            $escape = DB::connection()->getDriverName() === 'sqlite' ? " escape '\\'" : '';
            $query->whereRaw('lower('.self::KEY.') like lower(?)'.$escape, [$pattern]);
        }
        if ($keys !== null) {
            $query->whereIn(DB::raw(self::KEY), array_values(array_unique($keys)));
        }
        $rows = TextOrder::orderBy($query->orderByDesc('maps'), self::KEY)->limit($limit)->get()->all();
        $names = self::displayNames(array_map(fn (object $row) => (string) $row->author_key, $rows));

        return array_map(fn (object $row) => [
            'key' => (string) $row->author_key, 'name' => $names[(string) $row->author_key] ?? '', 'maps' => (int) $row->maps,
        ], $rows);
    }

    /** Every credit with the alias its key may have. */
    private static function credits(): Builder
    {
        return DB::table('map_author as ma')->leftJoin('author_alias as aa', 'aa.from_key', '=', 'ma.key');
    }
}
