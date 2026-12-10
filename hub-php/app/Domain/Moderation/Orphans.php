<?php

namespace App\Domain\Moderation;

use App\Domain\Assets\StagedStorage;
use DateTimeImmutable;
use DateTimeInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * The two reads the allowances page took from the Next app's `lib/assets/orphan.ts`
 * (issues #113 and #335): bucket objects no row claims, and deletions a dead
 * sweep reserved and never released. The sweep itself is the daily job in
 * tomjn/coilbox-assets.
 */
final class Orphans
{
    /** How many objects one sweep handles. */
    public const CLEANUP_BATCH = 200;

    /** A reservation older than the daily job's 60 minute limit belongs to no running job. */
    public const ABANDONED_RESERVATION_MINUTES = 60;

    /**
     * Bucket objects nothing claims, oldest first.
     *
     * @return list<array{path: string, bytes: int, created_at: string}>
     */
    public static function unclaimed(int $limit = self::CLEANUP_BATCH): array
    {
        try {
            $rows = StagedStorage::unclaimed($limit);
        } catch (QueryException $e) {
            throw new RuntimeException('Could not list what nothing claims in the bucket: '.$e->getMessage(), 0, $e);
        }

        return array_map(fn (array $row) => [
            'path' => (string) $row['object_path'],
            'bytes' => (int) $row['bytes'],
            'created_at' => (string) $row['created_at'],
        ], $rows);
    }

    /** @return list<string> */
    public static function abandonedDeletions(DateTimeInterface $now): array
    {
        $before = DateTimeImmutable::createFromInterface($now)->modify('-'.(self::ABANDONED_RESERVATION_MINUTES * 60).' seconds')
            ->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        try {
            $paths = DB::table('staged_object_deletion')->where('reserved_at', '<', $before)->orderBy('reserved_at')->pluck('path')->all();
        } catch (QueryException $e) {
            throw new RuntimeException('Could not read the reserved bucket deletions: '.$e->getMessage(), 0, $e);
        }

        return array_map('strval', $paths);
    }
}
