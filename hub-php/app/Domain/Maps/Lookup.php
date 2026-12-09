<?php

namespace App\Domain\Maps;

use App\Data\Client;
use App\Data\DataException;

/**
 * The facts the hub holds and may publish for each map, `lib/maps/lookup.ts`.
 *
 * `map_facts` answers what the hub holds, and says whether each map is
 * `listed` (#986). A map that is not listed is taken down whole, pictures and
 * facts together, and answers as a map the hub never heard of. Only the secret
 * key may call `map_facts`, so these take the admin client.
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
    public static function facts(Client $client, array $mapNames): ?array
    {
        try {
            $held = $client->rpc('map_facts', ['p_names' => $mapNames]);
        } catch (DataException) {
            return null;
        }
        if (! is_array($held)) {
            return null;
        }

        $facts = [];
        foreach ($held as $row) {
            if ($row['listed']) {
                $facts[(string) $row['map_name']] = self::restoreObjects($row['facts']);
            }
        }

        return $facts;
    }

    /**
     * The map with this page slug, as the lookup would answer it. The slug is
     * matched as stored, so one with a hash on the end works the same. Both
     * fields are null for a slug nobody holds and for a map that is not listed,
     * so the answer does not say which. Null when a read fails.
     *
     * @return array{map_name: string|null, map: array<string, mixed>|null}|null
     */
    public static function bySlug(Client $client, string $slug): ?array
    {
        try {
            $row = $client->from('map')->select('map_name')->eq('slug', $slug)->maybeSingle();
        } catch (DataException) {
            return null;
        }
        if ($row === null) {
            return ['map_name' => null, 'map' => null];
        }

        $name = (string) $row['map_name'];
        $facts = self::facts($client, [$name]);
        if ($facts === null) {
            return null;
        }

        return isset($facts[$name]) ? ['map_name' => $name, 'map' => $facts[$name]] : ['map_name' => null, 'map' => null];
    }

    /**
     * The data client decodes JSON objects as PHP arrays, so an empty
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
