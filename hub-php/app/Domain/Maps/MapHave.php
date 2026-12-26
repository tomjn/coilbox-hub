<?php

namespace App\Domain\Maps;

use App\Domain\Assets\Batch;
use App\Domain\Assets\Fields;
use App\Domain\Assets\Js as AssetsJs;

/**
 * The wire shape of the map have check. A client sends
 * the facts it holds for each map and hears which of them the hub still wants.
 * Results are in request order, so a caller zips by index.
 */
final class MapHave
{
    public const FORMAT = 'coilbox-hub-map-have';

    public const VERSION = 1;

    private const KEY_FIELDS = ['map_name', 'source_hash', 'catalog_version'];

    public static function maxKeys(): int
    {
        return Catalog::caps()['haveKeys'];
    }

    /**
     * Strict, like the asset check: an unknown field on the body or on any key
     * is a 400, because an ignored misspelling would read as a missing corpus.
     * Over the limit is a 413, since the fix is to split the batch.
     *
     * @return array{ok: true, keys: list<array{mapName: string, sourceHash: string, catalogVersion: int}>}|array{ok: false, error: string, status: int}
     */
    public static function parse(mixed $body): array
    {
        // One canonical name is one archive, so a name twice is a client
        // that has misread its own map list, whatever hash each carries.
        return Batch::parse($body, self::maxKeys(), self::parseKey(...), fn (array $key) => $key['mapName']);
    }

    /**
     * Missing when the hub has no row. Changed when the archive differs, or when
     * the same archive was read by a newer extraction. Have otherwise, so an old
     * build never talks the catalog backwards.
     *
     * @param  array{mapName: string, sourceHash: string, catalogVersion: int}  $key
     * @param  array<string, array{sourceHash: string, catalogVersion: int}>  $held
     */
    public static function status(array $key, array $held): string
    {
        $stored = $held[$key['mapName']] ?? null;
        if ($stored === null) {
            return 'missing';
        }
        if ($stored['sourceHash'] !== $key['sourceHash']) {
            return 'changed';
        }

        return $key['catalogVersion'] > $stored['catalogVersion'] ? 'changed' : 'have';
    }

    /**
     * @param  list<array{mapName: string, sourceHash: string, catalogVersion: int}>  $keys
     * @param  array<string, array{sourceHash: string, catalogVersion: int}>  $held
     * @return array{format: string, version: int, results: list<array{map_name: string, status: string}>}
     */
    public static function body(array $keys, array $held): array
    {
        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'results' => array_map(fn (array $key) => ['map_name' => $key['mapName'], 'status' => self::status($key, $held)], $keys),
        ];
    }

    /** @return array{ok: true, value: array{mapName: string, sourceHash: string, catalogVersion: int}}|array{ok: false, error: string} */
    private static function parseKey(mixed $value): array
    {
        if (! Js::isRecord($value)) {
            return ['ok' => false, 'error' => 'must be a JSON object.'];
        }
        $extra = AssetsJs::unknownField($value, self::KEY_FIELDS);
        if ($extra !== null) {
            return ['ok' => false, 'error' => 'unknown field: '.$extra];
        }

        $mapName = Fields::text($value, 'map_name');
        if (! $mapName['ok']) {
            return $mapName;
        }
        $sourceHash = Fields::text($value, 'source_hash');
        if (! $sourceHash['ok']) {
            return $sourceHash;
        }

        $catalogVersion = $value->catalog_version ?? null;
        if (! Js::isInteger($catalogVersion) || $catalogVersion < 1) {
            return ['ok' => false, 'error' => '`catalog_version` is required and must be an integer of 1 or more.'];
        }

        return ['ok' => true, 'value' => ['mapName' => $mapName['value'], 'sourceHash' => $sourceHash['value'], 'catalogVersion' => $catalogVersion]];
    }
}
