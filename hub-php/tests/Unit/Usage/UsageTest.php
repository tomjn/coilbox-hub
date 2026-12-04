<?php

namespace Tests\Unit\Usage;

use App\Domain\Usage\Usage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class UsageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // A Thursday. Its ISO week starts on 2026-11-30.
        $this->travelTo('2026-12-03 15:00:00');
    }

    private function counted(string $period, string $start, string $version): ?int
    {
        $row = DB::table('app_usage')->where('period', $period)->where('period_start', $start)->where('version', $version)->first();

        return $row === null ? null : (int) $row->count;
    }

    public function test_a_report_counts_one_for_today(): void
    {
        Usage::record('1.35.0', false);

        $this->assertSame(1, $this->counted('day', '2026-12-03', '1.35.0'));
        $this->assertSame(0, DB::table('app_usage')->where('period', 'week')->count());
    }

    public function test_a_first_report_of_the_week_also_counts_for_the_week(): void
    {
        Usage::record('1.35.0', true);

        $this->assertSame(1, $this->counted('day', '2026-12-03', '1.35.0'));
        $this->assertSame(1, $this->counted('week', '2026-11-30', '1.35.0'));
    }

    public function test_two_reports_on_one_day_add_up(): void
    {
        Usage::record('1.35.0', false);
        Usage::record('1.35.0', false);

        $this->assertSame(2, $this->counted('day', '2026-12-03', '1.35.0'));
        $this->assertSame(1, DB::table('app_usage')->count());
    }

    public function test_versions_count_separately(): void
    {
        Usage::record('1.35.0', false);
        Usage::record('1.34.0', false);

        $this->assertSame(1, $this->counted('day', '2026-12-03', '1.35.0'));
        $this->assertSame(1, $this->counted('day', '2026-12-03', '1.34.0'));
        $this->assertSame(2, DB::table('app_usage')->count());
    }

    public function test_a_database_failure_is_logged_without_throwing(): void
    {
        Schema::drop('app_usage');
        Log::shouldReceive('error')->once()->withArgs(fn (string $message, array $context = []) => ! array_key_exists('ip', $context));

        Usage::record('1.35.0', true);

        $this->assertTrue(true);
    }
}
