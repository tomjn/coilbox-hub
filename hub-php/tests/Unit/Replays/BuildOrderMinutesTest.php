<?php

namespace Tests\Unit\Replays;

use App\Domain\Replays\ReplayPage;
use Tests\TestCase;

/** The build orders tab's shared time axis (#780): one row per minute, one column per team. */
class BuildOrderMinutesTest extends TestCase
{
    public function test_entries_are_grouped_by_minute_and_lined_up_across_teams(): void
    {
        $rows = ReplayPage::byMinute([
            0 => [['seconds' => 5, 'label' => 'a'], ['seconds' => 59, 'label' => 'b'], ['seconds' => 60, 'label' => 'c']],
            3 => [['seconds' => 65, 'label' => 'x'], ['seconds' => 200, 'label' => 'y']],
        ]);

        // No team did anything in minute 2, so it has no row.
        $this->assertSame(['0:00', '1:00', '3:00'], array_column($rows, 'time'));
        $this->assertSame([0, 1, 3], array_column($rows, 'minute'));
        // Every row has a cell for every team, in the order given, so the columns line up.
        foreach ($rows as $row) {
            $this->assertSame([0, 3], array_keys($row['cells']));
        }
        $labels = fn (array $row) => array_map(fn ($cell) => array_column($cell, 'label'), $row['cells']);
        $this->assertSame([0 => ['a', 'b'], 3 => []], $labels($rows[0]));
        $this->assertSame([0 => ['c'], 3 => ['x']], $labels($rows[1]));
        $this->assertSame([0 => [], 3 => ['y']], $labels($rows[2]));
    }

    public function test_an_hour_in_reads_as_hours(): void
    {
        $rows = ReplayPage::byMinute([1 => [['seconds' => 3725]]]);

        $this->assertSame([['minute' => 62, 'time' => '1:02:00', 'cells' => [1 => [['seconds' => 3725]]]]], $rows);
    }

    public function test_no_entries_give_no_rows(): void
    {
        $this->assertSame([], ReplayPage::byMinute([0 => [], 1 => []]));
    }

    public function test_orders_carry_their_seconds_with_pre_game_orders_at_the_start(): void
    {
        $units = [7 => ['label' => 'Lab', 'name' => 'lab', 'metal' => 1.0, 'energy' => 1.0, 'priced' => true, 'category' => 'economy']];
        $opening = ReplayPage::opening([
            ['frame' => -1, 'unit_def_id' => 7], ['frame' => 1830, 'unit_def_id' => 8], ['frame' => 1860, 'unit_def_id' => 8],
        ], $units, null);

        $this->assertSame([0, 61], array_column($opening['entries'], 'seconds'));
        $this->assertSame(['Pre-game', '1:01'], array_column($opening['entries'], 'time'));
    }
}
