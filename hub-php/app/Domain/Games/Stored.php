<?php

namespace App\Domain\Games;

use App\Support\Values;
use Illuminate\Support\Facades\DB;

/**
 * Game catalogue rows read with the query builder, in the shape pages had
 * from the old data layer: JSON columns decoded and times as
 * `2026-11-19T10:00:00.123+00:00`.
 */
final class Stored
{
    /**
     * @param  list<string>  $json  columns holding JSON
     * @param  list<string>  $times  columns holding times
     * @return array<string, mixed>
     */
    public static function row(object $row, array $json = [], array $times = []): array
    {
        $row = (array) $row;
        foreach ($json as $column) {
            if (array_key_exists($column, $row)) {
                $row[$column] = Values::read('json', $row[$column]);
            }
        }
        foreach ($times as $column) {
            if (array_key_exists($column, $row)) {
                $row[$column] = Values::read('ts', $row[$column]);
            }
        }

        return $row;
    }

    /**
     * SQL for the JSON at `$path` inside a JSON column, as JSON text, or null
     * when the path is missing. `$path` is written by the caller, never by a
     * visitor.
     */
    public static function jsonAt(string $column, string $path): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? $column." -> '".$path."'"
            : 'json_extract('.$column.", '".$path."')";
    }
}
