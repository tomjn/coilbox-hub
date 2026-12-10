<?php

namespace App\Domain\Moderation;

use App\Domain\Account\Caller;
use App\Domain\Assets\AssetResolver;
use App\Domain\Assets\AssetRows;
use App\Domain\Assets\PictureModeration;
use App\Domain\Assets\Staging;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * The picture moderation queue, `lib/assets/queue.ts` (issue #114).
 *
 * Reads see every moderation state. They never select `path`: a pending row's path names an
 * object nobody has reviewed, so it stays on the server and the browser gets
 * `/moderation/assets/<id>` instead, which checks `is_moderator()` per request.
 *
 * The three writes take the moderator's own session, so the trail names the
 * decider, and {@see PictureModeration} checks it may moderate.
 */
final class Queue
{
    /**
     * How many pictures one contact sheet shows, and the most one submission
     * may act on. A normal day's uploads in one pass.
     */
    public const PAGE_SIZE = 240;

    /** Deliberately not `path`. */
    private const TILE_COLUMNS = 'id, game, unit_name, map_name, faction_key, icon_type, variant, width, height, bytes, origin, source_archive, seen_at';

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

    /**
     * A map is not scoped to a game, so its caption names none. A unit is, and
     * unit names repeat across games, so its caption does. A faction logo is
     * captioned by its faction key, and an icon by its icon type.
     *
     * @param  array<string, mixed>  $row
     * @return array{name: string, detail: string}
     */
    public static function caption(array $row): array
    {
        if (($row['map_name'] ?? null) !== null) {
            return ['name' => (string) $row['map_name'], 'detail' => (string) $row['variant']];
        }

        return [
            'name' => (string) ($row['faction_key'] ?? $row['icon_type'] ?? $row['unit_name'] ?? ''),
            'detail' => ($row['game'] ?? '').' '.$row['variant'],
        ];
    }

    /**
     * The oldest pending pictures, oldest first, so nothing is pushed off the
     * end for ever. `total` is everything pending, which can be more than a page.
     *
     * `error` is true when the queue could not be read, so an empty sheet is
     * not mistaken for nothing waiting.
     *
     * @return array{waiting: list<array<string, mixed>>, total: int, error: bool}
     */
    public static function fetch(int $limit = self::PAGE_SIZE): array
    {
        try {
            $pending = fn () => DB::table('asset')->where('moderation', 'pending');
            $rows = $pending()->orderBy('seen_at')->limit($limit)->get(AssetRows::columns(self::TILE_COLUMNS))
                ->map(AssetRows::read(...))->all();
            $result = ['rows' => $rows, 'count' => $pending()->count()];
            $error = false;
        } catch (QueryException) {
            $result = ['rows' => [], 'count' => null];
            $error = true;
        }
        $rows = $result['rows'];
        $flagged = self::sourceConflicts(array_column($rows, 'id'));

        return [
            'waiting' => array_map(fn (array $row) => ['id' => $row['id']] + self::caption($row) + [
                'width' => $row['width'],
                'height' => $row['height'],
                'bytes' => $row['bytes'],
                'origin' => $row['origin'],
                'sourceArchive' => $row['source_archive'],
                'sourceConflict' => isset($flagged[$row['id']]),
            ], $rows),
            'total' => $result['count'] ?? count($rows),
            'error' => $error,
        ];
    }

    /**
     * Which of these assets somebody has reported different source bytes for,
     * `fetchSourceConflicts` in `lib/assets/sourceConflict.ts`. A second read
     * rather than an embed, and a failure is no marks rather than no queue.
     *
     * @param  list<string>  $assetIds
     * @return array<string, true>
     */
    public static function sourceConflicts(array $assetIds): array
    {
        if ($assetIds === []) {
            return [];
        }
        try {
            $rows = DB::table('asset_source_conflict')->whereIn('asset_id', $assetIds)->pluck('asset_id')->all();
        } catch (QueryException) {
            return [];
        }
        $out = [];
        foreach ($rows as $assetId) {
            $out[(string) $assetId] = true;
        }

        return $out;
    }

    /**
     * One row's own bytes, in any moderation state, or null when there is no
     * row or a bucket row has no object. Not the public resolver, which refuses
     * unapproved rows and draws placeholders. Any other storage failure throws.
     *
     * @return array{source: 'url', url: string, mime: string}|array{source: 'bytes', bytes: string, mime: string}|null
     */
    public static function fetchObject(Caller $admin, string $id): ?array
    {
        $row = DB::table('asset')->where('id', $id)->first(['path', 'tier', 'mime']);
        $row = $row === null ? null : (array) $row;
        if ($row === null) {
            return null;
        }
        if ($row['tier'] === 'bucket') {
            $bytes = Staging::download($admin, (string) $row['path']);

            return $bytes === null ? null : ['source' => 'bytes', 'bytes' => $bytes, 'mime' => (string) $row['mime']];
        }

        return ['source' => 'url', 'url' => AssetResolver::assetTierUrl((string) $row['tier'], (string) $row['path']), 'mime' => (string) $row['mime']];
    }

    /**
     * One picture's caption, for saying what was just decided. Null when the
     * row cannot be read. Deliberately not `path`, as for the tiles.
     */
    public static function name(string $id): ?string
    {
        try {
            $row = DB::table('asset')->where('id', $id)->first(AssetRows::columns(self::TILE_COLUMNS));
        } catch (QueryException) {
            return null;
        }
        $row = $row === null ? null : (array) $row;
        if ($row === null) {
            return null;
        }
        $caption = self::caption($row);

        return trim($caption['name'].' '.$caption['detail']);
    }

    /** Whether a value off a form or query string may be used as an id at all. */
    public static function isUuid(mixed $value): bool
    {
        return is_string($value) && preg_match(self::UUID, $value) === 1;
    }

    /**
     * The ids a form may act on: uuids only, once each, at most a page.
     *
     * @param  array<mixed>  $values
     * @return list<string>
     */
    public static function pictureIds(array $values): array
    {
        return array_slice(array_values(array_unique(array_filter($values, self::isUuid(...)))), 0, self::PAGE_SIZE);
    }

    /**
     * Approve pictures and return how many moved. Only rows still pending move,
     * so a stale tab cannot undo another moderator's rejection.
     *
     * @param  list<string>  $ids
     */
    public static function approve(Caller $session, array $ids): int
    {
        if ($ids === []) {
            return 0;
        }
        try {
            return PictureModeration::approve($session, $ids);
        } catch (RuntimeException) {
            return 0;
        }
    }

    /** Reject one picture as `editorial` or `safety`. Nothing deletes the row. */
    public static function reject(Caller $session, string $id, string $kind): bool
    {
        try {
            return PictureModeration::reject($session, $id, $kind);
        } catch (RuntimeException|InvalidArgumentException) {
            return false;
        }
    }

    /** Put an editorial rejection back. A safety one stays. */
    public static function return(Caller $session, string $id): bool
    {
        try {
            return PictureModeration::return($session, $id);
        } catch (RuntimeException) {
            return false;
        }
    }
}
