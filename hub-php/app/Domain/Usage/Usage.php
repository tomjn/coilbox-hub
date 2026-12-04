<?php

namespace App\Domain\Usage;

use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Anonymous usage counts, kept in MariaDB. A report adds 1 to a day row and,
 * when it is the app's first of the ISO week, to a week row, for its version.
 * No IP address or identifier is stored or logged. See
 * docs/superpowers/specs/2026-12-04-usage-telemetry-design.md.
 */
final class Usage
{
    /** A failed count is logged and dropped, so the app is never told about it. */
    public static function record(string $version, bool $firstThisWeek): void
    {
        $rows = [['period' => 'day', 'period_start' => now()->toDateString(), 'version' => $version, 'count' => 1]];
        if ($firstThisWeek) {
            $rows[] = ['period' => 'week', 'period_start' => now()->startOfWeek(Carbon::MONDAY)->toDateString(), 'version' => $version, 'count' => 1];
        }

        try {
            DB::table('app_usage')->upsert(
                $rows,
                ['period', 'period_start', 'version'],
                ['count' => DB::raw('app_usage.count + 1')],
            );
        } catch (QueryException $e) {
            Log::error('A usage report could not be counted', ['error' => $e->getMessage()]);
        }
    }
}
