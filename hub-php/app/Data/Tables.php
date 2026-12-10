<?php

namespace App\Data;

use App\Domain\Maps\MapTables;

/**
 * The map, profile and capability tables as Postgres declares them: columns in table order
 * with their types, defaults, foreign keys and check constraints. The local
 * store reads this to answer in PostgREST's shapes and to refuse what Postgres
 * would refuse.
 *
 * Types: `uuid`, `text`, `int`, `bool`, `float` (real), `json` (jsonb and
 * text[]) and `ts` (timestamptz).
 */
final class Tables
{
    /**
     * The map tables (#599). Map packs moved to the query builder in #995,
     * and the maps, their points, credits, author names, download sources,
     * mirror hosts and conflicts in #1010, whose checks are in
     * {@see MapTables}.
     */
    public const MAPS = ['author_alias', 'author_owner', 'map_ownership_request'];

    /**
     * Profiles and capabilities (#601). Items and reports moved to the query
     * builder in #991, so the data client no longer knows them.
     */
    public const ACCOUNTS = ['profile', 'user_capability'];

    /** Primary keys that are not `id`. @var array<string, list<string>> */
    public const PRIMARY_KEYS = [
        'author_alias' => ['from_key'], 'author_owner' => ['key'],
        'profile' => ['user_id'], 'user_capability' => ['user_id', 'capability'],
    ];

    /** @var array<string, array<string, string>> */
    public const COLUMNS = [
        'author_alias' => ['from_key' => 'text', 'to_key' => 'text', 'note' => 'text', 'set_by' => 'uuid', 'set_at' => 'ts'],
        'author_owner' => ['key' => 'text', 'user_id' => 'uuid', 'created_at' => 'ts'],
        'map_ownership_request' => [
            'id' => 'int', 'map_id' => 'uuid', 'author_key' => 'text', 'requested_by' => 'uuid', 'requested_by_name' => 'text',
            'note' => 'text', 'state' => 'text', 'decided_by' => 'uuid', 'decided_at' => 'ts', 'created_at' => 'ts',
        ],
        'profile' => ['user_id' => 'uuid', 'display_name' => 'text', 'created_at' => 'ts', 'updated_at' => 'ts'],
        'user_capability' => ['user_id' => 'uuid', 'capability' => 'text', 'granted_at' => 'ts', 'granted_by' => 'uuid'],
    ];

    /**
     * Foreign keys, child table => [column, parent table, parent column]. An
     * embed follows one of these either way: from the child it is one row or
     * null, from the parent it is a list.
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    public const FOREIGN_KEYS = [];

    /**
     * Column defaults Postgres fills on insert. `now` is the time of the
     * statement and `[]`/`{}` are JSON.
     *
     * @var array<string, array<string, mixed>>
     */
    public const DEFAULTS = [
        'author_alias' => ['set_at' => 'now'],
        'author_owner' => ['created_at' => 'now'],
        'map_ownership_request' => ['state' => 'open', 'created_at' => 'now'],
        // `author_name` defaults to `public.current_author_name()`, filled by Writes.
        'profile' => ['created_at' => 'now', 'updated_at' => 'now'],
        'user_capability' => ['granted_at' => 'now'],
    ];

    /** Tables whose `id` is a uuid Postgres makes with `gen_random_uuid()`. */
    public const UUID_IDS = [];

    /** Tables whose `updated_at` a trigger moves on every update. */
    public const TOUCHED = ['profile'];

    /** @var array<string, list<string>> */
    public const NOT_NULL = [
        'author_alias' => ['from_key', 'to_key', 'set_at'],
        'author_owner' => ['key', 'user_id', 'created_at'],
        'map_ownership_request' => ['requested_by', 'requested_by_name', 'state', 'created_at'],
        'profile' => ['user_id', 'display_name', 'created_at', 'updated_at'],
        'user_capability' => ['user_id', 'capability', 'granted_at'],
    ];

    /**
     * Trimmed length limits from the Postgres check constraints, column =>
     * [min, max]. The constraint is named `<table>_<column>_check`.
     *
     * @var array<string, array<string, array{0: int, 1: int}>>
     */
    public const TRIMMED_LENGTH = [
        'author_alias' => ['from_key' => [1, 256], 'to_key' => [1, 256]],
        'author_owner' => ['key' => [1, 256]],
        'map_ownership_request' => ['author_key' => [1, 256], 'requested_by_name' => [1, 256]],
        'profile' => ['display_name' => [2, 40]],
    ];

    /** Untrimmed length limits, column => max. @var array<string, array<string, int>> */
    public const MAX_LENGTH = [
        'author_alias' => ['note' => 2000],
        'map_ownership_request' => ['note' => 2000],
    ];

