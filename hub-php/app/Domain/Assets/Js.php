<?php

namespace App\Domain\Assets;

use App\Domain\Maps\Js as MapsJs;
use stdClass;

/**
 * How the asset routes read the fields of a JSON object.
 */
final class Js
{
    /** The first key not in `$allowed`, or null. @param list<string> $allowed */
    public static function unknownField(stdClass $record, array $allowed): ?string
    {
        foreach (MapsJs::keys($record) as $key) {
            if (! in_array($key, $allowed, true)) {
                return $key;
            }
        }

        return null;
    }

    /** A property, or null when absent. It cannot tell a missing field from a null one, so use `property_exists()` for that. */
    public static function get(stdClass $record, string $field): mixed
    {
        return property_exists($record, $field) ? $record->{$field} : null;
    }
}
