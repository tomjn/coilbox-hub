<?php

namespace App\Domain\Assets;

use App\Data\Client;
use App\Data\Data;
use App\Data\DataException;
use App\Data\Values;
use App\Domain\Games\ReadAll;
use App\Support\HubCache;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The one place that turns an asset into something a page can render,
 * `lib/assets/resolve.ts` in the Next app. Read `README.md` beside this file
 * for how a page uses it.
 *
 * ## Shapes
 *
 * An identity is a plain array, one of three shapes. Build them with
 * {@see unit()}, {@see map()} and {@see faction()}:
 *
 *     ['keyedOn' => 'unit', 'game' => 'BYAR', 'unitName' => 'armsolar', 'variant' => 'buildpic']
 *     ['keyedOn' => 'map', 'mapName' => 'Comet Catcher Remake 1.8', 'variant' => 'minimap']
 *     ['keyedOn' => 'faction', 'game' => 'BYAR', 'factionKey' => 'armada', 'variant' => 'logo']
 *     ['keyedOn' => 'icon', 'game' => 'BYAR', 'iconType' => 'armcom', 'variant' => 'icon']
 *
 * Held assets, from {@see fetchHeldAssets()}, are an array keyed by
 * {@see Have::identityKey()}. Each value is a held row:
 *
 *     ['tier' => 'static'|'bucket', 'path' => string, 'width' => int, 'height' => int,
 *      'moderation' => string, 'world_height_min' => ?float, 'world_height_max' => ?float]
 *
 * A resolved asset, from {@see resolveAsset()}, is one of two shapes. Switch on `from`:
 *
 *     ['from' => 'static'|'bucket', 'url' => string, 'served' => identity,
 *      'substituted' => bool, 'width' => int, 'height' => int]
 *     ['from' => 'placeholder', 'name' => string, 'keyedOn' => string,
 *      'footprint' => ['width' => n, 'height' => n]|null, 'pending' => bool]
 *
 * `served` is whose bytes these are, which differs from what was asked for
 * when `substituted` is true. Use it for alt text. A placeholder array is
 * what `<x-assets.placeholder :of="...">` draws.
 *
 * ## The ladder
 *
 * 1. The atlas, not built yet, so omitted.
 * 2 and 3. Whichever tier the one row for the identity names: the durable tier
 *    on GitHub Pages, or the staging bucket through the hub's own route.
 * 4. Another view of the same unit: the buildpic for a missing render, and a
 *    render for a missing buildpic.
 * 5. A placeholder drawn from the name and the footprint. It cannot fail.
 *
 * ## Approved rows only
 *
 * Row level security shows `anon` approved rows only, {@see fetchHeldAssets()}
 * filters on `moderation` anyway, and {@see resolveAsset()} drops anything not
 * approved before it looks at the tier.
 *
 * A picture still in the queue is held as `['moderation' => 'pending']` and
 * nothing else, read with the secret key, so the placeholder can say it is
 * awaiting approval without the page learning where the bytes are.
 */
final class AssetResolver
{
    /** Which rung answered. */
    public const SOURCES = ['static', 'bucket', 'placeholder'];

    /**
     * The columns serving needs. Narrow on purpose, since every column here is
     * one a page may disclose. `bytes_missing_at` is read to drop a row.
     *
     * `faction_key` is not here, as in the Next app, so a faction row reads
     * back as a unit identity and a faction logo always resolves to a
     * placeholder through this class.
     */
    private const SERVE_COLUMNS = 'game, unit_name, map_name, variant, tier, path, width, height, moderation, world_height_min, world_height_max, bytes_missing_at';

    /** Enough of a queued row to know whose picture it is, and no more. */
    private const PENDING_COLUMNS = 'game, unit_name, map_name, variant';

    /** A buildpic is a three quarter icon, so the angled render is the nearest stand in. */
    private const PORTRAIT_PREFERENCE = ['angled', 'front', 'side', 'top'];

    /** @return array{keyedOn: 'unit', game: string, unitName: string, variant: string} */
    public static function unit(string $game, string $unitName, ?string $variant = null): array
    {
        return ['keyedOn' => 'unit', 'game' => $game, 'unitName' => $unitName, 'variant' => $variant ?? Asset::unitBuildpicVariant()];
    }

    /** @return array{keyedOn: 'map', mapName: string, variant: string} */
    public static function map(string $mapName, string $variant = Asset::MAP_MINIMAP_VARIANT): array
    {
        return ['keyedOn' => 'map', 'mapName' => $mapName, 'variant' => $variant];
    }

