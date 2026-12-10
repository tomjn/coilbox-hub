<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Exception;

/**
 * Dates as people read them: the day in British order and in UTC, so every reader and the server agree.
 * The relative form ("3 days ago") is drawn in the browser, which knows the
 * time now.
 */
final class Dates
{
    /** `Intl` writes September as "Sept" in en-GB, and the rest as PHP does. */
    private const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sept', 'Oct', 'Nov', 'Dec'];

    /** "9 Aug 2026", or "9 Aug 2026, 16:49" with the time. Empty when the value is not a date. */
    public static function format(DateTimeInterface|string $value, bool $time = false): string
    {
        $date = self::at($value);
        if ($date === null) {
            return '';
        }
        $day = $date->format('j').' '.self::MONTHS[(int) $date->format('n') - 1].' '.$date->format('Y');

        return $time ? $day.', '.$date->format('H:i') : $day;
    }

    /** A time in UTC, or null when the value is not a date. A string without a zone is UTC, as times are stored. */
    public static function at(DateTimeInterface|string $value): ?CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc();
        }
        try {
            return CarbonImmutable::parse($value, 'UTC')->utc();
        } catch (Exception) {
            return null;
        }
    }

    /** A stored time column as Carbon, null when the column is null. */
    public static function stored(mixed $value): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::parse((string) $value, 'UTC');
    }
}
