<?php

namespace App\Domain\Replays;

use App\Supabase\Local\Values;
use Illuminate\Support\Facades\DB;

/**
 * The shared rule for figures worked out from shared replays (#796). Every
 * page that shows such figures follows it:
 *
 * 1. Every figure says how many replays are behind it.
 * 2. A figure with no replays behind it says "No data", never 0.
 * 3. A figure from analyses also says how many of the listed replays had one.
 * 4. Each section says when its figures were last worked out.
 *
 * In a view, wrap each block of figures in
 * `<x-replays.figures title="…" :games="$n" :listed="$of">`, with `listed` for
 * figures from analyses only and an optional `note` slot. It draws "No data"
 * instead of the block when `games` is 0, and the "From …" line otherwise. Put
 * `<x-replays.worked-out :at="$time" />` once at the top of the section. The
 * methods here word a single figure, a table cell or a map label the same way.
 *
 * Whatever writes stored figures calls {@see stamp}, and the page reads the
 * time back with {@see workedOut}.
 */
final class Figures
{
    public const NONE = 'No data';

    public static function replays(int $count): string
    {
        return $count === 1 ? '1 replay' : number_format($count).' replays';
    }

    /** "from 3 replays", or with `listed` "from 112 analysed of 840 replays". */
    public static function behind(int $games, ?int $listed = null): string
    {
        return 'from '.($listed === null ? self::replays($games) : number_format($games).' analysed of '.self::replays($listed));
    }

    /** {@see behind} as a sentence. */
    public static function from(int $games, ?int $listed = null): string
    {
        return ucfirst(self::behind($games, $listed)).'.';
    }

    /** A win rate, "60% (3 of 5)". */
    public static function rate(int $won, int $of): string
    {
        return $of === 0 ? self::NONE : (int) round($won * 100 / $of).'% ('.number_format($won).' of '.number_format($of).')';
    }

    /** A record, "won 3 of 5", to go inside a sentence. A match nobody won is no loss. */
    public static function record(int $won, int $of, int $undecided = 0): string
    {
        $rest = $undecided > 0 ? number_format($undecided).' with no result' : null;
        if ($of === 0) {
            return implode(', ', array_filter([lcfirst(self::NONE), $rest]));
        }

        return 'won '.number_format($won).' of '.number_format($of).($rest === null ? '' : ', and '.$rest);
    }

    /**
     * Records that the stored figures for a game or a map changed now. `kind`
     * names what the figures are about and `version` is empty where they are
     * not kept by version.
     */
    public static function stamp(string $kind, string $name, string $version = ''): void
    {
        DB::table('replay_figures_time')->upsert(
            [['kind' => $kind, 'name' => $name, 'version' => $version, 'worked_out_at' => Values::now()]],
            ['kind', 'name', 'version'],
            ['worked_out_at'],
        );
    }

    /** When the figures were last worked out, in UTC, for one version or the latest of all. */
    public static function workedOut(string $kind, string $name, ?string $version = null): ?string
    {
        $time = DB::table('replay_figures_time')->where('kind', $kind)->where('name', $name)
            ->when($version !== null, fn ($q) => $q->where('version', $version))->max('worked_out_at');

        return $time === null ? null : (string) $time;
    }

    /**
     * The latest of {@see workedOut} across several names, in one query.
     *
     * @param  list<string>  $names
     */
    public static function latest(string $kind, array $names): ?string
    {
        $time = DB::table('replay_figures_time')->where('kind', $kind)->whereIn('name', $names)->max('worked_out_at');

        return $time === null ? null : (string) $time;
    }
}