    /** @return array{keyedOn: 'faction', game: string, factionKey: string, variant: string} */
    public static function faction(string $game, string $factionKey, ?string $variant = null): array
    {
        return ['keyedOn' => 'faction', 'game' => $game, 'factionKey' => $factionKey, 'variant' => $variant ?? Asset::factionLogoVariant()];
    }

    /** @return array{keyedOn: 'icon', game: string, iconType: string, variant: string} */
    public static function icon(string $game, string $iconType): array
    {
        return ['keyedOn' => 'icon', 'game' => $game, 'iconType' => $iconType, 'variant' => Asset::ICON_VARIANT];
    }

    /**
     * The logo URLs of several factions in one cached read, for a page that
     * draws a small logo beside many players. The game page's rule applies:
     * the newest approved logo on the static tier. A faction with no logo is
     * left out, so the caller shows its name. A failed read gives no logos
     * rather than an error.
     *
     * @param  list<array{game: string, key: string}>  $factions  `game` is the shortname
     * @return array<string, string> URL by {@see factionLogoKey()}
     */
    public static function factionLogos(array $factions): array
    {
        $wanted = [];
        foreach ($factions as $faction) {
            $wanted[self::factionLogoKey($faction['game'], $faction['key'])] = $faction;
        }
        ksort($wanted, SORT_STRING);
        if ($wanted === []) {
            return [];
        }

        // A failed read is not cached, so the next view tries again.
        try {
            return HubCache::remember('faction-logos:v1:'.sha1(json_encode(array_keys($wanted))), [HubCache::ASSETS, HubCache::GAMES], HubCache::HOURS, function () use ($wanted) {
                $rows = Data::anon()->from('asset')
                    ->select('game,faction_key,path')
                    ->in('game', array_values(array_unique(array_column($wanted, 'game'))))
                    ->in('faction_key', array_values(array_unique(array_column($wanted, 'key'))))
                    ->eq('variant', Asset::factionLogoVariant())
                    ->eq('moderation', 'approved')
                    ->eq('tier', 'static')
                    ->is('bytes_missing_at', null)
                    ->order('updated_at', ascending: false)
                    ->order('id')
                    ->get();
                $urls = [];
                foreach ($rows as $row) {
                    $key = self::factionLogoKey((string) $row['game'], (string) $row['faction_key']);
                    if (isset($wanted[$key])) {
                        $urls[$key] ??= Cdn::staticTierUrl((string) $row['path']);
                    }
                }

                return $urls;
            });
        } catch (DataException) {
            return [];
        }
    }

    public static function factionLogoKey(string $game, string $factionKey): string
    {
        return $game.'/'.$factionKey;
    }

    /**
     * The absolute URL for a tier relative path, given the tier off the row.
     * The only place that chooses between the two tiers.
     */
    public static function assetTierUrl(string $tier, string $path): string
    {
        return match ($tier) {
            'static' => Cdn::staticTierUrl($path),
            'bucket' => Bucket::tierUrl($path),
        };
    }

    /**
     * The buildpic that stands in for a missing render, or null. A map's
     * variants have no substitute: they are pictures of different things.
     *
     * @param  array<string, string>  $identity
     * @return array<string, string>|null
     */
    public static function buildpicSubstitute(array $identity): ?array
    {
        if ($identity['keyedOn'] !== 'unit') {
            return null;
        }
        if (! str_starts_with($identity['variant'], Asset::unitRenderVariantPrefix())) {
            return null;
        }

        return [...$identity, 'variant' => Asset::unitBuildpicVariant()];
    }

    /**
     * The renders that stand in for a missing buildpic, best first, or none
     * when the identity is not a unit's buildpic.
     *
     * @param  array<string, string>  $identity
     * @return list<array<string, string>>
     */
    public static function renderSubstitutes(array $identity): array
    {
        if ($identity['keyedOn'] !== 'unit' || $identity['variant'] !== Asset::unitBuildpicVariant()) {
            return [];
        }

        return array_map(
            fn (string $angle) => [...$identity, 'variant' => Asset::unitRenderVariantPrefix().$angle],
            self::portraitAngles(),
        );
    }

    /**
     * Everything that may stand in for one identity, in the order rung 4 tries
     * them. One level deep and never recursive.
     *
     * @param  array<string, string>  $identity
     * @return list<array<string, string>>
     */
    public static function substituteIdentities(array $identity): array
    {
        $buildpic = self::buildpicSubstitute($identity);

        return $buildpic !== null ? [$buildpic] : self::renderSubstitutes($identity);
    }

