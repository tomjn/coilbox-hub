<?php

namespace App\Domain\Assets;

use App\Domain\Games\Cached;
use App\Supabase\Supabase;
use App\Supabase\SupabaseException;
use App\Support\HubCache;

/**
 * One approved unit render to show as artwork, such as on the 404 page. Draw it
 * with `<x-ui.unit-art>`.
 *
 * Each game's choice of renders is read once an hour and cached, so a page
 * that shows one costs a cache read. A game's renders are sampled in order of
 * their content hash, which mixes factions and unit types where the unit name
 * order would not.
 */
final class UnitArt
{
    /** The three quarter view, which reads best on its own. */
    public const ANGLE = 'angled';

    /** How many of a game's renders are kept to choose from. */
    public const POOL = 24;

    /** How many games a random pick tries before it gives up. */
    private const TRIES = 3;

    /**
     * A render from the given game, or from a random game, or null when the
     * hub holds none.
     *
     * @return array{url: string, width: int, height: int, game: string, unit: string, label: string|null, gameName: string|null, href: string|null}|null
     */
    public static function pick(?string $game = null): ?array
    {
        if (! Supabase::readable()) {
            return null;
        }
        // Artwork never takes a page down, so any failure to read it draws no art.
        try {
            $games = $game !== null ? [$game] : self::someGames();
            foreach ($games as $shortname) {
                $pool = self::pool($shortname);
                if ($pool !== []) {
                    return $pool[array_rand($pool)];
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    /**
     * A game's renders to choose from, each with its unit's name and page when
     * the catalogue knows the unit. Empty when the game has none or the read
     * failed. A failed read is not cached.
     *
     * @return list<array{url: string, width: int, height: int, game: string, unit: string, label: string|null, gameName: string|null, href: string|null}>
     */
    public static function pool(string $game): array
    {
        try {
            return HubCache::remember('unit-art:v1:'.$game, [HubCache::ASSETS, HubCache::GAMES], HubCache::HOURS, fn () => self::load($game));
        } catch (SupabaseException) {
            return [];
        }
    }

    /** @return list<array<string, mixed>> */
    private static function load(string $game): array
    {
        $supabase = Supabase::anon();
        $rows = $supabase->from('asset')
            ->select('unit_name, tier, path, width, height')
            ->eq('moderation', 'approved')
            ->eq('game', $game)
            ->eq('variant', Asset::unitRenderVariantPrefix().self::ANGLE)
            ->not('unit_name', 'is', null)
            ->is('bytes_missing_at', null)
            ->order('hash')
            ->limit(self::POOL)
            ->get();
        if ($rows === []) {
            return [];
        }

        $labels = [];
        foreach ($supabase->from('game_unit')
            ->select('unit_name, full_name, removed_at, game!inner(shortname)')
            ->eq('game.shortname', $game)
            ->in('unit_name', array_column($rows, 'unit_name'))
            ->get() as $unit) {
            // A retired unit keeps its render but is not named, so the caption never leads to an old page.
            if ($unit['removed_at'] === null) {
                $labels[$unit['unit_name']] = $unit['full_name'] ?? $unit['unit_name'];
            }
        }
        $gameName = self::gameNames()[$game] ?? null;

        return array_map(fn (array $row) => [
            'url' => AssetResolver::assetTierUrl($row['tier'], $row['path']),
            'width' => (int) $row['width'],
            'height' => (int) $row['height'],
            'game' => $game,
            'unit' => $row['unit_name'],
            'label' => $labels[$row['unit_name']] ?? null,
            'gameName' => $gameName,
            'href' => isset($labels[$row['unit_name']]) ? '/games/'.rawurlencode($game).'/units/'.rawurlencode($row['unit_name']) : null,
        ], $rows);
    }

    /**
     * A few games that list units, in random order. Games with no units have
     * no renders, so a fresh local database asks for nothing.
     *
     * @return list<string>
     */
    private static function someGames(): array
    {
        $games = array_keys(array_filter(self::unitCounts(), fn (int $count) => $count > 0));
        shuffle($games);

        return array_slice($games, 0, self::TRIES);
    }

    /** @return array<string, int> */
    private static function unitCounts(): array
    {
        $counts = [];
        foreach (Cached::gamesListing()['games'] as $game) {
            $counts[$game['shortname']] = (int) ($game['unit_count'] ?? 0);
        }

        return $counts;
    }

    /** @return array<string, string> */
    private static function gameNames(): array
    {
        $names = [];
        foreach (Cached::gamesListing()['games'] as $game) {
            $names[$game['shortname']] = $game['display_name'] ?? $game['shortname'];
        }

        return $names;
    }
}
