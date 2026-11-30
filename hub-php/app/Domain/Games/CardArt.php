<?php

namespace App\Domain\Games;

use App\Domain\Assets\UnitArt;
use App\Supabase\Supabase;

/**
 * Unit renders that stand in for a game's card art on the games listing, so
 * every card with renders has a picture at the top. Start units come first,
 * one for each side, and the game's other renders fill the rest. The choice
 * is the same on every visit, so the browser keeps the pictures cached.
 */
final class CardArt
{
    /** How many renders one card shows. */
    public const SHOWN = 3;

    /**
     * Renders for each game that has no card art of its own, keyed by
     * shortname. A game with none is left out.
     *
     * @param  list<array<string, mixed>>  $games
     * @param  array<string, array<string, mixed>>  $sides  as {@see Cached::gameSides()}
     * @return array<string, list<array{url: string, width: int, height: int, label: string|null}>>
     */
    public static function forGames(array $games, array $sides): array
    {
        if (! Supabase::readable()) {
            return [];
        }
        $wanted = [];
        foreach ($games as $game) {
            if (GameArt::fromRow($game, 'card') === null && (int) ($game['unit_count'] ?? 0) > 0) {
                $wanted[$game['shortname']] = array_values($sides[$game['shortname']]['commanders'] ?? []);
            }
        }
        $renders = Cached::angledRenders(array_map(fn (array $commanders) => array_column($commanders, 'unit_name'), $wanted));

        $art = [];
        foreach ($wanted as $shortname => $commanders) {
            $picked = [];
            foreach ($commanders as $commander) {
                $render = $renders[$shortname][$commander['unit_name']] ?? null;
                if ($render !== null) {
                    $picked[$commander['unit_name']] = $render + ['label' => $commander['label']];
                }
            }
            foreach (UnitArt::pool((string) $shortname) as $render) {
                if (count($picked) >= self::SHOWN) {
                    break;
                }
                $picked[$render['unit']] ??= ['url' => $render['url'], 'width' => $render['width'], 'height' => $render['height'], 'label' => $render['label']];
            }
            if ($picked !== []) {
                $art[$shortname] = array_slice(array_values($picked), 0, self::SHOWN);
            }
        }

        return $art;
    }
}