    /**
     * Every identity the ladder may need, deduplicated, in the order asked.
     *
     * @param  list<array<string, string>>  $identities
     * @return list<array<string, string>>
     */
    public static function ladderIdentities(array $identities): array
    {
        $wanted = [];
        foreach ($identities as $identity) {
            foreach ([$identity, ...self::substituteIdentities($identity)] as $needed) {
                $key = Have::identityKey($needed);
                // A Map in JavaScript keeps the first insertion position and the last value.
                $wanted[$key] = $needed;
            }
        }

        return array_values($wanted);
    }

    /**
     * What the hub holds for these identities and their substitutes, ready for
     * {@see resolveAsset()}. Pass `Data::anon()` or a session client.
     *
     * A chunk that errors is dropped rather than thrown, so a failed lookup
     * draws placeholders rather than taking a page down over a thumbnail.
     *
     * @param  list<array<string, string>>  $identities
     * @return array<string, array{tier: string, path: string, width: int, height: int, moderation: string, world_height_min: int|float|null, world_height_max: int|float|null}>
     */
    public static function fetchHeldAssets(Client $client, array $identities): array
    {
        $wanted = self::ladderIdentities($identities);
        $held = [];

        foreach (Have::queryChunks($wanted) as $chunk) {
            try {
                $rows = $client->from('asset')
                    ->select(self::SERVE_COLUMNS)
                    ->eq('moderation', 'approved')
                    ->or(implode(',', array_map(Have::identityFilter(...), $chunk)))
                    ->get();
            } catch (DataException) {
                continue;
            }

            $held = array_merge($held, self::heldRows($rows));
        }

        $admin = Data::admin();
        foreach (Have::queryChunks($wanted) as $chunk) {
            try {
                $pending = $admin->from('asset')
                    ->select(self::PENDING_COLUMNS)
                    ->eq('moderation', 'pending')
                    ->is('bytes_missing_at', null)
                    ->or(implode(',', array_map(Have::identityFilter(...), $chunk)))
                    ->get();
            } catch (DataException) {
                continue;
            }
            $held = self::withPending($held, $pending);
        }

        return $held;
    }

    /**
     * As {@see fetchHeldAssets()} for unit pictures only, in two queries
     * whatever the number of units, for a page that draws units of many games
     * (#990). Each query reads every pairing of the games, unit names and
     * variants asked for, and keeps only the pairings asked for. A failed
     * read draws placeholders, as there.
     *
     * @param  list<array{keyedOn: 'unit', game: string, unitName: string, variant: string}>  $identities
     * @return array<string, array<string, mixed>>
     */
    public static function fetchHeldUnitAssets(array $identities): array
    {
        $wanted = [];
        foreach (self::ladderIdentities($identities) as $identity) {
            $wanted[Have::identityKey($identity)] = $identity;
        }
        if ($wanted === []) {
            return [];
        }
        $asked = fn (string $moderation) => DB::table('asset')
            ->where('moderation', $moderation)
            ->whereIn('game', array_values(array_unique(array_column($wanted, 'game'))))
            ->whereIn('unit_name', array_values(array_unique(array_column($wanted, 'unitName'))))
            ->whereIn('variant', array_values(array_unique(array_column($wanted, 'variant'))));
        $keep = fn (array $rows) => array_values(array_filter($rows, fn (array $row) => isset($wanted[Have::identityKey(Have::rowIdentity($row))])));

        $held = [];
        try {
            $rows = $asked('approved')->get(array_map('trim', explode(',', self::SERVE_COLUMNS)))->map(fn ($row) => [
                ...(array) $row,
                'width' => Values::read('int', $row->width),
                'height' => Values::read('int', $row->height),
                'world_height_min' => Values::read('float', $row->world_height_min),
                'world_height_max' => Values::read('float', $row->world_height_max),
            ])->all();
            $held = self::heldRows($keep($rows));
        } catch (QueryException) {
            // Placeholders, as a failed chunk draws.
        }
        try {
            $pending = $asked('pending')->whereNull('bytes_missing_at')
                ->get(array_map('trim', explode(',', self::PENDING_COLUMNS)))->map(fn ($row) => (array) $row)->all();
            $held = self::withPending($held, $keep($pending));
        } catch (QueryException) {
            // As above.
        }

        return $held;
    }

