<?php

namespace App\Domain\Promotion;

use App\Domain\Account\Caller;
use App\Domain\Account\NotAllowed;
use App\Domain\Assets\AssetRows;
use App\Domain\Assets\StagedObjects;
use App\Domain\Assets\StagedStorage;
use App\Domain\Moderation\Promotion;
use App\Support\TextOrder;
use App\Support\Values;
use DateTimeInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What the daily promotion job asks of the hub (#616), one method per
 * endpoint under `/api/v1/promotion`. Only the server caller may read and
 * delete staged objects.
 *
 * The order of the run and why each step is safe are in
 * `.github/promotion/` in tomjn/coilbox-assets, which calls these.
 * The hub holds the rules a leaked token could otherwise bend: the moderation
 * hold is worked out here, only approved pictures and staged game art can be
 * read, and only paths reserved for deletion can be deleted.
 */
final class PromotionJob
{
    /** What the job reads off a row it promotes. */
    private const PROMOTABLE_COLUMNS = 'id,game,unit_name,map_name,faction_key,variant,hash,mime,tier,path,bytes,updated_at';

    public const GAME_IMAGE_KINDS = ['logo', 'banner', 'card'];

    /** The most rows one request asks for. The job asks for 200. */
    public const MAX_LIMIT = 1000;

    public function __construct(Caller $server)
    {
        if (! $server->isServer()) {
            throw new NotAllowed('Only the hub reads and deletes staged objects.');
        }
    }

    /** Safety rejections of promoted pictures nobody has taken down yet, oldest first. @return list<array<string, mixed>> */
    public function withdrawals(): array
    {
        return DB::table('asset_withdrawal')->whereNull('withdrawn_at')->orderBy('at')->get(['asset_id', 'path', 'at'])
            ->map(fn (object $row) => ['asset_id' => $row->asset_id, 'path' => $row->path, 'at' => Values::timestamp((string) $row->at)])->all();
    }

    /** @param list<string> $ids */
    public function recordWithdrawn(array $ids): int
    {
        return $ids === [] ? 0 : StagedStorage::recordWithdrawn($ids);
    }

    /**
     * Approved pictures on the staging tier past the moderation hold, oldest
     * approval first, then by id, because a bulk approval gives hundreds of
     * rows the same time. Not one marked as missing its bytes (#336).
     *
     * @return list<array<string, mixed>>
     */
    public function due(int $limit, DateTimeInterface $now): array
    {
        return DB::table('asset')
            ->where('tier', 'bucket')->where('moderation', 'approved')->whereNull('blob_path')->whereNull('bytes_missing_at')
            ->where('updated_at', '<=', Carbon::parse(Promotion::cutoff($now))->utc()->format('Y-m-d H:i:s.u'))->orderBy('updated_at')->orderBy('id')->limit($limit)
            ->get(AssetRows::columns(self::PROMOTABLE_COLUMNS))->map(AssetRows::read(...))->all();
    }

    /**
     * Which of these are still approved and on the staging tier, asked just
     * before the push.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public function stillDue(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('asset')->whereIn('id', $ids)
            ->where('tier', 'bucket')->where('moderation', 'approved')->whereNull('bytes_missing_at')->pluck('id')->all();
    }

    /** Staged objects whose rows have moved and which are not deleted yet. @return list<array<string, mixed>> */
    public function pendingDeletions(): array
    {
        return DB::table('asset')->whereNotNull('blob_path')->get(['id', 'path', 'tier', 'blob_path'])->map(fn (object $row) => (array) $row)->all();
    }

    /**
     * @param  list<string>  $ids
     * @param  list<string>  $paths
     * @return list<array<string, mixed>>
     */
    public function promote(array $ids, array $paths): array
    {
        if ($ids === []) {
            return [];
        }

        return StagedStorage::promote($ids, $paths);
    }

    /** @param list<string> $ids */
    public function clearPromoted(array $ids): int
    {
        return $ids === [] ? 0 : StagedStorage::clearPromotedBlobPaths($ids);
    }

    /**
     * A staged object's bytes, when the job has a reason to read it: an
     * approved picture still on the staging tier, or a game picture staged in
     * the bucket. Null otherwise, so a pending or rejected upload cannot be
     * read with the job's token.
     */
    public function readStaged(string $path): ?string
    {
        $approved = DB::table('asset')->where('path', $path)->where('moderation', 'approved')->where('tier', '<>', 'static')->exists();
        if (! $approved && ! in_array($path, $this->stagedGameArtPaths(), true)) {
            return null;
        }

        return StagedObjects::download($path);
    }

    /**
     * @param  list<string>  $paths
     * @return list<string> the paths reserved, which are the ones to delete
     */
    public function reserve(array $paths, bool $queuedIsClaimed): array
    {
        if ($paths === []) {
            return [];
        }

        return StagedStorage::reserveDeletions($paths, $queuedIsClaimed);
    }

    /**
     * Deletes staged objects, all of them or none. Each must be reserved
     * first, which only happens to a path nothing claims.
     *
     * @param  list<string>  $paths
     * @return list<string>|null the paths deleted, or null when one was not reserved
     */
    public function discard(array $paths): ?array
    {
        $paths = array_values(array_unique($paths));
        if ($paths === []) {
            return [];
        }
        $reserved = DB::table('staged_object_deletion')->whereIn('path', $paths)->pluck('path')->all();
        if (array_diff($paths, $reserved) !== []) {
            return null;
        }
        StagedObjects::remove($paths);

        return $paths;
    }

    /** @param list<string> $paths */
    public function release(array $paths): int
    {
        return $paths === [] ? 0 : StagedStorage::releaseDeletions($paths);
    }

    /** Every game's picture paths, hashes and staged tiers. @return list<array<string, mixed>> */
    public function games(): array
    {
        $columns = ['shortname'];
        foreach (self::GAME_IMAGE_KINDS as $kind) {
            array_push($columns, $kind.'_path', $kind.'_hash', $kind.'_staged_tier');
        }

        return TextOrder::orderBy(DB::table('game'), 'shortname')->get($columns)->map(fn (object $row) => (array) $row)->all();
    }

    /**
     * Says a game picture has no staged copy any more, only while the row
     * still names the path and hash that were promoted. False when an upload
     * or a removal changed the row since the job read it.
     */
    public function clearGameStagedTier(string $shortname, string $kind, string $path, string $hash): bool
    {
        return DB::table('game')
            ->where('shortname', $shortname)->where($kind.'_path', $path)->where($kind.'_hash', $hash)->where($kind.'_staged_tier', 'bucket')
            ->update([$kind.'_staged_tier' => null, 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u')]) > 0;
    }

    /** @return list<string> */
    private function stagedGameArtPaths(): array
    {
        $paths = [];
        foreach ($this->games() as $game) {
            foreach (self::GAME_IMAGE_KINDS as $kind) {
                if (($game[$kind.'_staged_tier'] ?? null) === 'bucket' && ($game[$kind.'_path'] ?? null) !== null) {
                    $paths[] = $game[$kind.'_path'];
                }
            }
        }

        return $paths;
    }
}
