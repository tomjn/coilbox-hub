<?php

namespace App\Domain\Games;

use App\Domain\Assets\Asset;
use App\Domain\Assets\AssetResolver;
use App\Domain\Assets\Have;
use App\Domain\Assets\UnitArt;
use App\Supabase\Supabase;
use App\Supabase\SupabaseException;
use App\Support\HubCache;

/**
 * The games catalog's reads, held between requests, `lib/games/cached.ts`.
 * Every write clears them by tag straight away, so the long life only bounds
 * an edit made straight in the database. Long, because a crawler walks every
 * unit page. Reads that draw pictures carry the assets tag too, because an
 * approved buildpic changes a cell.
 *
 * Every loader reads through the anonymous client, so what is cached is what
 * anybody may see.
 */
final class Cached
{
    private const LIFE = HubCache::WEEKS;

    /** @return array{games: list<array>, error: string|null} */
    public static function gamesListing(): array
    {
        return self::remember('games:listing', [HubCache::GAMES, HubCache::DOWNLOADS], function () {
            if (! Supabase::readable()) {
                return ['games' => [], 'error' => null];
            }

            return Query::fetchGames(Supabase::anon());
        });
    }

    /** @param list<string> $shortnames @return array<string, array> */
    public static function gameSides(array $shortnames): array
    {
        return self::remember('games:sides:'.implode(',', $shortnames), [HubCache::GAMES, HubCache::ASSETS], function () use ($shortnames) {
            if (! Supabase::readable()) {
                return [];
            }

            return Sides::loadGameSides(Supabase::anon(), $shortnames);
        });
    }

    /** One game's page, or null for a shortname nobody holds. */
    public static function gamePage(string $shortname): ?array
    {
        // v4: downloads gained the hub mirrors' copies. Bump when the shape changes, so a deploy does not serve week old entries without them.
        return self::remember('games:page:v4:'.$shortname, [HubCache::GAMES, HubCache::DOWNLOADS], function () use ($shortname) {
            if (! Supabase::readable()) {
                return null;
            }

            return Page::loadGamePage(Supabase::anon(), $shortname);
        });
    }

    /** Every release a game has, newest report first. Empty when the read fails. @return list<string> */
    public static function gameReleases(string $shortname): array
    {
        return self::remember('games:releases:'.$shortname, [HubCache::GAMES], function () use ($shortname) {
            if (! Supabase::readable()) {
                return [];
            }

            return array_map(fn (array $release) => $release['version'], Changes::loadGameReleases(Supabase::anon(), $shortname) ?? []);
        });
    }

    /**
     * One page of a game's units, with a buildpic per cell. The shelf hides
     * what a player can never reach and every level of a morph chain but its
     * base, both inside the query, because filtering after paging would shift
     * every window and lie with the count.
     *
     * @return array{units: list<array{unit: array, picture: array}>, count: int, error: string|null}
     */
    public static function unitGrid(string $shortname, array $filters): array
    {
        return self::remember('games:grid:'.$shortname.':'.json_encode($filters), [HubCache::GAMES, HubCache::ASSETS], function () use ($shortname, $filters) {
            if (! Supabase::readable()) {
                return ['units' => [], 'count' => 0, 'error' => null];
            }
            $supabase = Supabase::anon();
            $exclude = [...Units::unbuildableUnits($supabase, $shortname), ...Units::morphedAwayUnits($supabase, $shortname)];
            $grid = Units::loadUnitGrid($supabase, $shortname, $filters, $exclude);
            $pictures = Units::unitBuildpics($supabase, $shortname, $grid['units']);

            return [
                'units' => array_map(fn (array $unit) => [
                    'unit' => $unit,
                    'picture' => $pictures[$unit['unit_name']] ?? ['from' => 'placeholder', 'keyedOn' => 'unit', 'name' => $unit['unit_name'], 'footprint' => null],
                ], $grid['units']),
                'count' => $grid['count'],
                'error' => $grid['error'],
            ];
        });
    }

    /** Whether this game has retired a unit, which is whether the grid draws the retired toggle at all. */
    public static function retiredUnitsHeld(string $shortname): bool
    {
        return self::remember('games:retired:'.$shortname, [HubCache::GAMES], function () use ($shortname) {
            return Supabase::readable() && Units::hasRetiredUnits(Supabase::anon(), $shortname);
        });
    }

