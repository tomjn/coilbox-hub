<?php

namespace App\Domain\Moderation;

use Illuminate\Support\Facades\DB;

/**
 * The report queue on `/moderation`, one card for each thing reported. Two
 * people reporting the same item is one decision, so their reports sit
 * together and one button closes them all.
 */
final class ReportQueue
{
    /**
     * The newest open reports, each with the item or map it names.
     *
     * @return list<array<string, mixed>>
     */
    public static function open(int $limit): array
    {
        return Reports::withTargets(
            DB::table('report as r')->whereNull('r.handled_at')->orderByDesc('r.created_at')->orderBy('r.id')->limit($limit),
            ['id', 'item_id', 'map_id', 'kind', 'reason', 'created_at', 'reporter_id', 'replay_id', 'skin_id'],
            ['id', 'title', 'kind', 'deleted_at', 'author_name'],
        );
    }

    /**
     * Groups open reports by what they are about, keeping the newest report's
     * order. Each group lists its reports newest first. A report about nothing
     * the hub still holds is a group of its own.
     *
     * @param  list<array<string, mixed>>  $reports
     * @return list<array{target: 'item'|'map'|'replay'|'skin', reports: list<array<string, mixed>>}>
     */
    public static function group(array $reports): array
    {
        $groups = [];
        foreach ($reports as $report) {
            [$target, $id] = match (true) {
                ($report['skin_id'] ?? null) !== null => ['skin', $report['skin_id']],
                ($report['replay_id'] ?? null) !== null => ['replay', $report['replay_id']],
                ($report['map_id'] ?? null) !== null => ['map', $report['map_id']],
                ($report['item_id'] ?? null) !== null => ['item', $report['item_id']],
                // About nothing the hub still holds, so it shares a card with no other report.
                default => ['item', 'report:'.($report['id'] ?? count($groups))],
            };
            $groups[$target.':'.$id] ??= ['target' => $target, 'reports' => []];
            $groups[$target.':'.$id]['reports'][] = $report;
        }

        return array_values($groups);
    }

    /**
     * Report ids off a form: one `report_id`, or several as `report_id[]`.
     *
     * @return list<string>
     */
    public static function ids(mixed $value): array
    {
        $values = is_array($value) ? $value : [$value];

        return array_values(array_unique(array_filter(array_map(
            fn (mixed $v) => is_scalar($v) ? trim((string) $v) : '',
            $values,
        ), fn (string $v) => $v !== '')));
    }

    /** "1 report" or "3 reports". */
    public static function count(int $n): string
    {
        return $n === 1 ? '1 report' : $n.' reports';
    }
}
