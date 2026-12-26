<?php

namespace App\Support;

use Collator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Text in the order Supabase's `en_US.UTF-8` collation gave, which pages and
 * the API still sort names and keys by.
 */
final class TextOrder
{
    /** Two texts compared in PHP. Only equal text compares equal. */
    public static function compare(string $a, string $b): int
    {
        static $collator = null;
        $collator ??= new Collator('en_US');

        return $collator->compare($a, $b) ?: strcmp($a, $b);
    }

    /**
     * A query ordered by a text column the way {@see compare} orders it.
     * MariaDB's UCA 14 collation with accents and case gives the same order,
     * and the bytes settle texts it calls equal. SQLite, which tests run on,
     * has no such collation, so it is given {@see compare}. The column is SQL,
     * so it can be an expression.
     */
    public static function orderBy(Builder $query, string $column): Builder
    {
        $connection = DB::connection();
        $collation = 'utf8mb4_uca1400_as_cs';
        if ($connection->getDriverName() === 'sqlite') {
            $collation = 'hub_text';
            $connection->getPdo()->sqliteCreateCollation($collation, self::compare(...));
        }

        return $query->orderByRaw($column.' collate '.$collation)->orderByRaw($column);
    }
}