    /** Columns limited to a set of values. @var array<string, array<string, list<string>>> */
    public const ONE_OF = [
        'map_ownership_request' => ['state' => ['open', 'approved', 'declined']],
        'user_capability' => ['capability' => ['can_seed_unit_assets', 'can_publish_unreviewed', 'can_moderate', 'can_replace_any_asset']],
    ];

    /** Unique keys, name => columns. @var array<string, array<string, list<string>>> */
    public const UNIQUE = [
        'author_alias' => ['author_alias_pkey' => ['from_key']],
        'author_owner' => ['author_owner_pkey' => ['key']],
        // `profile_display_name_unique`, on the lower cased name, is checked in Writes.
        'profile' => ['profile_pkey' => ['user_id']],
        'user_capability' => ['user_capability_pkey' => ['user_id', 'capability']],
    ];

    /** The tables the local store answers for. */
    public static function handles(string $table): bool
    {
        return isset(self::COLUMNS[$table]);
    }

    /** Whether a table or view belongs to the maps. */
    public static function isMap(string $table): bool
    {
        return in_array($table, self::MAPS, true);
    }

    /** Whether a table holds profiles or capabilities. */
    public static function isAccount(string $table): bool
    {
        return in_array($table, self::ACCOUNTS, true);
    }

    /**
     * A table's foreign keys to other local tables, each [column, parent
     * table, parent column].
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function foreignKeys(string $table): array
    {
        $keys = self::FOREIGN_KEYS[$table] ?? [];

        return $keys === [] || is_array($keys[0]) ? $keys : [$keys];
    }

    /** The columns that pick out one row: `id`, or the table's own primary key. @return list<string> */
    public static function primaryKey(string $table): array
    {
        return self::PRIMARY_KEYS[$table] ?? ['id'];
    }

    /** @return array<string, string> */
    public static function columns(string $table): array
    {
        return self::COLUMNS[$table] ?? throw new LocalException('relation "public.'.$table.'" does not exist', 404, '42P01');
    }

    /**
     * The constraint a row breaks, as Postgres words it, or null when it
     * keeps them all. Not null, trimmed lengths, plain lengths, value sets and
     * the cross column rules the tables declare. `$whole` is false for the
     * changes alone, before they meet the row: cross column rules wait for
     * the whole row.
     *
     * @param  array<string, mixed>  $row
     */
    public static function violation(string $table, array $row, bool $whole = true): ?LocalException
    {
        foreach (self::NOT_NULL[$table] ?? [] as $column) {
            if (array_key_exists($column, $row) && $row[$column] === null) {
                return new LocalException(
                    'null value in column "'.$column.'" of relation "'.$table.'" violates not-null constraint', 400, '23502',
                );
            }
        }
        $check = fn (string $name) => new LocalException(
            'new row for relation "'.$table.'" violates check constraint "'.$name.'"', 400, '23514',
        );
        foreach (self::TRIMMED_LENGTH[$table] ?? [] as $column => [$min, $max]) {
            $value = $row[$column] ?? null;
            if (is_string($value)) {
                $length = mb_strlen(self::btrim($value));
                if ($length < $min || $length > $max) {
                    return $check($table.'_'.$column.'_check');
                }
            }
        }
        foreach (self::MAX_LENGTH[$table] ?? [] as $column => $max) {
            $value = $row[$column] ?? null;
            if (is_string($value) && mb_strlen($value) > $max) {
                return $check($table.'_'.$column.'_check');
            }
        }
        foreach (self::ONE_OF[$table] ?? [] as $column => $allowed) {
            $value = $row[$column] ?? null;
            if ($value !== null && ! in_array($value, $allowed, true)) {
                return $check($table.'_'.$column.'_check');
            }
        }
        if ($whole && ($name = self::mapViolation($table, $row)) !== null) {
            return $check($name);
        }

        return null;
    }

    /**
     * The map tables' other checks, on a whole row. As in Postgres, a check
     * whose columns are null passes.
     *
     * @param  array<string, mixed>  $row
     */
    private static function mapViolation(string $table, array $row): ?string
    {
        $v = fn (string $column) => $row[$column] ?? null;
        switch ($table) {
            case 'author_alias':
                return $v('from_key') !== null && $v('from_key') === $v('to_key') ? 'author_alias_not_self_check' : null;
            case 'map_ownership_request':
                return ($v('map_id') === null) === ($v('author_key') === null) ? 'map_ownership_request_target_check' : null;
        }

        return null;
    }

    /** Postgres `btrim` with no characters given trims spaces only. */
    public static function btrim(string $value): string
    {
        return trim($value, ' ');
    }
}
