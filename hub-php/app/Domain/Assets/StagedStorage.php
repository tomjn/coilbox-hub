<?php

namespace App\Domain\Assets;

use App\Data\Values;
use App\Http\Middleware\PromotionJobToken;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * What the promotion job and the allowances page do to stored pictures and
 * the staging bucket (#992). These were the Postgres functions granted to the
 * service role only. Nothing here asks who is calling: they are reached only
 * through the promotion job's token ({@see PromotionJobToken})
 * and the moderators' allowances page.
 */
final class StagedStorage
{
    /**
     * Each approved picture still on the staging tier moves to its durable
     * path, keeping the staging path in `blob_path` until the job has deleted
     * the object. Answers with the rows that moved.
     *
     * @param  list<string>  $ids
     * @param  list<string>  $paths  one per id
     * @return list<array{id: string, blob_path: string, blob_path_tier: string}>
     */
    public static function promote(array $ids, array $paths): array
    {
        if (count($ids) !== count($paths)) {
            throw new InvalidArgumentException('promote_assets wants one path per id');
        }
        $wanted = array_combine($ids, $paths);
        $now = Values::now();

        return DB::transaction(function () use ($wanted, $now) {
            $targets = DB::table('asset')->whereIn('id', array_keys($wanted))->where('tier', '<>', 'static')
                ->where('moderation', 'approved')->whereNull('blob_path')->whereNull('bytes_missing_at')
                ->orderBy('id')->lockForUpdate()->get()->all();
            $moved = [];
            foreach ($targets as $target) {
                $target = (array) $target;
                AssetWrites::update([$target], [
                    'path' => $wanted[$target['id']], 'tier' => 'static', 'promoted_at' => $now,
                    'blob_path' => $target['path'], 'blob_path_tier' => $target['tier'],
                ], null);
                $moved[] = ['id' => $target['id'], 'blob_path' => $target['path'], 'blob_path_tier' => $target['tier']];
            }

            return $moved;
        });
    }

    /**
     * Forgets the staging paths of promoted pictures whose staged copy is
     * deleted. Answers how many changed.
     *
     * @param  list<string>  $ids
     */
    public static function clearPromotedBlobPaths(array $ids): int
    {
        return DB::table('asset')->whereIn('id', $ids)->whereNotNull('blob_path')->update(['blob_path' => null, 'blob_path_tier' => null]);
    }

    /**
     * Marks pictures on the takedown list as taken down. Answers how many changed.
     *
     * @param  list<string>  $ids
     */
    public static function recordWithdrawn(array $ids): int
    {
        return DB::table('asset_withdrawal')->whereIn('asset_id', $ids)->whereNull('withdrawn_at')->update(['withdrawn_at' => Values::now()]);
    }

    /**
     * Reserves the paths nothing claims and answers with them, which is the
     * caller's delete list. A path already reserved comes back again, so a run
     * can finish what a dead run started.
     *
     * The reservation row is written first and the claims are read after it
     * with locking reads. An upload claiming the path locks the same
     * reservation row ({@see AssetWrites}, and `GameWrites::setArt` for game
     * art), so whichever commits first wins.
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    public static function reserveDeletions(array $paths, bool $queuedIsClaimed): array
    {
        $paths = array_values(array_unique($paths));
        sort($paths);
        if ($paths === []) {
            return [];
        }
        $gameArt = self::gameArtPaths();
        $releasedBefore = PictureModeration::holdEnds();

        return DB::transaction(function () use ($paths, $queuedIsClaimed, $gameArt, $releasedBefore) {
            $reserved = [];
            foreach ($paths as $path) {
                $fresh = DB::table('staged_object_deletion')->insertOrIgnore(['path' => $path, 'reserved_at' => Values::now()]) === 1;
                $claimed = in_array($path, $gameArt, true)
                    || DB::table('asset')->where('path', $path)->where('tier', '<>', 'static')
                        ->where(fn (Builder $holds) => PictureModeration::holdsStagedBytes($holds, $releasedBefore))
                        ->lockForUpdate()->exists()
                    || ($queuedIsClaimed && DB::table('asset')->where('blob_path', $path)->lockForUpdate()->exists());
                if ($claimed) {
                    if ($fresh) {
                        DB::table('staged_object_deletion')->where('path', $path)->delete();
                    }

                    continue;
                }
                $reserved[] = $path;
            }

            return $reserved;
        }, 3);
    }

    /**
     * Lets go of reservations once their objects are deleted. Answers how
     * many there were.
     *
     * @param  list<string>  $paths
     */
    public static function releaseDeletions(array $paths): int
    {
        return DB::table('staged_object_deletion')->whereIn('path', $paths)->delete();
    }

    /**
     * Pictures and bytes held, by tier and variant.
     *
     * @return list<array{tier: string, variant: string, objects: int, bytes: int}>
     */
    public static function usage(): array
    {
        return array_map(fn ($row) => [
            'tier' => $row->tier, 'variant' => $row->variant, 'objects' => (int) $row->objects, 'bytes' => (int) $row->bytes,
        ], DB::table('asset')->select('tier', 'variant')->selectRaw('count(*) as objects, coalesce(sum(bytes), 0) as bytes')
            ->groupBy('tier', 'variant')->orderBy('tier')->orderBy('variant')->get()->all());
    }

    /** The staging bucket's size in bytes, every object whatever claims it. */
    public static function stagedBytes(): int
    {
        return (int) DB::table('staged_object')->sum('bytes');
    }

    /**
     * Staged objects nothing claims, oldest first: no picture still holding
     * its bytes, no promoted picture still waiting for its staged copy to go,
     * no game's logo, banner or card in the bucket, no widget or skin
     * listing's image, and no lobby server's icon or banner.
     *
     * @return list<array{object_path: string, bytes: int, created_at: string}>
     */
    public static function unclaimed(int $max): array
    {
        $gameArt = self::gameArtPaths();
        $releasedBefore = PictureModeration::holdEnds();
        $query = DB::table('staged_object as o')
            ->whereNotExists(fn (Builder $held) => $held->from('asset as a')->whereColumn('a.path', 'o.path')->where('a.tier', '<>', 'static')
                ->where(fn (Builder $holds) => PictureModeration::holdsStagedBytes($holds, $releasedBefore, 'a.')))
            ->whereNotExists(fn (Builder $queued) => $queued->from('asset as b')->whereColumn('b.blob_path', 'o.path'))
            ->whereNotExists(fn (Builder $widget) => $widget->from('widget as w')->whereColumn('w.image_path', 'o.path'))
            ->whereNotExists(fn (Builder $skin) => $skin->from('skin as s')->whereColumn('s.image_path', 'o.path'))
            ->whereNotExists(fn (Builder $server) => $server->from('lobby_server as ls')
                ->where(fn (Builder $either) => $either->whereColumn('ls.icon_path', 'o.path')->orWhereColumn('ls.banner_path', 'o.path')));
        if ($gameArt !== []) {
            $query->whereNotIn('o.path', $gameArt);
        }

        return array_map(fn ($row) => [
            'object_path' => $row->path,
            'bytes' => (int) $row->bytes,
            'created_at' => Values::timestamp((string) $row->created_at),
        ], $query->orderBy('o.created_at')->orderBy('o.path')->limit(max($max, 0))->get()->all());
    }

    /**
     * The paths a game's logo, banner or card holds in the bucket. Postgres's
     * functions left the card out, which let the sweep delete a staged card.
     *
     * @return list<string>
     */
    private static function gameArtPaths(): array
    {
        $paths = [];
        foreach (['logo', 'banner', 'card'] as $kind) {
            array_push($paths, ...DB::table('game')->where($kind.'_staged_tier', 'bucket')->whereNotNull($kind.'_path')
                ->pluck($kind.'_path')->all());
        }

        return $paths;
    }
}
