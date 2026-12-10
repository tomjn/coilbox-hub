<?php

namespace App\Domain\Mirrors;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Counts changes to the catalogue, so the next catalogue request knows to
 * sign a new one. Postgres triggers did this and moved `archive.updated_at`.
 * Every write to `archive` or `mirror` that changes what the catalogue lists
 * goes through {@see touch()} or calls {@see bump()} (#993).
 */
final class CatalogueChanges
{
    /** Counts one change to the catalogue, or `$times` changes. */
    public static function bump(int $times = 1): void
    {
        if ($times > 0) {
            DB::table('catalogue_state')->where('id', true)->increment('changes', $times);
        }
    }

    /**
     * Updates archives, moving `updated_at`, and counts a catalogue change
     * for each row that enters or leaves the listed or removed state.
     * Answers how many rows changed.
     *
     * @param  array<string, mixed>  $set
     */
    public static function touch(Builder $archives, array $set, string $now): int
    {
        $rows = (clone $archives)->lockForUpdate()->get(['id', 'state']);
        if ($rows->isEmpty()) {
            return 0;
        }
        $ids = $rows->pluck('id')->all();
        DB::table('archive')->whereIn('id', $ids)->update($set + ['updated_at' => $now]);
        if (array_key_exists('state', $set)) {
            $shown = ['listed', 'removed'];
            self::bump($rows->filter(fn ($row) => in_array($row->state, $shown, true) || in_array($set['state'], $shown, true))->count());
        }

        return count($ids);
    }

    /** Seconds since 1970 of a stored timestamp, with its fraction. */
    public static function epoch(string $stored): string
    {
        return CarbonImmutable::parse($stored, 'UTC')->format('U.u');
    }
}