    /**
     * Every approved buildpic and render of one game's units, keyed and shaped
     * as {@see fetchHeldAssets()} returns them, in one paged read. A unit page
     * resolves its own pictures and those of every unit it draws a cell for,
     * so one list per game replaces a lookup per page. Null on a failed read.
     *
     * @return array<string, array<string, mixed>>|null
     */
    public static function fetchGameUnitPictures(Client $client, string $game): ?array
    {
        $variants = [
            Asset::unitBuildpicVariant(),
            ...array_map(fn (string $angle) => Asset::unitRenderVariantPrefix().$angle, Asset::unitRenderAngles()),
        ];
        $rows = ReadAll::rows(fn () => $client->from('asset')
            ->select(self::SERVE_COLUMNS)
            ->eq('moderation', 'approved')
            ->eq('game', $game)
            ->not('unit_name', 'is', null)
            ->in('variant', $variants)
            ->is('bytes_missing_at', null)
            ->order('id'));

        if ($rows === null) {
            return null;
        }
        $held = self::heldRows($rows);

        $admin = Data::admin();
        $pending = ReadAll::rows(fn () => $admin->from('asset')
            ->select(self::PENDING_COLUMNS)
            ->eq('moderation', 'pending')
            ->eq('game', $game)
            ->not('unit_name', 'is', null)
            ->in('variant', $variants)
            ->is('bytes_missing_at', null)
            ->order('id'));

        return $pending === null ? $held : self::withPending($held, $pending);
    }

    /**
     * The held row for an identity, only if the public may be shown it. For a
     * caller that needs a column a resolved asset does not carry, such as a
     * height overlay's world range.
     *
     * @param  array<string, array<string, mixed>>  $held
     * @param  array<string, string>  $identity
     * @return array<string, mixed>|null
     */
    public static function servable(array $held, array $identity): ?array
    {
        $row = $held[Have::identityKey($identity)] ?? null;

        return $row !== null && $row['moderation'] === 'approved' ? $row : null;
    }

    /**
     * The picture to show for one identity. Never fails.
     *
     * `$footprint` is what the placeholder is drawn from: build squares for a
     * unit, 512 elmo squares for a map. See {@see Placeholder}.
     *
     * @param  array<string, string>  $identity
     * @param  array<string, array<string, mixed>>  $held
     * @param  array{width: int|float, height: int|float}|null  $footprint
     * @return array<string, mixed>
     */
    public static function resolveAsset(array $identity, array $held, ?array $footprint = null): array
    {
        $own = self::servable($held, $identity);
        if ($own !== null) {
            return self::serve($identity, $identity, $own);
        }

        foreach (self::substituteIdentities($identity) as $instead) {
            $row = self::servable($held, $instead);
            if ($row !== null) {
                return self::serve($identity, $instead, $row);
            }
        }

        $pending = false;
        foreach ([$identity, ...self::substituteIdentities($identity)] as $waiting) {
            $pending = $pending || ($held[Have::identityKey($waiting)]['moderation'] ?? null) === 'pending';
        }

        return ['from' => 'placeholder', ...Placeholder::missingPicture($identity, $footprint, $pending)];
    }

    /**
     * @param  array<string, string>  $asked
     * @param  array<string, string>  $served
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private static function serve(array $asked, array $served, array $row): array
    {
        return [
            'from' => $row['tier'],
            'url' => self::assetTierUrl($row['tier'], $row['path']),
            'served' => $served,
            'substituted' => Have::identityKey($asked) !== Have::identityKey($served),
            'width' => $row['width'],
            'height' => $row['height'],
        ];
    }

    /**
     * Asset rows keyed by {@see Have::identityKey()}, as a page resolves them.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, array<string, mixed>>
     */
    private static function heldRows(array $rows): array
    {
        $held = [];
        foreach ($rows as $row) {
            // A row whose store lost the bytes is served as if there were none.
            if (! empty($row['bytes_missing_at'])) {
                continue;
            }
            $held[Have::identityKey(Have::rowIdentity($row))] = [
                'tier' => (string) $row['tier'],
                'path' => (string) $row['path'],
                'width' => $row['width'],
                'height' => $row['height'],
                'moderation' => (string) $row['moderation'],
                'world_height_min' => $row['world_height_min'] ?? null,
                'world_height_max' => $row['world_height_max'] ?? null,
            ];
        }

        return $held;
    }

    /**
     * Marks the queued rows as pending. An identity has one row, so an
     * approved one is never overwritten, but the guard costs nothing.
     *
     * @param  array<string, array<string, mixed>>  $held
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, array<string, mixed>>
     */
    private static function withPending(array $held, array $rows): array
    {
        foreach ($rows as $row) {
            $held[Have::identityKey(Have::rowIdentity($row))] ??= ['moderation' => 'pending'];
        }

        return $held;
    }

    /** The vocabulary's angles in portrait order. A stable sort, so a new angle lands last. @return list<string> */
    private static function portraitAngles(): array
    {
        $angles = Asset::unitRenderAngles();
        $rank = function (string $angle): int {
            $at = array_search($angle, self::PORTRAIT_PREFERENCE, true);

            return $at === false ? count(self::PORTRAIT_PREFERENCE) : $at;
        };
        usort($angles, fn (string $a, string $b) => $rank($a) <=> $rank($b));

        return $angles;
    }
}