    /**
     * One unit's page, its renders, its buildpic, and a buildpic for every
     * unit it builds, is built by, or turns into. Null when neither the game
     * nor the unit is held.
     *
     * @return array{page: array, renders: list<array>, buildpic: array, buildPictures: array<string, array>}|null
     */
    public static function unitPage(string $shortname, string $unitName, ?string $version = null): ?array
    {
        $key = 'games:unit:'.$shortname.':'.$unitName.':'.($version ?? '');

        return self::remember($key, [HubCache::GAMES, HubCache::ASSETS, HubCache::unit($shortname, $unitName)], function () use ($shortname, $unitName, $version) {
            if (! Supabase::readable()) {
                return null;
            }
            $supabase = Supabase::anon();
            $page = Units::loadUnitPage(
                $supabase,
                $shortname,
                $unitName,
                $version,
                self::unitCatalog($shortname),
                fn (string $release) => self::releaseCatalog($shortname, $release),
                self::gameFactions($shortname),
                self::gameReleases($shortname),
            );
            if ($page === null) {
                return null;
            }
            $pictures = self::unitPictures($shortname);
            // Both directions of the edge and every stage draw as cells, one
            // buildpic each, deduped so a unit that builds its own builder is
            // asked for once.
            $cells = [];
            foreach ([...$page['built_by'], ...$page['builds']] as $entry) {
                $cells[$entry['name']] = ['unit_name' => $entry['name'], 'full_name' => $entry['label'], 'faction_key' => null];
            }
            foreach ($page['stages'] as $stage) {
                $cells[$stage['unit_name']] = ['unit_name' => $stage['unit_name'], 'full_name' => $stage['label'], 'faction_key' => null];
            }

            return [
                'page' => $page,
                'renders' => Units::unitRenders($supabase, $shortname, $unitName, $pictures),
                'buildpic' => Units::unitBuildpic($supabase, $shortname, $unitName, $pictures),
                'buildPictures' => Units::unitBuildpics($supabase, $shortname, array_values($cells), $pictures),
            ];
        });
    }

    /**
     * Every unit of a game, as {@see Units::unitCatalog()}. Null when the read
     * fails.
     *
     * This and the two loaders below hold what every unit page of a game
     * shares, read once per game rather than once per page (#590). Crawlers
     * visit each unit page once, so the page cache alone barely helps. A failed
     * read is not kept, so one bad moment does not strip a week of pages.
     */
    public static function unitCatalog(string $shortname): ?array
    {
        return self::rememberRead('games:catalog:'.$shortname, [HubCache::GAMES], function () use ($shortname) {
            return Supabase::readable() ? Units::unitCatalog(Supabase::anon(), $shortname) : [];
        });
    }

    /** One release's revisions, as {@see Units::releaseCatalog()}. Null when the read fails. */
    public static function releaseCatalog(string $shortname, string $version): ?array
    {
        return self::rememberRead('games:release-catalog:'.json_encode([$shortname, $version]), [HubCache::GAMES], function () use ($shortname, $version) {
            return Supabase::readable() ? Units::releaseCatalog(Supabase::anon(), $shortname, $version) : [];
        });
    }

    /** Every approved buildpic and render of a game's units. Null when the read fails. */
    public static function unitPictures(string $shortname): ?array
    {
        return self::rememberRead('games:unit-pictures:'.$shortname, [HubCache::GAMES, HubCache::ASSETS], function () use ($shortname) {
            return Supabase::readable() ? AssetResolver::fetchGameUnitPictures(Supabase::anon(), $shortname) : [];
        });
    }

    /** Two releases of one unit, side by side. */
    public static function unitCompare(string $shortname, string $unitName, string $leftVersion, string $rightVersion): ?array
    {
        return self::remember('games:compare:'.json_encode([$shortname, $unitName, $leftVersion, $rightVersion]), [HubCache::GAMES], function () use ($shortname, $unitName, $leftVersion, $rightVersion) {
            return Supabase::readable() ? Units::loadUnitComparison(Supabase::anon(), $shortname, $unitName, $leftVersion, $rightVersion) : null;
        });
    }

    /**
     * Two different units of one game with all their revisions and their
     * buildpics. Null when either is not held.
     *
     * @return array{units: array{0: array, 1: array}, pictures: array<string, array>}|null
     */
    public static function unitPair(string $shortname, string $nameA, string $nameB): ?array
    {
        return self::remember('games:pair:'.json_encode([$shortname, $nameA, $nameB]), [HubCache::GAMES, HubCache::ASSETS], function () use ($shortname, $nameA, $nameB) {
            if (! Supabase::readable()) {
                return null;
            }
            $supabase = Supabase::anon();
            $units = CompareUnits::loadUnitPair($supabase, $shortname, $nameA, $nameB);
            if ($units === null) {
                return null;
            }
            $pictures = Units::unitBuildpics($supabase, $shortname, array_map(
                fn (array $unit) => ['unit_name' => $unit['unit_name'], 'full_name' => $unit['full_name'], 'faction_key' => null],
                $units,
            ));

            return ['units' => $units, 'pictures' => $pictures];
        });
    }

    /** What changed between two releases of a game. Null when the read fails. */
    public static function releaseChanges(string $shortname, string $from, string $to): ?array
    {
        return self::remember('games:changes:'.json_encode([$shortname, $from, $to]), [HubCache::GAMES], function () use ($shortname, $from, $to) {
            return Supabase::readable() ? Changes::loadReleaseChanges(Supabase::anon(), $shortname, $from, $to) : null;
        });
    }

