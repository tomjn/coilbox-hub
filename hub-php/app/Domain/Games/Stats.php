<?php

namespace App\Domain\Games;

/**
 * What a unit's stats say, in the words a page prints, as `lib/games/stats.ts`
 * (#227).
 *
 * The stats blob is whatever the extraction measured, schemaless by design.
 * This prints the keys it has been told about in the words players use, and
 * prints everything else rather than hiding it, its key split into words.
 *
 * A JSON object and an empty JSON list both decode to an empty PHP array, so an
 * empty value prints as `[]` here.
 */
final class Stats
{
    /**
     * The keys with names of their own, in reading order. A player asks what it
     * costs and how hard it dies first, so those lead. Everything else follows
     * alphabetically.
     */
    private const KNOWN = [
        'health' => 'Health',
        'metalCost' => 'Metal cost',
        'energyCost' => 'Energy cost',
        'buildTime' => 'Build time',
        'sightDistance' => 'Sight range',
        'maxVelocity' => 'Top speed',
    ];

    /**
     * The name a stat is printed under. An unknown key reads as words, so
     * `energyMake` and `energy_make` both print as "Energy make". A word in
     * capitals stays in capitals, so `maxHP` prints as "Max HP".
     */
    public static function statLabel(string $key): string
    {
        if (isset(self::KNOWN[$key])) {
            return self::KNOWN[$key];
        }
        $spaced = (string) preg_replace(['/([a-z0-9])([A-Z])/', '/([A-Z]+)([A-Z][a-z])/', '/[_\s]+/'], ['$1 $2', '$1 $2', ' '], $key);
        $words = array_map(
            fn (string $word) => strlen($word) > 1 && ctype_upper($word) ? $word : strtolower($word),
            array_values(array_filter(explode(' ', $spaced), fn (string $word) => $word !== '')),
        );

        return $words === [] ? $key : ucfirst(implode(' ', $words));
    }

    /**
     * One row of the table: the key in reading order, then everything else
     * alphabetically.
     *
     * @param  array<array-key, mixed>  $stats
     * @return list<array{key: string, label: string}>
     */
    public static function statRows(array $stats): array
    {
        $rows = [];
        foreach (self::KNOWN as $key => $label) {
            if (array_key_exists($key, $stats)) {
                $rows[] = ['key' => $key, 'label' => $label];
            }
        }
        $rest = [];
        foreach (array_keys($stats) as $key) {
            $key = (string) $key;
            if (! isset(self::KNOWN[$key])) {
                $rest[] = $key;
            }
        }
        foreach (Js::sortCodeUnits($rest) as $key) {
            $rows[] = ['key' => $key, 'label' => self::statLabel($key)];
        }

        return $rows;
    }

    /**
     * One value as a cell prints it. Absent stays absent, as a dash, because
     * zero would claim the unit cannot take a hit. Numbers carry thousands
     * separators, a flag reads as yes or no, and structures print as compact
     * JSON. A number or flag the catalog holds as a string prints the same as
     * the real one, so two values {@see statValueChanged()} calls the same
     * always look the same.
     */
    public static function formatStatValue(mixed $value): string
    {
        $plain = self::plain($value);

        return match (true) {
            is_bool($value), $plain === 'true', $plain === 'false' => $plain === 'true' ? 'Yes' : 'No',
            is_int($value), is_float($value), is_string($value) => self::grouped($plain),
            default => $plain,
        };
    }

    /**
     * Whether two releases' values for one stat differ. Two values are the same
     * when their plain forms match, so 10 and "10" are the same.
     */
    public static function statValueChanged(mixed $left, mixed $right): bool
    {
        return self::plain($left) !== self::plain($right);
    }

    /**
     * How far a number moved from left to right, signed and grouped, such as
     * "+1,500". Null when either side is not a number or nothing moved.
     */
    public static function statDelta(mixed $left, mixed $right): ?string
    {
        $number = fn (mixed $value) => is_int($value) || is_float($value) || (is_string($value) && is_numeric($value));
        if (! $number($left) || ! $number($right)) {
            return null;
        }
        $delta = $right - $left;
        if ($delta == 0) {
            return null;
        }
        // Whole numbers subtract exactly. Otherwise round to the most decimal
        // places either side was written with, so 0.3 - 0.1 prints 0.2 and not
        // a tail of float noise, and no real digit is lost.
        if (is_float($delta)) {
            $places = max(self::places($left), self::places($right));
            if ($places !== null) {
                $delta = round($delta, $places);
            }
        }

        return ($delta > 0 ? '+' : '-').self::grouped(Js::number(abs($delta)));
    }

