<?php

namespace App\Domain\Games;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The wire shape of `GET /api/v1/games/{shortname}/factions`: every side a
 * game has, with the words its owner wrote for each. Coilbox renders the
 * description itself, so it travels as the Markdown that was written.
 *
 * Random is kept. Coilbox knows a game's sides by key and decides for itself
 * what to draw.
 */
final class FactionList
{
    public const FORMAT = 'coilbox-hub-factions';

    public const VERSION = 1;

    /**
     * Null for a game nobody holds, or a hidden one.
     *
     * @return array{game: array, factions: list<array>}|null
     *
     * @throws QueryException when the read fails
     */
    public static function load(string $shortname): ?array
    {
        $game = Viewer::anyone()->games(DB::table('game as g'))->where('g.shortname', $shortname)->first(['g.id', 'g.shortname']);
        if ($game === null) {
            return null;
        }
        $factions = DB::table('game_faction')->where('game_id', $game->id)->orderBy('id')
            ->get(['key', 'name', 'tagline', 'description'])->map(fn (object $row) => (array) $row)->all();

        return ['game' => ['shortname' => $game->shortname], 'factions' => $factions];
    }

    /** @param array{game: array, factions: list<array>} $loaded */
    public static function body(array $loaded): array
    {
        return [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'shortname' => $loaded['game']['shortname'],
            'factions' => array_map(fn (array $faction) => [
                'key' => $faction['key'],
                'name' => $faction['name'],
                'tagline' => $faction['tagline'] ?? null,
                'description' => $faction['description'] ?? null,
            ], $loaded['factions']),
        ];
    }
}
