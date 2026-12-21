<?php

namespace Tests\Unit\Usage;

use App\Domain\Usage\Usage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

class UsageSeriesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // A Thursday. Its ISO week starts on 2026-11-30.
        $this->travelTo('2026-12-03 15:00:00');
    }

    private function usage(string $period, string $start, string $version, int $count): void
    {
        DB::table('app_usage')->insert(['period' => $period, 'period_start' => $start, 'version' => $version, 'count' => $count]);
    }

    private function download(string $kind, string $day, int $count): void
    {
        DB::table('download_day')->insert(['kind' => $kind, 'target_id' => (string) Str::uuid(), 'day' => $day, 'count' => $count]);
    }

    public function test_days_with_no_reports_are_zero(): void
    {
        $this->usage('day', '2026-12-01', '1.35.0', 4);
        $this->usage('day', '2026-12-03', '1.35.0', 6);

        $series = Usage::users('day', 3);

        $this->assertSame(['2026-12-01', '2026-12-02', '2026-12-03'], $series['starts']);
        $this->assertSame([['name' => '1.35.0', 'values' => [4, 0, 6]]], $series['lines']);
        $this->assertSame([4, 0, 6], $series['total']);
    }

    public function test_the_top_five_versions_get_lines_and_the_rest_are_other(): void
    {
        foreach (['1.1.0' => 70, '1.2.0' => 60, '1.3.0' => 50, '1.4.0' => 40, '1.5.0' => 30, '1.6.0' => 20, '1.7.0' => 10] as $version => $n) {
            $this->usage('day', '2026-12-03', $version, $n);
        }

        $series = Usage::users('day', 2);

        $this->assertSame(['1.1.0', '1.2.0', '1.3.0', '1.4.0', '1.5.0', 'other'], array_column($series['lines'], 'name'));
        $this->assertSame([30], $series['lines'][5]['values']);
        $this->assertSame([280], $series['total']);
    }

    public function test_other_is_left_out_when_there_are_five_versions_or_fewer(): void
    {
        foreach (['1.1.0', '1.2.0', '1.3.0', '1.4.0', '1.5.0'] as $i => $version) {
            $this->usage('day', '2026-12-03', $version, $i + 1);
        }

        $names = array_column(Usage::users('day', 2)['lines'], 'name');

        $this->assertCount(5, $names);
        $this->assertNotContains('other', $names);
    }

    public function test_ties_are_broken_by_version_descending(): void
    {
        $this->usage('day', '2026-12-03', '1.1.0', 5);
        $this->usage('day', '2026-12-03', '1.2.0', 5);

        $this->assertSame(['1.2.0', '1.1.0'], array_column(Usage::users('day', 1)['lines'], 'name'));
    }

    public function test_weekly_users_read_week_rows_not_day_rows(): void
    {
        $this->usage('day', '2026-12-03', '1.35.0', 9);

        $series = Usage::users('week', 2);

        $this->assertSame(['2026-11-23', '2026-11-30'], $series['starts']);
        $this->assertSame([], $series['lines']);
        $this->assertSame([0, 0], $series['total']);

        $this->usage('week', '2026-11-30', '1.35.0', 3);
        $this->assertSame([3], Usage::users('week', 2)['total']);
    }

    public function test_weekly_downloads_add_up_their_days(): void
    {
        $this->download('map', '2026-11-30', 3);
        $this->download('map', '2026-12-02', 4);
        $this->download('map', '2026-11-29', 5);

        $series = Usage::downloads('week', 2);

        $this->assertSame(['2026-11-23', '2026-11-30'], $series['starts']);
        $this->assertSame([['name' => 'map', 'values' => [5, 7]]], $series['lines']);
        $this->assertSame([5, 7], $series['total']);
    }

    public function test_downloads_list_kinds_in_order_and_skip_kinds_with_none(): void
    {
        $this->download('engine', '2026-12-03', 4);
        $this->download('item', '2026-12-03', 1);
        $this->download('game', '2026-12-03', 2);

        $series = Usage::downloads('day', 2);

        $this->assertSame(['game', 'item', 'engine'], array_column($series['lines'], 'name'));
        $this->assertSame([7], $series['total']);
    }

    public function test_widget_and_skin_installs_are_layers_after_the_engines(): void
    {
        $this->download('skin', '2026-12-03', 3);
        $this->download('widget', '2026-12-03', 2);
        $this->download('engine', '2026-12-03', 4);

        $series = Usage::downloads('day', 2);

        $this->assertSame(['engine', 'widget', 'skin'], array_column($series['lines'], 'name'));
        $this->assertSame([9], $series['total']);
    }

    public function test_an_empty_hub_gives_zero_series(): void
    {
        $series = Usage::users('day', 3);

        $this->assertSame([], $series['lines']);
        $this->assertSame([0, 0, 0], $series['total']);
        $this->assertSame([], Usage::downloads('week', 2)['lines']);
    }

    public function test_daily_downloads_start_on_the_first_day_with_data(): void
    {
        $this->download('map', '2026-12-01', 2);
        $this->download('map', '2026-12-03', 3);

        $series = Usage::downloads('day', 5);

        $this->assertSame(['2026-12-01', '2026-12-02', '2026-12-03'], $series['starts']);
        $this->assertSame([['name' => 'map', 'values' => [2, 0, 3]]], $series['lines']);
        $this->assertSame([2, 0, 3], $series['total']);
    }

    public function test_weekly_downloads_start_on_the_monday_of_the_first_day_with_data(): void
    {
        $this->download('map', '2026-11-25', 2);

        $series = Usage::downloads('week', 4);

        $this->assertSame(['2026-11-23', '2026-11-30'], $series['starts']);
        $this->assertSame([['name' => 'map', 'values' => [2, 0]]], $series['lines']);
        $this->assertSame([2, 0], $series['total']);
    }

    public function test_daily_users_start_on_the_first_day_with_reports(): void
    {
        $this->usage('day', '2026-12-02', '1.35.0', 4);
        $this->usage('week', '2026-11-16', '1.35.0', 9);

        $series = Usage::users('day', 5);

        $this->assertSame(['2026-12-02', '2026-12-03'], $series['starts']);
        $this->assertSame([['name' => '1.35.0', 'values' => [4, 0]]], $series['lines']);
        $this->assertSame([4, 0], $series['total']);
    }

    public function test_weekly_users_start_on_the_first_week_with_reports(): void
    {
        $this->usage('week', '2026-11-23', '1.35.0', 4);
        $this->usage('day', '2026-11-02', '1.35.0', 9);

        $series = Usage::users('week', 4);

        $this->assertSame(['2026-11-23', '2026-11-30'], $series['starts']);
        $this->assertSame([4, 0], $series['total']);
    }

    public function test_a_hub_with_no_downloads_keeps_the_full_window(): void
    {
        $series = Usage::downloads('day', 4);

        $this->assertCount(4, $series['starts']);
        $this->assertSame([], $series['lines']);
        $this->assertSame([0, 0, 0, 0], $series['total']);
        $this->assertCount(3, Usage::users('week', 3)['starts']);
    }

    public function test_an_unknown_period_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Usage::users('month', 3);
    }
}
