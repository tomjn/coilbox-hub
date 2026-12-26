<?php

namespace App\Domain\Maps;

use App\Domain\Account\Caller;
use App\Domain\Mirrors\Sources;
use App\Support\HubCache;
use App\Support\Values;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The facts the hub holds and may publish for each map.
 *
 * {@see held()} answers what the hub holds, and says whether each map is
 * `listed` (#986). A map that is not listed is taken down whole, pictures and
 * facts together, and answers as a map the hub never heard of. Only the
 * hub's own server code may call these.
 */
final class Lookup
{
    /**
     * Keyed on the name as stored. Absent for a name the hub does not hold or
     * has not listed. Null when a read fails, never an empty answer.
     *
     * @param  list<string>  $mapNames
     * @return array<string, mixed>|null
     */
    public static function facts(Caller $client, array $mapNames): ?array
    {
        try {
            return self::factsOrFail($client, $mapNames);
        } catch (QueryException) {
            HubCache::doNotKeep();

            return null;
        }
    }

    /**
     * As {@see facts()}, but a failed read throws, for a page there is nothing
     * of without them.
     *
     * @param  list<string>  $mapNames
     * @return array<string, mixed>|null
     */
    public static function factsOrFail(Caller $client, array $mapNames): ?array
    {
        if (! $client->isServer()) {
            return null;
        }

        $facts = [];
        foreach (self::held($mapNames) as $row) {
            if ($row['listed']) {
                $facts[(string) $row['map_name']] = self::restoreObjects($row['facts']);
            }
        }

        return $facts;
    }

    /**
     * What the hub holds about each named map, listed or not. A name the hub
     * does not hold is left out.
     *
     * @param  list<string>  $names
     * @return list<array{map_name: string, listed: bool, facts: array<string, mixed>}>
     */
    public static function held(array $names): array
    {
        $names = array_values(array_map('strval', array_filter($names, fn ($name) => $name !== null)));
        $maps = $names === [] ? [] : array_map(fn ($row) => (array) $row, DB::table('map')->whereIn('map_name', $names)->get()->all());
        if ($maps === []) {
            return [];
        }
        $ids = array_column($maps, 'id');
        $people = AuthorNames::ofMaps(array_map('strval', $ids));
        $shown = AuthorNames::displayNames(array_merge([], ...array_values($people)));

        $points = [];
        foreach (DB::table('map_point')->whereIn('map_id', $ids)->orderBy('ordinal')->get() as $point) {
            $points[$point->map_id][$point->kind][] = [
                'x' => Values::read('float', $point->x), 'z' => Values::read('float', $point->z),
                'y' => Values::read('float', $point->y), 'meta' => Values::read('json', $point->meta),
            ];
        }
        $sources = [];
        foreach (DB::table('map_download_source')->whereIn('map_id', $ids)->orderBy('sort_order')->orderBy('id')->get() as $source) {
            $sources[$source->map_id][] = array_filter(
                ['kind' => $source->kind, 'value' => $source->value, 'asset' => $source->asset, 'filename' => $source->filename, 'sha256' => $source->sha256],
                fn ($value) => $value !== null,
            );
        }
        $mirrors = Sources::mapsWithCopies(array_column($maps, 'map_name'));

        $out = [];
        foreach ($maps as $map) {
            $real = fn (string $column) => Values::read('float', $map[$column]);
            $out[] = [
                'map_name' => $map['map_name'],
                'listed' => (bool) $map['listed'],
                'facts' => [
                    'slug' => $map['slug'],
                    'display_name' => $map['display_name'],
                    'description' => $map['description'],
                    'map_version' => $map['map_version'],
                    'archive_filename' => $map['archive_filename'],
                    'authors' => array_map(fn ($key) => ['key' => $key, 'name' => $shown[$key] ?? null], $people[(string) $map['id']] ?? []),
                    'width_elmos' => (int) $map['width_elmos'],
                    'height_elmos' => (int) $map['height_elmos'],
                    'world_height_min' => $real('world_height_min'),
                    'world_height_max' => $real('world_height_max'),
                    'min_wind' => $real('min_wind'),
                    'max_wind' => $real('max_wind'),
                    'tidal_strength' => $real('tidal_strength'),
                    'void_water' => Values::read('bool', $map['void_water']),
                    'water_coverage' => $real('water_coverage'),
                    'tags' => MapTags::of($map),
                    'points' => array_merge(['start' => [], 'metal' => [], 'geo' => []], $points[$map['id']] ?? []),
                    'appearance' => json_decode((string) $map['appearance'], false),
                    // The hub's own mirror copies first, since the hub checked their hashes. Sources
                    // added by hand, such as the Zero-K CDN and zero-k.info, are fallbacks in their own order. A
                    // ZK Library copy carries the archive's hash, so the mirror link may pick it too.
                    'downloads' => [...($mirrors[$map['map_name']] ?? []), ...($sources[$map['id']] ?? [])],
                ],
            ];
        }

        // In jsonb's key order, which the facts were always answered in.
        return json_decode(Values::json($out), true);
    }

    /**
     * The map with this page slug, as the lookup would answer it. The slug is
     * matched as stored, so one with a hash on the end works the same. Both
     * fields are null for a slug nobody holds and for a map that is not listed,
     * so the answer does not say which. Null when a read fails.
     *
     * @return array{map_name: string|null, map: array<string, mixed>|null}|null
     */
    public static function bySlug(Caller $client, string $slug): ?array
    {
        try {
            $name = DB::table('map')->where('slug', $slug)->value('map_name');
        } catch (QueryException) {
            return null;
        }
        if ($name === null) {
            return ['map_name' => null, 'map' => null];
        }

        $name = (string) $name;
        $facts = self::facts($client, [$name]);
        if ($facts === null) {
            return null;
        }

        return isset($facts[$name]) ? ['map_name' => $name, 'map' => $facts[$name]] : ['map_name' => null, 'map' => null];
    }

    /**
     * The facts are decoded as PHP arrays, so an empty
     * `appearance` or `meta` object would go back out as `[]`. Those two are
     * always objects, so an empty one is put back.
     *
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    private static function restoreObjects(array $facts): array
    {
        if (($facts['appearance'] ?? null) === []) {
            $facts['appearance'] = new \stdClass;
        }
        foreach (['start', 'metal', 'geo'] as $kind) {
            foreach ($facts['points'][$kind] ?? [] as $i => $point) {
                if (($point['meta'] ?? null) === []) {
                    $facts['points'][$kind][$i]['meta'] = new \stdClass;
                }
            }
        }

        return $facts;
    }
}
