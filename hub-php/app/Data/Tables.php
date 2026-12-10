<?php

namespace App\Data;

use App\Domain\Maps\MapTables;

/**
 * The map tables as Postgres declares them: columns in table order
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
     * {@see MapTables}. Author aliases, author owners and ownership requests
     * moved in #1011, so the client knows no table now.
     */
    public const MAPS = [];

    /** Primary keys that are not `id`. @var array<string, list<string>> */
    public const PRIMARY_KEYS = [];

    /** @var array<string, array<string, string>> */
    public const COLUMNS = [];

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
    public const DEFAULTS = [];

    /** Tables whose `id` is a uuid Postgres makes with `gen_random_uuid()`. */
    public const UUID_IDS = [];

    /** Tables whose `updated_at` a trigger moves on every update. */
    public const TOUCHED = [];

    /** @var array<string, list<string>> */
    public const NOT_NULL = [];

    /**
     * Trimmed length limits from the Postgres check constraints, column =>
     * [min, max]. The constraint is named `<table>_<column>_check`.
     *
     * @var array<string, array<string, array{0: int, 1: int}>>
     */
    public const TRIMMED_LENGTH = [];

    /** Untrimmed length limits, column => max. @var array<string, array<string, int>> */
    public const MAX_LENGTH = [];

    /** Columns limited to a set of values. @var array<string, array<string, list<string>>> */
    public const ONE_OF = [];

    /** Unique keys, name => columns. @var array<string, array<string, list<string>>> */
    public const UNIQUE = [];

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

        return null;
    }

    /** Postgres `btrim` with no characters given trims spaces only. */
    public static function btrim(string $value): string
    {
        return trim($value, ' ');
    }
}
