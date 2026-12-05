<?php

namespace App\Data;

/**
 * What the hub mirrors hold of each map, read by {@see MirrorSources}.
 */
final class MapArchives
{
    /**
     * Map name => when its newest listed archive was listed (stored form) and
     * the mirror URLs of that archive, for maps with a listed archive. Every
     * such map when `$names` is null.
     *
     * @param  list<string>|null  $names
     * @return array<string, array{uploaded_at: string, urls: list<string>}>
     */
    public static function listed(?array $names): array
    {
        if ($names === []) {
            return [];
        }

        return MirrorSources::listedMaps($names === null ? null : array_values(array_unique($names)));
    }

    /**
     * Map name => its mirror copies as `map_mirror_sources` gives them, for
     * the named maps that have any.
     *
     * @param  list<string>  $names
     * @return array<string, list<array<string, mixed>>>
     */
    public static function sources(array $names): array
    {
        return array_filter(MirrorSources::maps(array_values(array_unique($names))), fn (array $copies) => $copies !== []);
    }
}
