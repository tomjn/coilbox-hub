<?php

namespace App\Domain\Assets;

use App\Data\Values;
use App\Domain\Account\Caller;
use App\Domain\Moderation\Access;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * A moderator's decisions on pictures, and the list of disagreements over
 * approved ones (#992). Each takes the moderator's own session, checks it may
 * moderate, and records the moderator as the one who decided.
 *
 * These were the Postgres functions `approve_assets`, `reject_asset`,
 * `return_asset`, `approved_source_conflicts` and `acknowledge_source_conflict`.
 */
final class PictureModeration
{
    /** An editorial rejection lets go of its staged bytes after this many days. */
    public const EDITORIAL_HOLD_DAYS = 14;

    /**
     * Approves the pictures still pending and answers how many moved, so a
     * stale tab cannot undo another moderator's rejection.
     *
     * @param  list<string>  $ids
     *
     * @throws ModeratorRequired
     */
    public static function approve(Caller $session, array $ids): int
    {
        $moderator = self::moderator($session, 'approving pictures needs can_moderate');

        return AssetWrites::change(fn (Builder $q) => $q->whereIn('id', $ids)->where('moderation', 'pending'),
            ['moderation' => 'approved', 'approval_source' => 'moderator'], $moderator);
    }

    /**
     * Rejects one picture as `safety` or `editorial`. False when it was
     * already rejected or is gone.
     *
     * @throws ModeratorRequired
     * @throws InvalidArgumentException for any other kind
     */
    public static function reject(Caller $session, string $id, string $kind): bool
    {
        $moderator = self::moderator($session, 'rejecting a picture needs can_moderate');
        if (! in_array($kind, ['safety', 'editorial'], true)) {
            throw new InvalidArgumentException('a rejection is either safety or editorial, not '.$kind);
        }

        return AssetWrites::change(fn (Builder $q) => $q->where('id', $id)->where('moderation', '<>', 'rejected'),
            ['moderation' => 'rejected', 'rejection_kind' => $kind], $moderator) > 0;
    }

    /**
     * Puts a rejected picture back in the queue. Never a safety rejection, and
     * never an editorial one whose staged bytes the hold has let go of.
     *
     * @throws ModeratorRequired
     */
    public static function return(Caller $session, string $id): bool
    {
        $moderator = self::moderator($session, 'returning a picture to the queue needs can_moderate');
        $releasedBefore = self::holdEnds();

        return AssetWrites::change(fn (Builder $q) => $q->where('id', $id)->where('moderation', 'rejected')
            ->where('rejection_kind', '<>', 'safety')
            ->where(fn (Builder $held) => self::holdsStagedBytes($held, $releasedBefore)),
            ['moderation' => 'pending', 'rejection_kind' => null, 'approval_source' => null], $moderator) > 0;
    }

    /**
     * Open disagreements over approved pictures, oldest first, each carrying
     * the `total` open.
     *
     * @return list<array<string, mixed>>
     *
     * @throws ModeratorRequired
     */
    public static function approvedSourceConflicts(Caller $session, int $limit): array
    {
        self::moderator($session, 'the list is for moderators');
        $open = fn () => DB::table('asset_source_conflict as c')->join('asset as a', 'a.id', '=', 'c.asset_id')
            ->where('a.moderation', 'approved')->whereNull('c.acknowledged_at');
        $rows = $limit <= 0 ? [] : $open()
            ->select('c.id', 'c.asset_id', 'a.game', 'a.unit_name', 'a.map_name', 'a.faction_key', 'a.variant',
                'c.source_archive', 'c.held_source_hash', 'c.reported_source_hash', 'c.reported_by', 'a.uploaded_by', 'c.at')
            ->orderBy('c.at')->orderBy('c.id')->limit($limit)->get()->all();
        $total = $rows === [] ? 0 : $open()->count();

        return array_map(fn ($row) => [
            'conflict_id' => (int) $row->id,
            'asset_id' => $row->asset_id,
            'game' => $row->game,
            'unit_name' => $row->unit_name,
            'map_name' => $row->map_name,
            'faction_key' => $row->faction_key,
            'variant' => $row->variant,
            'source_archive' => $row->source_archive,
            'held_source_hash' => $row->held_source_hash,
            'reported_source_hash' => $row->reported_source_hash,
            'reported_by' => $row->reported_by,
            'uploaded_by' => $row->uploaded_by,
            'at' => Values::timestamp((string) $row->at),
            'total' => $total,
        ], $rows);
    }

    /**
     * Marks one disagreement as looked at. False when it was already.
     *
     * @throws ModeratorRequired
     */
    public static function acknowledgeSourceConflict(Caller $session, int $conflictId): bool
    {
        $moderator = self::moderator($session, 'clearing a disagreement needs can_moderate');

        return DB::transaction(function () use ($conflictId, $moderator) {
            $conflict = DB::table('asset_source_conflict as c')->join('asset as a', 'a.id', '=', 'c.asset_id')
                ->where('c.id', $conflictId)->whereNull('c.acknowledged_at')
                ->select('a.id as asset_id', 'a.uploaded_by')->lockForUpdate()->first();
            if ($conflict === null) {
                return false;
            }
            $now = Values::now();
            DB::table('asset_source_conflict')->where('id', $conflictId)->update(['acknowledged_at' => $now, 'acknowledged_by' => $moderator]);
            DB::table('asset_event')->insert([
                'asset_id' => $conflict->asset_id, 'action' => 'conflict_acknowledged', 'actor' => $moderator,
                'uploader' => $conflict->uploaded_by, 'at' => $now,
            ]);

            return true;
        });
    }

    /**
     * Narrows to pictures still holding their staged bytes: on the static
     * tier, or not an editorial rejection older than the hold.
     */
    public static function holdsStagedBytes(Builder $query, string $releasedBefore, string $prefix = ''): Builder
    {
        return $query->where($prefix.'tier', 'static')
            ->orWhere($prefix.'moderation', '<>', 'rejected')
            ->orWhere($prefix.'rejection_kind', '<>', 'editorial')
            ->orWhere($prefix.'updated_at', '>=', $releasedBefore);
    }

    /** Updated before this, an editorial rejection no longer holds its staged bytes. */
    public static function holdEnds(): string
    {
        return CarbonImmutable::now('UTC')->subDays(self::EDITORIAL_HOLD_DAYS)->format('Y-m-d H:i:s.u');
    }

    /** The moderator's account id. */
    private static function moderator(Caller $session, string $refusal): string
    {
        $userId = $session->userId();
        if ($userId === null || ! Access::isModerator($session)) {
            throw new ModeratorRequired($refusal);
        }

        return $userId;
    }
}
