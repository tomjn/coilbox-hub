<?php

namespace App\Domain\Assets;

use App\Auth\HubAccounts;
use App\Domain\Firehose\Firehose;
use App\Domain\Points\PicturePoints;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Every insert and update of an `asset` row (#992), with the rules and the
 * writes around it, in the same transaction:
 *
 * - A bucket picture may not claim a path the promotion job has reserved.
 * - Taking over another account's picture needs `can_replace_any_asset`.
 * - A safety rejection is final.
 * - Approval forgets the upload address.
 * - A change of moderation state or uploader is kept in `asset_event`.
 * - A promoted picture rejected on safety grounds goes on the takedown list.
 * - A side's logo follows its approved, promoted picture.
 * - Community points follow approval ({@see PicturePoints}).
 * - An approved minimap is added to the map's firehose post ({@see Firehose}).
 *
 * `$actor` is the account making the change, or null for the hub itself, in
 * which case events name the uploader.
 */
final class AssetWrites
{
    /** Defaults the table had on insert. */
    private const DEFAULTS = ['tier' => 'bucket', 'moderation' => 'pending'];

    /**
     * Inserts one picture and answers its id.
     *
     * @param  array<string, mixed>  $row
     */
    public static function insert(array $row, ?string $actor): string
    {
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        $row = AssetRows::write($row) + self::DEFAULTS + ['seen_at' => $now, 'created_at' => $now, 'updated_at' => $now];
        $row['id'] ??= (string) Str::uuid();

        return DB::transaction(function () use ($row, $actor) {
            self::refuseReservedPath($row);
            DB::table('asset')->insert($row);
            self::after($actor, null, $row);

            return $row['id'];
        });
    }

    /**
     * Applies one change to the rows `$where` picks, locked in one
     * transaction, and answers how many there were.
     *
     * @param  \Closure(Builder): mixed  $where
     * @param  array<string, mixed>  $values
     */
    public static function change(\Closure $where, array $values, ?string $actor): int
    {
        return DB::transaction(function () use ($where, $values, $actor) {
            $query = DB::table('asset');
            $where($query);
            $targets = array_map(fn ($row) => (array) $row, $query->orderBy('id')->lockForUpdate()->get()->all());

            return self::update($targets, $values, $actor);
        });
    }

    /**
     * Applies one change to rows the caller has chosen and locked, inside its
     * transaction, and answers how many there were.
     *
     * @param  list<array<string, mixed>>  $targets  whole stored rows
     * @param  array<string, mixed>  $values
     */
    public static function update(array $targets, array $values, ?string $actor): int
    {
        if ($targets === []) {
            return 0;
        }
        $changes = AssetRows::write($values);
        $changes['updated_at'] = now('UTC')->format('Y-m-d H:i:s.u');
        foreach ($targets as $target) {
            self::before($target, array_merge($target, $changes), array_keys($values));
        }
        DB::table('asset')->whereIn('id', array_column($targets, 'id'))->update($changes);
        foreach ($targets as $target) {
            self::after($actor, $target, array_merge($target, $changes));
        }

        return count($targets);
    }

    /**
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     * @param  list<string>  $set  the columns the change sets
     */
    private static function before(array $old, array $new, array $set): void
    {
        if (array_intersect($set, ['path', 'tier']) !== []) {
            self::refuseReservedPath($new);
        }
        if (in_array('uploaded_by', $set, true) && ($new['uploaded_by'] ?? null) !== null
            && $new['uploaded_by'] !== ($old['uploaded_by'] ?? null) && ! self::mayReplaceAnyAsset((string) $new['uploaded_by'])) {
            throw new PictureTakeoverRefused;
        }
        if ($old['moderation'] === 'rejected' && $old['rejection_kind'] === 'safety') {
            foreach (['moderation', 'rejection_kind', 'path', 'tier', 'hash', 'source_hash'] as $column) {
                if (self::distinct($old[$column] ?? null, $new[$column] ?? null)) {
                    throw new SafetyRejectionIsFinal((string) $old['id']);
                }
            }
        }
    }

    /**
     * The lock on the reservation row is the one {@see StagedStorage::reserveDeletions()}
     * takes, so whichever commits first wins.
     *
     * @param  array<string, mixed>  $row
     */
    private static function refuseReservedPath(array $row): void
    {
        if (($row['tier'] ?? null) === 'bucket'
            && DB::table('staged_object_deletion')->where('path', $row['path'])->lockForUpdate()->exists()) {
            throw new PicturePathReserved((string) $row['path']);
        }
    }

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>  $new
     */
    private static function after(?string $actor, ?array $old, array $new): void
    {
        if ($old !== null && $new['moderation'] === 'approved' && $old['moderation'] !== 'approved') {
            DB::table('asset_upload_ip')->where('asset_id', $new['id'])->delete();
        }
        self::recordEvent($actor, $old, $new);
        if ($old !== null) {
            self::recordWithdrawal($old, $new);
        }
        self::syncFactionLogo($old, $new);
        PicturePoints::changed($old, $new);
        if (($new['map_name'] ?? null) !== null && $new['variant'] === Asset::MAP_MINIMAP_VARIANT
            && $new['moderation'] === 'approved' && ($old === null || $old['moderation'] !== 'approved')) {
            Firehose::minimapApproved((string) $new['map_name']);
        }
    }

    /**
     * A replacement by another account, and every change of moderation state
     * worth a row.
     *
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>  $new
     */
    private static function recordEvent(?string $actor, ?array $old, array $new): void
    {
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        if ($old !== null && ($new['uploaded_by'] ?? null) !== null && self::distinct($new['uploaded_by'], $old['uploaded_by'] ?? null)) {
            DB::table('asset_event')->insert([
                'asset_id' => $new['id'], 'action' => 'replaced', 'actor' => $new['uploaded_by'], 'uploader' => $old['uploaded_by'], 'at' => $now,
            ]);
        }
        if ($old !== null
            && ! self::distinct($new['moderation'], $old['moderation'])
            && ! self::distinct($new['rejection_kind'] ?? null, $old['rejection_kind'] ?? null)
            && ! ($new['moderation'] === 'approved' && self::distinct($new['hash'], $old['hash']))) {
            return;
        }
        $recorded = match ($new['moderation']) {
            'approved' => match ($new['approval_source'] ?? null) {
                'seed' => 'seeded',
                'bypass' => 'bypassed',
                default => 'approved',
            },
            'rejected' => 'rejected',
            // Pending is only worth a row when something came back to it.
            default => $old !== null ? 'returned' : null,
        };
        if ($recorded === null) {
            return;
        }
        $displayName = null;
        $providerName = null;
        // Who uploaded it, by name, on a safety rejection only (#146).
        if ($recorded === 'rejected' && ($new['rejection_kind'] ?? null) === 'safety' && ($new['uploaded_by'] ?? null) !== null) {
            [$displayName, $providerName] = self::uploaderNames((string) $new['uploaded_by']);
        }
        DB::table('asset_event')->insert([
            'asset_id' => $new['id'],
            'action' => $recorded,
            'rejection_kind' => $new['rejection_kind'] ?? null,
            'actor' => $actor ?? ($new['uploaded_by'] ?? null),
            'uploader' => $new['uploaded_by'] ?? null,
            'at' => $now,
            'uploader_display_name' => $displayName,
            'uploader_provider_name' => $providerName,
        ]);
    }

    /**
     * A promoted picture rejected on safety grounds goes on the takedown list,
     * once.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $new
     */
    private static function recordWithdrawal(array $old, array $new): void
    {
        if ($new['moderation'] !== 'rejected' || ($new['rejection_kind'] ?? null) !== 'safety') {
            return;
        }
        if ($old['moderation'] === 'rejected' && ($old['rejection_kind'] ?? null) === 'safety') {
            return;
        }
        if ($new['tier'] !== 'static') {
            return;
        }
        if (! DB::table('asset_withdrawal')->where('asset_id', $new['id'])->exists()) {
            DB::table('asset_withdrawal')->insert(['asset_id' => $new['id'], 'path' => $new['path'], 'at' => now('UTC')->format('Y-m-d H:i:s.u')]);
        }
    }

    /**
     * A side's logo follows its approved, promoted picture and is cleared when
     * that picture is rejected.
     *
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>  $new
     */
    private static function syncFactionLogo(?array $old, array $new): void
    {
        if (($new['faction_key'] ?? null) === null) {
            return;
        }
        $wasLive = $old !== null && $old['moderation'] === 'approved' && $old['tier'] === 'static';
        $wasRejected = $old !== null && $old['moderation'] === 'rejected';
        if ($new['moderation'] === 'approved' && $new['tier'] === 'static' && ! $wasLive) {
            $values = ['logo_path' => $new['path'], 'logo_hash' => $new['hash']];
            $samePath = null;
        } elseif ($new['moderation'] === 'rejected' && ! $wasRejected) {
            $values = ['logo_path' => null, 'logo_hash' => null];
            $samePath = $new['path'];
        } else {
            return;
        }
        $gameId = DB::table('game')->where('shortname', $new['game'])->value('id');
        if ($gameId === null) {
            return;
        }
        $update = DB::table('game_faction')->where('game_id', $gameId)->where('key', $new['faction_key']);
        if ($samePath !== null) {
            $update->where('logo_path', $samePath);
        }
        $update->update($values);
    }

    private static function mayReplaceAnyAsset(string $userId): bool
    {
        return DB::table('user_capability')->where('user_id', $userId)->where('capability', 'can_replace_any_asset')->exists();
    }

    /**
     * The uploader's display name, and the name their sign in provider gave.
     *
     * @return array{0: ?string, 1: ?string}
     */
    private static function uploaderNames(string $userId): array
    {
        $displayName = DB::table('profile')->where('user_id', $userId)->value('display_name');
        $metadata = HubAccounts::user(strtolower($userId))['user_metadata'] ?? [];
        $provider = null;
        foreach (['preferred_username', 'user_name', 'full_name', 'name'] as $key) {
            $value = $metadata[$key] ?? null;
            if (is_string($value) && trim($value, ' ') !== '') {
                $provider = trim($value, ' ');
                break;
            }
        }

        return [$displayName, $provider];
    }

    /** `is distinct from` on stored values. */
    private static function distinct(mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null) {
            return $a !== $b;
        }

        return (string) $a !== (string) $b;
    }
}
