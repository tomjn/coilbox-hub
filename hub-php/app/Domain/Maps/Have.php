<?php

namespace App\Domain\Maps;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The database half of the map have check, `lib/maps/have.ts`: what facts the
 * hub already holds under each name. Only `source_hash` and `catalog_version`
 * decide a status, so only those are read.
 */
final class Have
{
    /** Names per query, so one long request does not become one huge statement. */
    public const NAMES_PER_QUERY = 100;

    /**
     * Keyed on the name exactly as stored. A name with no row is absent. Null
     * when a read fails, which the route answers with a 503.
     *
     * @param  list<string>  $mapNames
     * @return array<string, array{sourceHash: string, catalogVersion: int}>|null
     */
    public static function fetch(array $mapNames): ?array
    {
        $held = [];
        try {
            foreach (array_chunk($mapNames, self::NAMES_PER_QUERY) as $chunk) {
                $rows = DB::table('map')->whereIn('map_name', $chunk)->get(['map_name', 'source_hash', 'catalog_version']);
                foreach ($rows as $row) {
                    $held[(string) $row->map_name] = ['sourceHash' => (string) $row->source_hash, 'catalogVersion' => (int) $row->catalog_version];
                }
            }
        } catch (QueryException) {
            return null;
        }

        return $held;
    }
}
