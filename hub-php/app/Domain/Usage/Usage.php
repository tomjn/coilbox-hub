<?php

namespace App\Domain\Usage;

use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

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
        $now = now();
        $rows = [['period' => 'day', 'period_start' => $now->toDateString(), 'version' => $version, 'count' => 1]];
        if ($firstThisWeek) {
            $rows[] = ['period' => 'week', 'period_start' => $now->copy()->startOfWeek(Carbon::MONDAY)->toDateString(), 'version' => $version, 'count' => 1];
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

    /** How many versions get their own line before the rest are grouped as "other". */
    private const NAMED_VERSIONS = 5;

    /** What `Downloads::record` counts, in the order the charts stack them. */
    private const DOWNLOAD_KINDS = ['game', 'map', 'item', 'engine', 'widget', 'skin'];

    /**
     * Users per period for the ops charts. Lines are the top versions by their
     * total over the window, then "other". Ties go to the higher version string.
     *
     * @return array{starts: list<string>, lines: list<array{name: string, values: list<int>}>, total: list<int>}
     */
    public static function users(string $period, int $count): array
    {
        $first = DB::table('app_usage')->where('period', $period)->min('period_start');
        $starts = self::starts($period, $count, $first === null ? null : substr((string) $first, 0, 10));
        $rows = DB::table('app_usage')
            ->where('period', $period)
            ->where('period_start', '>=', $starts[0])
            ->where('period_start', '<=', now()->toDateString())
            ->get(['period_start', 'version', 'count']);

        $byVersion = [];
        foreach ($rows as $row) {
            $at = array_search(substr((string) $row->period_start, 0, 10), $starts, true);
            if ($at === false) {
                continue;
            }
            $byVersion[$row->version] ??= array_fill(0, count($starts), 0);
            $byVersion[$row->version][$at] += (int) $row->count;
        }
        $byVersion = array_filter($byVersion, fn (array $values) => array_sum($values) > 0);

        $names = array_map('strval', array_keys($byVersion));
        usort($names, fn (string $a, string $b) => array_sum($byVersion[$b]) <=> array_sum($byVersion[$a]) ?: strcmp($b, $a));

        $lines = [];
        $other = array_fill(0, count($starts), 0);
        foreach ($names as $i => $name) {
            if ($i < self::NAMED_VERSIONS) {
                $lines[] = ['name' => $name, 'values' => $byVersion[$name]];

                continue;
            }
            foreach ($byVersion[$name] as $at => $n) {
                $other[$at] += $n;
            }
        }
        if (count($names) > self::NAMED_VERSIONS) {
            $lines[] = ['name' => 'other', 'values' => $other];
        }

        return ['starts' => $starts, 'lines' => $lines, 'total' => self::totals($lines, count($starts))];
    }

    /**
     * Downloads per period for the ops charts, one line per kind that has any
     * in the window. Weeks add up their days here, so no SQL date functions.
     *
     * @return array{starts: list<string>, lines: list<array{name: string, values: list<int>}>, total: list<int>}
     */
    public static function downloads(string $period, int $count): array
    {
        $first = DB::table('download_day')->min('day');
        $starts = self::starts($period, $count, $first === null ? null : substr((string) $first, 0, 10));
        $rows = DB::table('download_day')
            ->whereIn('kind', self::DOWNLOAD_KINDS)
            ->where('day', '>=', $starts[0])
            ->where('day', '<=', now()->toDateString())
            ->groupBy('kind', 'day')
            ->get(['kind', 'day', DB::raw('SUM(count) as count')]);

        $byKind = [];
        foreach ($rows as $row) {
            $day = substr((string) $row->day, 0, 10);
            $start = $period === 'week' ? Carbon::parse($day)->startOfWeek(Carbon::MONDAY)->toDateString() : $day;
            $at = array_search($start, $starts, true);
            if ($at === false) {
                continue;
            }
            $byKind[$row->kind] ??= array_fill(0, count($starts), 0);
            $byKind[$row->kind][$at] += (int) $row->count;
        }

        $lines = [];
        foreach (self::DOWNLOAD_KINDS as $kind) {
            if (isset($byKind[$kind]) && array_sum($byKind[$kind]) > 0) {
                $lines[] = ['name' => $kind, 'values' => $byKind[$kind]];
            }
        }

        return ['starts' => $starts, 'lines' => $lines, 'total' => self::totals($lines, count($starts))];
    }

    /**
     * The start dates, oldest first, ending today or this week's Monday. When
     * `$firstData` is given, dates before it (or before its Monday, for weeks)
     * are dropped, always keeping the last one.
     *
     * @return list<string>
     */
    private static function starts(string $period, int $count, ?string $firstData = null): array
    {
        if (! in_array($period, ['day', 'week'], true)) {
            throw new InvalidArgumentException("Unknown usage period: {$period}");
        }

        $last = $period === 'week' ? now()->startOfWeek(Carbon::MONDAY) : now()->startOfDay();
        $starts = [];
        for ($i = $count - 1; $i >= 0; $i--) {
            $starts[] = ($period === 'week' ? $last->copy()->subWeeks($i) : $last->copy()->subDays($i))->toDateString();
        }

        if ($firstData !== null) {
            $cut = $period === 'week' ? Carbon::parse($firstData)->startOfWeek(Carbon::MONDAY)->toDateString() : $firstData;
            $kept = array_values(array_filter($starts, fn (string $start) => $start >= $cut));
            $starts = $kept === [] ? [end($starts)] : $kept;
        }

        return $starts;
    }

    /**
     * @param  list<array{name: string, values: list<int>}>  $lines
     * @return list<int>
     */
    private static function totals(array $lines, int $length): array
    {
        $total = array_fill(0, $length, 0);
        foreach ($lines as $line) {
            foreach ($line['values'] as $at => $n) {
                $total[$at] += $n;
            }
        }

        return $total;
    }
}
