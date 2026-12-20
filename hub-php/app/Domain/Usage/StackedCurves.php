<?php

namespace App\Domain\Usage;

/**
 * SVG paths for smooth stacked layers, for the trend charts on the stats page.
 *
 * Each layer's own values are smoothed and then added to the layers below.
 * Smoothing the stacked totals instead would let one layer's curve cross
 * another's. The curve is monotone, so it passes through every value and never
 * rises above or dips below the two values it joins.
 */
final class StackedCurves
{
    /**
     * The first layer is at the bottom. `area` is a layer's filled shape.
     * `line` is its top edge, left out where the layer is empty.
     *
     * @param  list<list<int>>  $layers  One value per point, all the same length.
     * @return list<array{area: string, line: string}>
     */
    public static function paths(array $layers, int $peak, int $width, int $height): array
    {
        $paths = [];
        $below = null;
        foreach ($layers as $values) {
            // One point has no width, so repeat it to draw a flat layer across the chart.
            $values = count($values) === 1 ? [$values[0], $values[0]] : $values;
            $below ??= array_fill(0, count($values) - 1, [0, 0, 0, 0]);
            $top = array_map(
                fn (array $own, array $under) => array_map(fn ($n, $u) => $n + $u, $own, $under),
                self::segments($values),
                $below,
            );

            $step = $width / count($top);
            $point = fn (int $segment, int $part, array $edge) => round(($segment + $part / 3) * $step, 1)
                .','.round($height - $edge[$segment][$part] / $peak * $height, 1);

            $area = 'M'.$point(0, 0, $top);
            $back = '';
            $line = '';
            $drawing = false;
            foreach (array_keys($top) as $i) {
                $curve = 'C'.$point($i, 1, $top).' '.$point($i, 2, $top).' '.$point($i, 3, $top);
                $area .= $curve;
                $back = 'C'.$point($i, 2, $below).' '.$point($i, 1, $below).' '.$point($i, 0, $below).$back;
                $shown = $values[$i] > 0 || $values[$i + 1] > 0;
                if ($shown) {
                    $line .= ($drawing ? '' : 'M'.$point($i, 0, $top)).$curve;
                }
                $drawing = $shown;
            }
            $paths[] = ['area' => $area.'L'.$point(count($top) - 1, 3, $below).$back.'Z', 'line' => $line];
            $below = $top;
        }

        return $paths;
    }

    /**
     * The Bezier heights between each pair of values: start, two control
     * points, end. The slopes are the ones d3's curveMonotoneX uses.
     *
     * @param  list<int>  $values  At least two.
     * @return list<array{int|float, int|float, int|float, int|float}>
     */
    private static function segments(array $values): array
    {
        $last = count($values) - 1;
        $rise = [];
        for ($i = 0; $i < $last; $i++) {
            $rise[] = $values[$i + 1] - $values[$i];
        }

        $slope = [];
        for ($i = 1; $i < $last; $i++) {
            [$a, $b] = [$rise[$i - 1], $rise[$i]];
            // Flat at a peak, a dip or beside a level stretch.
            $slope[$i] = $a * $b <= 0 ? 0 : ($a <=> 0) * min(2 * abs($a), 2 * abs($b), abs($a + $b) / 2);
        }
        $slope[0] = $last === 1 ? $rise[0] : (3 * $rise[0] - $slope[1]) / 2;
        $slope[$last] = $last === 1 ? $rise[0] : (3 * $rise[$last - 1] - $slope[$last - 1]) / 2;

        return array_map(
            fn (int $i) => [$values[$i], $values[$i] + $slope[$i] / 3, $values[$i + 1] - $slope[$i + 1] / 3, $values[$i + 1]],
            range(0, $last - 1),
        );
    }
}
