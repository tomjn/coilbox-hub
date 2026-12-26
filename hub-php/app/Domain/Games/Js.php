<?php

namespace App\Domain\Games;

use App\Domain\Maps\Facts;
use App\Domain\Maps\Js as MapsJs;
use Collator;

/**
 * The few JavaScript string rules the games code was defined
 * against. PHP's own `trim`, `strlen` and `sort`
 * differ from JavaScript's in ways a digest or a length check notices.
 * {@see MapsJs} has the number rule and
 * {@see Facts::canonicalJson()} the canonical JSON.
 */
final class Js
{
    /** JavaScript's `String.prototype.trim`: Unicode white space and line terminators, not only ASCII. */
    public static function trim(string $value): string
    {
        // Not `\s`, which also takes U+0085 and U+180E.
        $space = '[\t\n\x{0B}\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]';

        return (string) preg_replace('/^'.$space.'+|'.$space.'+$/u', '', $value);
    }

    /** JavaScript's `.length`: UTF-16 code units. */
    public static function length(string $value): int
    {
        return intdiv(strlen((string) mb_convert_encoding($value, 'UTF-16LE', 'UTF-8')), 2);
    }

    /** `toLowerCase()`. */
    public static function lower(string $value): string
    {
        return mb_strtolower($value, 'UTF-8');
    }

    /** `Array.prototype.sort()` with no comparator: UTF-16 code unit order. */
    public static function compareCodeUnits(string $left, string $right): int
    {
        return strcmp(
            (string) mb_convert_encoding($left, 'UTF-16BE', 'UTF-8'),
            (string) mb_convert_encoding($right, 'UTF-16BE', 'UTF-8'),
        ) <=> 0;
    }

    /** @param list<string> $values @return list<string> */
    public static function sortCodeUnits(array $values): array
    {
        usort($values, self::compareCodeUnits(...));

        return $values;
    }

    /** `left.localeCompare(right)` in the English locale. */
    public static function localeCompare(string $left, string $right): int
    {
        static $collator = null;
        $collator ??= new Collator('en');

        return (int) $collator->compare($left, $right) <=> 0;
    }

    /** `encodeURIComponent`, which leaves `!'()*` alone where `rawurlencode` does not. */
    public static function encodeURIComponent(string $value): string
    {
        return strtr(rawurlencode($value), ['%21' => '!', '%27' => "'", '%28' => '(', '%29' => ')', '%2A' => '*']);
    }

    /** `decodeURIComponent`, or null where JavaScript would throw. */
    public static function decodeURIComponent(string $value): ?string
    {
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $value)) {
            return null;
        }
        $decoded = rawurldecode($value);

        return mb_check_encoding($decoded, 'UTF-8') ? $decoded : null;
    }

    /** `new Intl.ListFormat("en", { type: "disjunction" })`: "a", "a or b", "a, b, or c". */
    public static function listFormat(array $items): string
    {
        $count = count($items);
        if ($count === 0) {
            return '';
        }
        if ($count === 1) {
            return (string) $items[0];
        }
        if ($count === 2) {
            return $items[0].' or '.$items[1];
        }

        return implode(', ', array_slice($items, 0, -1)).', or '.$items[$count - 1];
    }

    /**
     * `JSON.stringify` for one string or number. Numbers come out the way
     * JavaScript writes a double: `890` for 890.0, `1e+21`, `1e-7`, `0.000001`.
     */
    public static function stringify(mixed $value): string
    {
        if (is_int($value) || is_float($value)) {
            return MapsJs::number($value);
        }

        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);
    }
}
