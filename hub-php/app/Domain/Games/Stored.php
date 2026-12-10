<?php

namespace App\Domain\Games;

use App\Support\Dates;
use Illuminate\Support\Facades\DB;

/**
 * Game catalogue rows read with the query builder, in the shape pages use:
 * JSON columns decoded and times as Carbon.
 */
final class Stored
{
    /**
     * @param  list<string>  $json  columns holding JSON
     * @param  list<string>  $times  columns holding times, given as Carbon
     * @return array<string, mixed>
     */
    public static function row(object $row, array $json = [], array $times = []): array
    {
        $row = (array) $row;
        foreach ($json as $column) {
            if (array_key_exists($column, $row)) {
                $row[$column] = $row[$column] === null ? null : json_decode((string) $row[$column], true, 512, JSON_THROW_ON_ERROR);
            }
        }
        foreach ($times as $column) {
            if (array_key_exists($column, $row)) {
                $row[$column] = Dates::stored($row[$column]);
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
