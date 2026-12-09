<?php

namespace App\Domain\Games;

use App\Domain\Assets\UnitArt;

/**
 * Unit renders that stand in for a game's own art. On the games listing they
 * fill the card art of a game with none, so every card with renders has a
 * picture at the top. Start units come first, one for each side, and the
 * game's other renders fill the rest. That choice is the same on every visit,
 * so the browser keeps the pictures cached. On a game's page they fill the
 * banner of a game with none.
 */
final class CardArt
{
    /** How many renders one card shows. */
    public const SHOWN = 3;

    /** How many renders stand in for a missing banner. */
    public const BANNER = 7;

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
        $wanted = [];
        foreach ($games as $game) {
            if (GameArt::fromRow($game, 'card') === null && (int) ($game['unit_count'] ?? 0) > 0) {
                $wanted[$game['shortname']] = array_values($sides[$game['shortname']]['commanders'] ?? []);
            }
        }
        $renders = Cached::angledRenders(array_map(fn (array $commanders) => array_column($commanders, 'unit_name'), $wanted));
        $pools = UnitArt::pools(array_map('strval', array_keys($wanted)));

        $art = [];
        foreach ($wanted as $shortname => $commanders) {
            $picked = [];
            foreach ($commanders as $commander) {
                $render = $renders[$shortname][$commander['unit_name']] ?? null;
                if ($render !== null) {
                    $picked[$commander['unit_name']] = $render + ['label' => $commander['label']];
                }
            }
            foreach ($pools[$shortname] ?? [] as $render) {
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

    /**
     * Some of the game's renders, in a new order on each visit, or none.
     *
     * @return list<array{url: string, width: int, height: int, label: string|null, href: string|null}>
     */
    public static function forBanner(string $shortname): array
    {
        $pool = UnitArt::pool($shortname);
        shuffle($pool);

        return array_slice($pool, 0, self::BANNER);
    }
}
