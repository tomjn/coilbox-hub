<?php

namespace App\Domain\Maps;

use App\Data\Client;
use App\Data\DataException;
use App\Data\Values;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Map packs, named bundles of maps a moderator puts together for coilbox's Map
 * packs menu, `lib/maps/packs.ts`.
 */
final class Packs
{
    /**
     * Every pack with its maps, featured first. Each entry says whether the map
     * has been taken off the hub (`listed` false), rather than dropping it, so the
     * moderation pages can show it. A failed read is an error, never a pack listing everything.
     *
     * @return array{packs: list<array{id: string, title: string, blurb: string|null, featuredAt: string|null, maps: list<array{mapName: string, slug: string|null, displayName: string|null, archiveFilename: string|null, takenDown: bool}>}>, error: string|null}
     */
    public static function fetch(Client $client, ?string $onlyId = null): array
    {
        try {
            $packQuery = $client->from('map_pack')->select('id, title, blurb, featured_at');
            if ($onlyId !== null) {
                $packQuery->eq('id', $onlyId);
            }
            $packRows = $packQuery->get();
        } catch (DataException $e) {
            return ['packs' => [], 'error' => $e->getMessage()];
        }

        try {
            // Each entry with the map of its name, when the hub holds one.
            $entries = DB::table('map_pack_map as entry')->leftJoin('map', 'map.map_name', '=', 'entry.map_name')
                ->when($onlyId !== null, fn (Builder $query) => $query->where('entry.pack_id', $onlyId))
                ->orderBy('entry.pack_id')->orderBy('entry.position')
                ->get(['entry.pack_id', 'entry.map_name', 'map.slug', 'map.display_name', 'map.archive_filename', 'map.listed']);
        } catch (QueryException $e) {
            return ['packs' => [], 'error' => $e->getMessage()];
        }

        $byPack = [];
        foreach ($entries as $row) {
            $byPack[(string) $row->pack_id][] = [
                'mapName' => (string) $row->map_name,
                'slug' => Values::read('text', $row->slug),
                'displayName' => Values::read('text', $row->display_name),
                'archiveFilename' => Values::read('text', $row->archive_filename),
                // A name the hub does not hold has no row to unlist, so it is not taken down.
                'takenDown' => $row->listed !== null && ! $row->listed,
            ];
        }

        usort($packRows, self::comparePacks(...));
        $packs = array_map(fn (array $row) => [
            'id' => $row['id'],
            'title' => $row['title'],
            'blurb' => $row['blurb'],
            'featuredAt' => $row['featured_at'],
            'maps' => $byPack[$row['id']] ?? [],
        ], $packRows);

        return ['packs' => $packs, 'error' => null];
    }

    /** Featured first, most recently featured at the top, then the rest by title. */
    private static function comparePacks(array $a, array $b): int
    {
        if ($a['featured_at'] && $b['featured_at']) {
            return strcmp($b['featured_at'], $a['featured_at']);
        }
        if ($a['featured_at']) {
            return -1;
        }
        if ($b['featured_at']) {
            return 1;
        }

        return collator_compare(collator_create('en'), $a['title'], $b['title']);
    }
}
