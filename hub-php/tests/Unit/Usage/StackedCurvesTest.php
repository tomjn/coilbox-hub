<?php

namespace Tests\Unit\Usage;

use App\Domain\Usage\StackedCurves;
use PHPUnit\Framework\TestCase;

class StackedCurvesTest extends TestCase
{
    /** @return list<array{float, float}> Every point in a path, control points too. */
    private static function points(string $path): array
    {
        preg_match_all('/(-?[\d.]+),(-?[\d.]+)/', $path, $found, PREG_SET_ORDER);

        return array_map(fn (array $m) => [(float) $m[1], (float) $m[2]], $found);
    }

    public function test_two_points_are_joined_by_a_straight_line(): void
    {
        $this->assertSame(
            [['area' => 'M0,90C10,60 20,30 30,0L30,90C20,90 10,90 0,90Z', 'line' => 'M0,90C10,60 20,30 30,0']],
            StackedCurves::paths([[0, 9]], 9, 30, 90),
        );
    }

    public function test_one_point_is_a_flat_layer_across_the_chart(): void
    {
        $this->assertSame('M0,45C10,45 20,45 30,45', StackedCurves::paths([[1]], 2, 30, 90)[0]['line']);
    }

    public function test_a_curve_never_leaves_the_range_of_its_values(): void
    {
        foreach (self::points(StackedCurves::paths([[0, 0, 10, 10, 1, 0, 7]], 10, 60, 100)[0]['line']) as [, $y]) {
            $this->assertGreaterThanOrEqual(0, $y);
            $this->assertLessThanOrEqual(100, $y);
        }
    }

    public function test_a_layer_never_crosses_the_one_below_it(): void
    {
        [$bottom, $top] = StackedCurves::paths([[9, 1, 0, 8, 3, 3], [0, 0, 4, 0, 0, 2]], 12, 50, 120);
        $under = self::points(explode('L', $bottom['area'])[0]);

        foreach (self::points(explode('L', $top['area'])[0]) as $i => [$x, $y]) {
            $this->assertSame($under[$i][0], $x);
            $this->assertLessThanOrEqual($under[$i][1], $y);
        }
    }

    public function test_an_empty_stretch_has_no_line(): void
    {
        $line = StackedCurves::paths([[0, 0, 5, 0, 0, 0, 5]], 5, 60, 100)[0]['line'];

        $this->assertSame(2, substr_count($line, 'M'));
        $this->assertStringStartsWith('M10,100', $line);
        $this->assertStringContainsString('M50,100', $line);
        $this->assertSame('', StackedCurves::paths([[0, 0, 0]], 1, 60, 100)[0]['line']);
    }
}
