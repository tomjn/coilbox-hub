<?php

namespace App\Domain\Games;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The queue of download sources coilbox has offered and nobody has decided yet
 * (#408).
 *
 * Nobody may read offers but the game's owner and moderators, so the page
 * asks who is looking (`editableGame`, or the moderation check) before it
 * asks what is waiting.
 *
 * Deciding an offer writes, and is ported with the editing pages.
 */
final class Offers
{
    /**
     * Every offer still waiting, oldest first, for one game or for all of them.
     *
     * Oldest first because that is the order somebody should work through them
     * in, and the same order the ownership queue reads. Each offer is
     * `['id', 'shortname', 'kind', 'value', 'asset', 'filename', 'created_at']`.
     * Empty when the read fails.
     *
     * @return list<array<string, mixed>>
     */
    public static function fetchDownloadOffers(?string $gameId = null): array
    {
        $query = DB::table('game_download_offer as o')
            ->leftJoin('game as g', 'g.id', '=', 'o.game_id')
            ->where('o.state', 'held')
            ->orderBy('o.created_at')
            ->orderBy('o.id');
        if ($gameId !== null && $gameId !== '') {
            $query->where('o.game_id', $gameId);
        }

        try {
            $rows = $query->get(['o.id', 'o.kind', 'o.value', 'o.asset', 'o.filename', 'o.created_at', 'g.shortname'])
                ->map(fn (object $row) => Stored::row($row, times: ['created_at']))->all();
        } catch (QueryException $error) {
            Log::error('fetchDownloadOffers: the queue could not be read', ['error' => $error->getMessage()]);

            return [];
        }

        return array_map(fn (array $row) => [
            'id' => (int) $row['id'],
            'shortname' => $row['shortname'] ?? '',
            'kind' => $row['kind'],
            'value' => $row['value'],
            'asset' => $row['asset'] ?? null,
            'filename' => $row['filename'] ?? null,
            'created_at' => $row['created_at'],
        ], $rows);
    }
}