    /** Every side a game has, as the filters offer them. @return list<array{key: string, name: string}> */
    public static function gameFactions(string $shortname): array
    {
        return self::remember('games:factions:'.$shortname, [HubCache::GAMES], function () use ($shortname) {
            return Supabase::readable() ? Units::gameFactions(Supabase::anon(), $shortname) : [];
        });
    }

    /**
     * What the catalog calls every unit of a game, keyed on the lower cased
     * def. A failed read is not kept, and reads as no units for this request.
     */
    public static function unitNameLabels(string $shortname): array
    {
        return self::unitNameLabelsRead($shortname) ?? [];
    }

    /** As {@see unitNameLabels()}, except that a failed read is null, so a caller can tell it from a game with no units. */
    public static function unitNameLabelsRead(string $shortname): ?array
    {
        // v2: a failed read is no longer kept. The new key drops an empty list kept before that fix.
        return self::rememberRead('games:labels:v2:'.$shortname, [HubCache::GAMES], function () use ($shortname) {
            return Supabase::readable() ? Units::unitNameLabels(Supabase::anon(), $shortname) : [];
        });
    }

    /** What every unit of a game does, for colouring a blueprint's buildings. */
    public static function unitRoles(string $shortname): array
    {
        // v2: a failed read is no longer kept. The new key drops an empty list kept before that fix.
        return self::rememberRead('games:roles:v2:'.$shortname, [HubCache::GAMES], function () use ($shortname) {
            return Supabase::readable() ? Units::unitRoles(Supabase::anon(), $shortname) : [];
        }) ?? [];
    }

    /** The buildpics for a tree's units, keyed by unit name, one batched read. @param list<string> $unitNames */
    public static function treeUnitPictures(string $shortname, array $unitNames): array
    {
        return self::remember('games:treepics:'.$shortname.':'.sha1(json_encode($unitNames)), [HubCache::GAMES, HubCache::ASSETS], function () use ($shortname, $unitNames) {
            if (! Supabase::readable()) {
                return [];
            }

            return Units::unitBuildpics(Supabase::anon(), $shortname, array_map(
                fn (string $name) => ['unit_name' => $name, 'full_name' => null, 'faction_key' => null],
                $unitNames,
            ));
        });
    }

    /**
     * The approved angled render of each named unit, by game and unit name,
     * in batched reads. A unit with no render of its own is left out, rather
     * than standing in its buildpic. A failed read is not kept, so the next
     * page view asks again instead of showing no renders for a week.
     *
     * @param  array<string, list<string>>  $unitsByGame
     * @return array<string, array<string, array{url: string, width: int, height: int}>>
     */
    public static function angledRenders(array $unitsByGame): array
    {
        $unitsByGame = array_filter($unitsByGame);
        if ($unitsByGame === []) {
            return [];
        }

        return self::rememberRead('games:renders:v2:'.sha1(json_encode($unitsByGame)), [HubCache::GAMES, HubCache::ASSETS], function () use ($unitsByGame) {
            if (! Supabase::readable()) {
                return [];
            }
            $variant = Asset::unitRenderVariantPrefix().UnitArt::ANGLE;
            $identities = [];
            foreach ($unitsByGame as $game => $names) {
                foreach ($names as $name) {
                    $identities[] = AssetResolver::unit((string) $game, $name, $variant);
                }
            }

            $renders = [];
            foreach (Have::queryChunks($identities) as $chunk) {
                try {
                    $rows = Supabase::anon()->from('asset')
                        ->select('game, unit_name, tier, path, width, height')
                        ->eq('moderation', 'approved')
                        ->is('bytes_missing_at', null)
                        ->or(implode(',', array_map(Have::identityFilter(...), $chunk)))
                        ->get();
                } catch (SupabaseException) {
                    return null;
                }
                foreach ($rows as $row) {
                    $renders[$row['game']][$row['unit_name']] = ['url' => AssetResolver::assetTierUrl($row['tier'], $row['path']), 'width' => (int) $row['width'], 'height' => (int) $row['height']];
                }
            }

            return $renders;
        }) ?? [];
    }

    /** One game's build tree, current or as a release said, scoped to one faction when the reader picked one. */
    public static function tree(string $shortname, ?string $version = null, ?string $factionKey = null): ?array
    {
        return self::remember('games:tree:'.json_encode([$shortname, $version, $factionKey]), [HubCache::GAMES], function () use ($shortname, $version, $factionKey) {
            return Supabase::readable() ? Tree::loadTree(Supabase::anon(), $shortname, $version, $factionKey) : null;
        });
    }

    private static function remember(string $key, array $tags, \Closure $load): mixed
    {
        return HubCache::remember($key, $tags, self::LIFE, $load);
    }

    /** As {@see remember()}, except that a load answering null is returned and not kept. */
    private static function rememberRead(string $key, array $tags, \Closure $load): ?array
    {
        try {
            return self::remember($key, $tags, fn () => $load() ?? throw new SupabaseException('Not kept: the read failed.'));
        } catch (SupabaseException) {
            return null;
        }
    }
}
