<?php

namespace App\Domain\Moderation;

use App\Domain\Maps\Js;
use App\Domain\Points\CommunityPoints;
use App\Support\Dates;
use App\Support\Text;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Every write to `report`, the reports on items, maps, replays and skins
 * (#991), and the rules on them:
 *
 * - Anybody may file a report, signed in or not. Each caller decides who may
 *   report its kind of thing.
 * - A report names one thing that exists. A map report's kind says what is
 *   wrong, a skin report's kind is `skin`, and other reports have none.
 * - While a report on something is open, another on it is dropped without
 *   an error.
 * - Upholding a report pays whoever sent it.
 * - Only a moderator reads, closes or reopens reports. Every caller of
 *   {@see close()} and {@see reopen()} has checked that first, with
 *   {@see Access::moderatorCaller()}.
 */
final class Reports
{
    /** `report_kind_check`. */
    public const KINDS = ['crashes_engine', 'files_missing', 'download_wrong', 'wrong_map', 'other', 'skin'];

    /** `report_reason_check`: a reason's length once trimmed. */
    public const MAX_REASON = 1000;

    /** What {@see send()} tells the person reporting. */
    private const MESSAGES = [
        'sent' => 'Reported. Thank you. A moderator will look at it.',
        'noReason' => 'Say what is wrong, in a sentence or two.',
        'notSaved' => 'That could not be sent. Try again in a few minutes.',
    ];

    /** What each report column names: table and key. */
    private const TARGETS = [
        'item_id' => ['item', 'id'],
        'map_id' => ['map', 'id'],
        'replay_id' => ['replay', 'game_id'],
        'skin_id' => ['skin', 'id'],
    ];

    /**
     * Files what somebody typed about a skin or a replay, cut to
     * {@see MAX_REASON} as the browser counts it. The caller has checked the
     * thing is listed. A report dropped because one is open counts as sent.
     *
     * @param  array{replay_id: string}|array{skin_id: string, kind: string}  $target
     * @return array{ok: bool, message: string}
     */
    public static function send(string $reporterId, array $target, mixed $reason): array
    {
        $reason = Js::trim(Text::unixLines(is_string($reason) ? $reason : ''));
        if ($reason === '') {
            return ['ok' => false, 'message' => self::MESSAGES['noReason']];
        }
        try {
            self::file($target + ['reason' => Js::slice($reason, self::MAX_REASON), 'reporter_id' => $reporterId]);
        } catch (ReportRefused|QueryException $e) {
            report($e);

            return ['ok' => false, 'message' => self::MESSAGES['notSaved']];
        }

        return ['ok' => true, 'message' => self::MESSAGES['sent']];
    }

    /**
     * Files a report. False when an open report on the same thing already
     * holds it, and the new one is dropped.
     *
     * @param  array{item_id?: string, map_id?: string, replay_id?: string, skin_id?: string, kind?: string|null, reason: string, reporter_id: string|null}  $report
     *
     * @throws ReportRefused when a check refuses it, or the thing it names is gone
     */
    public static function file(array $report): bool
    {
        $named = array_filter(array_intersect_key($report, self::TARGETS), fn ($id) => $id !== null);
        if (($name = self::refusal($report, $named)) !== null) {
            throw new ReportRefused($name);
        }
        $column = array_key_first($named);
        $id = (string) $named[$column];
        [$table, $key] = self::TARGETS[$column];

        return DB::transaction(function () use ($report, $column, $id, $table, $key) {
            // Locking what is reported makes a second report on it wait, so
            // two at once cannot both find no open report.
            if (DB::table($table)->where($key, $id)->lockForUpdate()->doesntExist()) {
                throw new ReportRefused('report_'.$column.'_foreign');
            }
            if (DB::table('report')->where($column, $id)->whereNull('handled_at')->exists()) {
                return false;
            }
            DB::table('report')->insert([
                'id' => (string) Str::uuid(),
                $column => $id,
                'kind' => $report['kind'] ?? null,
                'reason' => $report['reason'],
                'reporter_id' => $report['reporter_id'],
                'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);

            return true;
        });
    }

    /**
     * Closes the open reports `$which` keeps, as `$outcome` at `$at`, and pays
     * each reporter when that is `upheld`. Answers the ones it closed, each
     * with its reporter.
     *
     * @param  Closure(Builder): mixed  $which
     * @param  'upheld'|'dismissed'  $outcome
     * @return list<array{id: string, reporter_id: string|null}>
     */
    public static function close(Closure $which, string $moderatorId, string $outcome, string $at): array
    {
        $closed = DB::transaction(function () use ($which, $moderatorId, $outcome, $at) {
            $rows = DB::table('report')->whereNull('handled_at')->where($which)->lockForUpdate()->get(['id', 'reporter_id'])
                ->map(fn (object $row) => ['id' => (string) $row->id, 'reporter_id' => $row->reporter_id === null ? null : (string) $row->reporter_id])->all();
            if ($rows !== []) {
                DB::table('report')->whereIn('id', array_column($rows, 'id'))->whereNull('handled_at')
                    ->update(['handled_at' => Carbon::parse($at)->utc()->format('Y-m-d H:i:s.u'), 'handled_by' => $moderatorId, 'outcome' => $outcome]);
            }

            return $rows;
        });
        // After the transaction, so a failed payment does not undo the closing.
        foreach ($outcome === 'upheld' ? $closed : [] as $row) {
            // A moderator does not earn points for upholding their own report.
            if ($row['reporter_id'] !== $moderatorId) {
                CommunityPoints::award($row['reporter_id'], CommunityPoints::REPORT, $row['id']);
            }
        }

        return $closed;
    }

    /**
     * Puts the reports `$which` keeps back in the queue. Answers their ids.
     *
     * @param  Closure(Builder): mixed  $which
     * @return list<string>
     */
    public static function reopen(Closure $which): array
    {
        return DB::transaction(function () use ($which) {
            $ids = DB::table('report')->where($which)->lockForUpdate()->pluck('id')->map(fn ($id) => (string) $id)->all();
            if ($ids !== []) {
                DB::table('report')->whereIn('id', $ids)->update(['handled_at' => null, 'handled_by' => null, 'outcome' => null]);
            }

            return $ids;
        });
    }

    /**
     * Reports a query on `report as r` keeps, each with the columns asked for
     * and the item and map it names, or null, under `item` and `map`. Times
     * are Carbon.
     *
     * @param  list<string>  $columns
     * @param  list<string>  $itemColumns
     * @return list<array<string, mixed>>
     */
    public static function withTargets(Builder $query, array $columns, array $itemColumns): array
    {
        $mapColumns = ['slug', 'map_name', 'display_name', 'map_version'];
        $query->leftJoin('item as ri', 'ri.id', '=', 'r.item_id')->leftJoin('map as rm', 'rm.id', '=', 'r.map_id')
            ->select(array_map(fn (string $column) => 'r.'.$column, $columns))
            ->addSelect('ri.id as item__found', 'rm.id as map__found');
        foreach ($itemColumns as $column) {
            $query->addSelect('ri.'.$column.' as item__'.$column);
        }
        foreach ($mapColumns as $column) {
            $query->addSelect('rm.'.$column.' as map__'.$column);
        }
        $time = fn (string $column, mixed $value) => in_array($column, ['created_at', 'handled_at', 'deleted_at'], true) ? Dates::stored($value) : $value;

        return $query->get()->map(function (object $row) use ($columns, $itemColumns, $mapColumns, $time) {
            $report = [];
            foreach ($columns as $column) {
                $report[$column] = $time($column, $row->{$column});
            }
            foreach (['item' => $itemColumns, 'map' => $mapColumns] as $embed => $embedColumns) {
                $report[$embed] = null;
                if ($row->{$embed.'__found'} !== null) {
                    foreach ($embedColumns as $column) {
                        $report[$embed][$column] = $time($column, $row->{$embed.'__'.$column});
                    }
                }
            }

            return $report;
        })->all();
    }

    /**
     * The check a new report breaks, by its check name, or null.
     *
     * @param  array<string, mixed>  $report
     * @param  array<string, mixed>  $named  the things it names
     */
    private static function refusal(array $report, array $named): ?string
    {
        $kind = $report['kind'] ?? null;
        $length = mb_strlen(trim((string) $report['reason'], ' '));
        if ($length < 1 || $length > self::MAX_REASON) {
            return 'report_reason_check';
        }
        if ($kind !== null && ! in_array($kind, self::KINDS, true)) {
            return 'report_kind_check';
        }
        if (count($named) !== 1) {
            return 'report_one_target_check';
        }
        if (($kind !== null && $kind !== 'skin') !== isset($named['map_id']) || ($kind === 'skin') !== isset($named['skin_id'])) {
            return 'report_kind_matches_target_check';
        }

        return null;
    }
}
