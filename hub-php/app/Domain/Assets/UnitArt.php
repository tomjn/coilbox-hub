<?php

namespace App\Domain\Assets;

use App\Domain\Games\Cached;
use App\Domain\Games\Viewer;
use App\Support\HubCache;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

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
            return HubCache::remember('unit-art:v1:'.$game, [HubCache::ASSETS, HubCache::GAMES], HubCache::HOURS, fn () => self::load([$game])[$game]);
        } catch (QueryException) {
            return [];
        }
    }

    /**
     * {@see pool()} for several games, by shortname, in one cached read and
     * two queries whatever the number of games (#990).
     *
     * @param  list<string>  $games
     * @return array<string, list<array<string, mixed>>>
     */
    public static function pools(array $games): array
    {
        $games = array_values(array_unique($games));
        sort($games, SORT_STRING);
        if ($games === []) {
            return [];
        }
        try {
            return HubCache::remember('unit-art:v1:'.sha1(json_encode($games)), [HubCache::ASSETS, HubCache::GAMES], HubCache::HOURS, fn () => self::load($games));
        } catch (QueryException) {
            return array_fill_keys($games, []);
        }
    }

    /**
     * Each game's first {@see POOL} renders by content hash, and the names of
     * their units.
     *
     * @param  list<string>  $games
     * @return array<string, list<array<string, mixed>>>
     */
    private static function load(array $games): array
    {
        $ranked = DB::table('asset')
            ->where('moderation', 'approved')
            ->whereIn('game', $games)
            ->where('variant', Asset::unitRenderVariantPrefix().self::ANGLE)
            ->whereNotNull('unit_name')
            ->whereNull('bytes_missing_at')
            ->select('game', 'unit_name', 'tier', 'path', 'width', 'height', 'hash')
            ->selectRaw('row_number() over (partition by game order by hash is null, hash, id) as place');
        $rows = DB::query()->fromSub($ranked, 'r')->where('r.place', '<=', self::POOL)->orderBy('r.game')->orderBy('r.place')->get();

        $labels = [];
        if ($rows->isNotEmpty()) {
            $units = DB::table('game_unit as u')->join('game as g', 'g.id', '=', 'u.game_id')
                ->whereIn('g.shortname', $games)
                ->whereIn('u.unit_name', $rows->pluck('unit_name')->unique()->values()->all());
            foreach (Viewer::anyone()->games($units)->get(['g.shortname', 'u.unit_name', 'u.full_name', 'u.removed_at']) as $unit) {
                // A retired unit keeps its render but is not named, so the caption never leads to an old page.
                if ($unit->removed_at === null) {
                    $labels[$unit->shortname][$unit->unit_name] = $unit->full_name ?? $unit->unit_name;
                }
            }
        }
        $gameNames = self::gameNames();

        $pools = array_fill_keys($games, []);
        foreach ($rows as $row) {
            $label = $labels[$row->game][$row->unit_name] ?? null;
            $pools[$row->game][] = [
                'url' => AssetResolver::assetTierUrl($row->tier, $row->path),
                'width' => (int) $row->width,
                'height' => (int) $row->height,
                'game' => $row->game,
                'unit' => $row->unit_name,
                'label' => $label,
                'gameName' => $gameNames[$row->game] ?? null,
                'href' => $label !== null ? '/games/'.rawurlencode($row->game).'/units/'.rawurlencode($row->unit_name) : null,
            ];
        }

        return $pools;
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
