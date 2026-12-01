<?php

namespace Tests\Unit\Replays;

use App\Domain\Replays\MapTotals;
use PHPUnit\Framework\TestCase;

/** When the start areas table on a map's page starts folded, and when it says its replay count once (#765). */
class StartAreasTableTest extends TestCase
{
    /** @return list<array{replays: int}> */
    private static function areas(int ...$replays): array
    {
        return array_map(fn (int $count) => ['replays' => $count], $replays);
    }

    public function test_the_table_folds_when_there_are_fewer_replays_than_areas(): void
    {
        // One replay on a 16 start map, as on Supreme Isthmus v2.1.
        $this->assertTrue(MapTotals::areasFolded(['areas_from' => 1, 'areas' => self::areas(...array_fill(0, 16, 1))]));
        $this->assertTrue(MapTotals::areasFolded(['areas_from' => 3, 'areas' => self::areas(3, 3, 3, 3)]));
        $this->assertFalse(MapTotals::areasFolded(['areas_from' => 2, 'areas' => self::areas(2, 2)]));
        $this->assertFalse(MapTotals::areasFolded(['areas_from' => 40, 'areas' => self::areas(40, 31, 9)]));
    }

    public function test_a_count_every_area_shares_is_said_once(): void
    {
        $this->assertSame(1, MapTotals::sharedAreaReplays(self::areas(1, 1, 1)));
        $this->assertNull(MapTotals::sharedAreaReplays(self::areas(40, 31, 9)));
    }
}
