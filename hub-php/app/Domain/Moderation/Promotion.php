<?php

namespace App\Domain\Moderation;

use App\Support\Values;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Where the staging tier stands, as the allowances page shows it. The promotion job itself runs elsewhere.
 * Every count comes from the hub's database, which is where the job decides from.
 */
final class Promotion
{
    /** How long an approval waits before the job moves it to the durable tier. */
    public const AGE_DAYS = 1;

    /**
     * How long past due a row can sit, with nothing promoted in that time,
     * before the job has missed a run. The job runs daily and is allowed 60
     * minutes, so a day and an hour. A row past due while promotions are still
     * landing is a backlog the job is working through, not a missed run.
     */
    public const STALL_HOURS = 25;

    private const DAY = 86400;

    /** The instant a row has to be older than, on `updated_at`, to be promoted. */
    public static function cutoff(DateTimeInterface $now): string
    {
        return Meters::iso(DateTimeImmutable::createFromInterface($now)->modify('-'.(self::AGE_DAYS * self::DAY).' seconds'));
    }

    /**
     * Every count is null when its query failed, which is not the same as none.
     *
     * @return array{waiting: int|null, due: int|null, dueSince: string|null, stalled: bool, behind: bool, pending: int|null, missing: int|null, leftover: int|null, promotedRecently: int|null, lastPromotedAt: string|null}
     */
    public static function status(DateTimeInterface $now): array
    {
        $cutoff = Carbon::parse(self::cutoff($now))->utc()->format('Y-m-d H:i:s.u');
        $since = Carbon::parse(Meters::iso(DateTimeImmutable::createFromInterface($now)->modify('-'.(30 * self::DAY).' seconds')))->utc()->format('Y-m-d H:i:s.u');
        $assets = fn () => DB::table('asset');
        $approved = fn () => $assets()->where('tier', 'bucket')->where('moderation', 'approved')->whereNull('blob_path')->whereNull('bytes_missing_at');

        $oldest = self::first(fn () => $approved()->where('updated_at', '<=', $cutoff)->min('updated_at'));
        $dueSince = $oldest === null ? null
            : Meters::iso((new DateTimeImmutable($oldest))->modify('+'.(self::AGE_DAYS * self::DAY).' seconds'));
        $lastPromotedAt = self::first(fn () => $assets()->max('promoted_at'));
        $longAgo = fn (?string $at) => $at === null
            || $now->getTimestamp() - (new DateTimeImmutable($at))->getTimestamp() > self::STALL_HOURS * 3600;
        $overdue = $dueSince !== null && $longAgo($dueSince);

        return [
            'waiting' => self::count(fn () => $approved()->where('updated_at', '>', $cutoff)->count()),
            'due' => self::count(fn () => $approved()->where('updated_at', '<=', $cutoff)->count()),
            'dueSince' => $dueSince,
            'stalled' => $overdue && $longAgo($lastPromotedAt),
            'behind' => $overdue && ! $longAgo($lastPromotedAt),
            'pending' => self::count(fn () => $assets()->where('tier', 'bucket')->where('moderation', 'pending')->count()),
            'missing' => self::count(fn () => $assets()->whereNotNull('bytes_missing_at')->count()),
            'leftover' => self::count(fn () => $assets()->whereNotNull('blob_path')->count()),
            'promotedRecently' => self::count(fn () => $assets()->where('promoted_at', '>=', $since)->count()),
            'lastPromotedAt' => $lastPromotedAt,
        ];
    }

    /** @param \Closure(): int $count */
    private static function count(\Closure $count): ?int
    {
        try {
            return $count();
        } catch (QueryException) {
            return null;
        }
    }

    /**
     * A stored time in the API's form, or null.
     *
     * @param  \Closure(): mixed  $query
     */
    private static function first(\Closure $query): ?string
    {
        try {
            $at = $query();
        } catch (QueryException) {
            return null;
        }

        return $at === null ? null : Values::timestamp((string) $at);
    }
}
