<?php

namespace App\Domain\Games;

use App\Domain\Assets\PicturePathReserved;
use App\Support\Values;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Writes an owner or a moderator makes to a game and the rows under it
 * (#1001), and the rules on them:
 *
 * - Only the game's owner or a moderator changes a game, its sides, its units
 *   and its download sources. {@see Editor::editable()} says which of the two
 *   the visitor is, and each write here checks it again in its own statement.
 * - They change only the columns in {@see COLUMNS}, and download sources
 *   whole. Other columns, such as the art, hiding and featuring, are written
 *   by the code that owns them, after its own check.
 */
final class GameWrites
{
    /**
     * The columns an owner or a moderator may change, by table.
     *
     * @var array<string, list<string>>
     */
    public const COLUMNS = [
        'game' => ['display_name', 'description', 'links', 'conquest_factions'],
        'game_faction' => ['tagline', 'description'],
        'game_unit' => ['snippet'],
    ];

    /** Columns stored as JSON. */
    private const JSON = ['links', 'conquest_factions'];

    /** The art kinds and the columns each writes. */
    private const ART = ['logo', 'banner', 'card'];

    /**
     * Changes the rows of `$table` that belong to the editor's game and match
     * `$where`. Answers how many rows that was. None means the row is gone or
     * the editor may no longer change the game.
     *
     * @param  array{id: string, moderator: bool}  $editor  from {@see Editor::editable()}
     * @param  array<string, mixed>  $where
     * @param  array<string, mixed>  $values
     */
    public static function update(string $table, array $editor, string $userId, array $where, array $values): int
    {
        $refused = array_diff(array_keys($values), self::COLUMNS[$table] ?? []);
        if ($refused !== []) {
            throw new InvalidArgumentException('An owner may not change '.$table.'.'.implode(', ', $refused).'.');
        }
        foreach (self::JSON as $column) {
            if (array_key_exists($column, $values)) {
                $values[$column] = Values::json($values[$column]);
            }
        }
        if ($table !== 'game_faction') {
            $values['updated_at'] = now('UTC')->format('Y-m-d H:i:s.u');
        }

        return DB::transaction(function () use ($table, $editor, $userId, $where, $values) {
            $ids = self::editable($table, $editor, $userId)->where($where)->lockForUpdate()->pluck($table.'.id')->all();
            if ($ids !== []) {
                DB::table($table)->whereIn('id', $ids)->update($values);
            }

            return count($ids);
        });
    }

    /**
     * Replaces the game's download sources with `$downloads`, in order.
     * False when the editor may no longer change the game.
     *
     * @param  array{id: string, moderator: bool}  $editor  from {@see Editor::editable()}
     * @param  list<array{kind: string, value: string, asset?: string, filename?: string}>  $downloads
     */
    public static function replaceDownloadSources(array $editor, string $userId, array $downloads): bool
    {
        return DB::transaction(function () use ($editor, $userId, $downloads) {
            if (! self::editable('game', $editor, $userId)->lockForUpdate()->exists()) {
                return false;
            }
            DB::table('game_download_source')->where('game_id', $editor['id'])->delete();
            $rows = [];
            foreach ($downloads as $index => $download) {
                $rows[] = [
                    'game_id' => $editor['id'],
                    'kind' => $download['kind'],
                    'value' => $download['value'],
                    'asset' => $download['asset'] ?? null,
                    'filename' => $download['filename'] ?? null,
                    'sort_order' => $index,
                ];
            }
            if ($rows !== []) {
                DB::table('game_download_source')->insert($rows);
            }

            return true;
        });
    }

    /**
     * Sets a game's logo, banner or card to a staged copy in the bucket, or
     * clears it when `$path` is null. The caller has checked who may. A path
     * the promotion job has reserved for deletion is refused, with the lock
     * `StagedStorage::reserveDeletions` takes, so the picture is not deleted under
     * the row that names it.
     *
     * @throws PicturePathReserved when the promotion job has the path reserved
     * @throws RuntimeException when the write fails
     */
    public static function setArt(string $gameId, string $kind, ?string $path, ?string $hash = null): void
    {
        if (! in_array($kind, self::ART, true)) {
            throw new InvalidArgumentException('No game art kind '.$kind.'.');
        }
        DB::transaction(function () use ($gameId, $kind, $path, $hash) {
            if ($path !== null && DB::table('staged_object_deletion')->where('path', $path)->lockForUpdate()->exists()) {
                throw new PicturePathReserved($path);
            }
            DB::table('game')->where('id', $gameId)->update([
                $kind.'_path' => $path,
                $kind.'_hash' => $path === null ? null : $hash,
                $kind.'_staged_tier' => $path === null ? null : 'bucket',
                'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
        });
    }

    /** The rows of `$table` under the editor's game, kept to those they may change. */
    private static function editable(string $table, array $editor, string $userId): Builder
    {
        $gameId = $table.'.'.($table === 'game' ? 'id' : 'game_id');
        $query = DB::table($table)->where($gameId, $editor['id']);
        if (! $editor['moderator']) {
            $query->whereExists(fn (Builder $owned) => $owned->from('game as og')->whereColumn('og.id', $gameId)->where('og.owner_user_id', $userId));
        }

        return $query;
    }
}
