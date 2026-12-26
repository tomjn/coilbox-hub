<?php

namespace App\Domain\Gallery\Art;

/**
 * Every drawing tints from one theme
 * colour, so there is only one palette.
 */
class Palette
{
    public const WIDTH = 320;

    /** @return array{glow: string, faint: string, line: string, spark: string} */
    public static function get(): array
    {
        return [
            'glow' => 'hsl(0 14% 58%)',
            'faint' => 'hsl(0 6% 54%)',
            'line' => 'hsl(0 18% 70%)',
            'spark' => 'hsl(0 0% 80%)',
        ];
    }

    /** JavaScript's `Math.round(n * 100) / 100`. Math.round rounds halves up. */
    public static function round(float|int $n): float
    {
        return floor($n * 100 + 0.5) / 100;
    }

    /** Formats a number the way JavaScript's `String(n)` does. */
    public static function num(float|int $n): string
    {
        $n = (float) $n;
        if ($n == 0.0) {
            return '0';
        }
        if (is_nan($n)) {
            return 'NaN';
        }
        if (is_infinite($n)) {
            return $n > 0 ? 'Infinity' : '-Infinity';
        }

        $sign = $n < 0 ? '-' : '';
        $digits = self::shortestDigits(abs($n), $exp);
        $k = strlen($digits);
        $point = $exp + 1;

        if ($k <= $point && $point <= 21) {
            return $sign.$digits.str_repeat('0', $point - $k);
        }
        if (0 < $point && $point <= 21) {
            return $sign.substr($digits, 0, $point).'.'.substr($digits, $point);
        }
        if (-6 < $point && $point <= 0) {
            return $sign.'0.'.str_repeat('0', -$point).$digits;
        }
        $e = $point - 1;
        $mantissa = $k === 1 ? $digits : $digits[0].'.'.substr($digits, 1);

        return $sign.$mantissa.'e'.($e < 0 ? '-' : '+').abs($e);
    }

    /**
     * Finds the shortest digit string that reads back as the same double, and
     * the decimal exponent of its first digit.
     */
    private static function shortestDigits(float $n, ?int &$exp): string
    {
        for ($precision = 1; $precision <= 17; $precision++) {
            $candidate = sprintf('%.'.($precision - 1).'e', $n);
            if ((float) $candidate === $n) {
                [$mantissa, $e] = explode('e', $candidate);
                $exp = (int) $e;

                return rtrim(str_replace('.', '', $mantissa), '0') ?: '0';
            }
        }
        [$mantissa, $e] = explode('e', sprintf('%.16e', $n));
        $exp = (int) $e;

        return rtrim(str_replace('.', '', $mantissa), '0') ?: '0';
    }

    /** A diamond as a polygon, matching Coilbox's `diamond`. */
    public static function diamond(float|int $x, float|int $y, float|int $r): string
    {
        $n = fn ($v) => self::num($v);

        return '<polygon points="'.$n($x).','.$n($y - $r).' '.$n($x + $r).','.$n($y).' '
            .$n($x).','.$n($y + $r).' '.$n($x - $r).','.$n($y).'"/>';
    }
}