    /**
     * The rows for two stat blobs: every key either side carries, in reading
     * order, with both values formatted and the ones that differ marked.
     *
     * @param  array<array-key, mixed>  $left
     * @param  array<array-key, mixed>  $right
     * @return list<array{key: string, label: string, left: string, right: string, changed: bool, leftValue: mixed, rightValue: mixed}>
     */
    public static function compareStatRows(array $left, array $right): array
    {
        return array_map(fn (array $row) => [
            'key' => $row['key'],
            'label' => $row['label'],
            'left' => self::formatStatValue($left[$row['key']] ?? null),
            'right' => self::formatStatValue($right[$row['key']] ?? null),
            'changed' => self::statValueChanged($left[$row['key']] ?? null, $right[$row['key']] ?? null),
            'leftValue' => $left[$row['key']] ?? null,
            'rightValue' => $right[$row['key']] ?? null,
        ], self::statRows($left + $right));
    }

    /**
     * The rows of a tabular stat value, or null when one does not apply. A
     * weapons summary is a list of records. Anything else stays with
     * {@see formatStatValue()}.
     *
     * @return list<array<string, mixed>>|null
     */
    public static function tabularStatRows(mixed $value): ?array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === []) {
            return null;
        }
        foreach ($value as $item) {
            // An empty array is an empty record, as it decodes from `{}`.
            if (! is_array($item) || (array_is_list($item) && $item !== [])) {
                return null;
            }
        }

        // Records with no fields at all would draw a table with no columns, so
        // they keep their JSON.
        return self::tabularColumns($value) === [] ? null : $value;
    }

    /**
     * The records each side of a changed list holds that the other does not.
     * Null when either side is not a list of records, or when the two hold the
     * same records in another order, so nothing differs to pick out and the
     * caller shows both lists whole.
     *
     * @return array{left: list<array<string, mixed>>, right: list<array<string, mixed>>}|null
     */
    public static function differingRecords(mixed $left, mixed $right): ?array
    {
        $leftRows = self::tabularStatRows($left);
        $rightRows = self::tabularStatRows($right);
        if ($leftRows === null || $rightRows === null) {
            return null;
        }
        $key = fn (array $record): string => self::json($record);
        $leftKeys = array_map($key, $leftRows);
        $rightKeys = array_map($key, $rightRows);
        // Each record on the other side cancels one matching record here, so a
        // record repeated more often on one side still shows its extra copies.
        $only = function (array $rows, array $keys, array $other): array {
            $spare = array_count_values($other);
            $only = [];
            foreach ($rows as $at => $row) {
                if (($spare[$keys[$at]] ?? 0) > 0) {
                    $spare[$keys[$at]]--;

                    continue;
                }
                $only[] = $row;
            }

            return $only;
        };
        $leftOnly = $only($leftRows, $leftKeys, $rightKeys);
        $rightOnly = $only($rightRows, $rightKeys, $leftKeys);

        return $leftOnly === [] && $rightOnly === [] ? null : ['left' => $leftOnly, 'right' => $rightOnly];
    }

    /**
     * Every column these rows carry, in first-appearance order.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<string>
     */
    public static function tabularColumns(array $rows): array
    {
        $columns = [];
        foreach ($rows as $row) {
            foreach (array_keys($row) as $key) {
                $key = (string) $key;
                if (! in_array($key, $columns, true)) {
                    $columns[] = $key;
                }
            }
        }

        return $columns;
    }

    /**
     * How many decimal places a number is written with, or null when it is
     * written with an exponent and the count would mean nothing.
     */
    private static function places(int|float|string $value): ?int
    {
        $written = is_string($value) ? trim($value) : Js::number($value);
        if (str_contains(strtolower($written), 'e')) {
            return null;
        }
        $point = strpos($written, '.');

        return $point === false ? 0 : strlen($written) - $point - 1;
    }

    /** A value as the catalog holds it, for telling two apart. */
    private static function plain(mixed $value): string
    {
        return match (true) {
            $value === null => '-',
            is_string($value) => $value,
            is_int($value), is_float($value) => Js::number($value),
            is_bool($value) => $value ? 'true' : 'false',
            default => self::json($value),
        };
    }

    /**
     * "75000" as "75,000". Exponent forms such as "1e+21", and text that only
     * looks like a number such as "0123", stay as they are.
     */
    private static function grouped(string $number): string
    {
        if (! preg_match('/^(-?)(0|[1-9]\d*)(\.\d+)?$/', $number, $parts)) {
            return $number;
        }

        return $parts[1].strrev(implode(',', str_split(strrev($parts[2]), 3))).($parts[3] ?? '');
    }

    /** `JSON.stringify` of a decoded value, numbers written the way JavaScript writes them. */
    private static function json(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return Js::number($value);
        }
        if (is_string($value)) {
            return Js::stringify($value);
        }
        if (array_is_list($value)) {
            return '['.implode(',', array_map(self::json(...), $value)).']';
        }
        $parts = [];
        foreach ($value as $key => $item) {
            $parts[] = Js::stringify((string) $key).':'.self::json($item);
        }

        return '{'.implode(',', $parts).'}';
    }
}
