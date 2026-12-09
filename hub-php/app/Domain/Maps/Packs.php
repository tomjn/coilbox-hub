<?php

namespace App\Domain\Maps;

use App\Data\Client;
use App\Data\DataException;

/**
 * Map packs, named bundles of maps a moderator puts together for coilbox's Map
 * packs menu, `lib/maps/packs.ts`.
 */
final class Packs
{
    /** The row cap PostgREST had on Supabase. Paging copes with a lower cap. */
    private const ENTRY_PAGE_SIZE = 1000;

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

        $entryRows = [];
        $total = null;
        try {
            while ($total === null || count($entryRows) < $total) {
                $query = $client->from('map_pack_entry')->select('pack_id, map_name, slug, display_name, archive_filename, listed', 'exact');
                if ($onlyId !== null) {
                    $query->eq('pack_id', $onlyId);
                }
                $from = count($entryRows);
                $page = $query->order('pack_id')->order('position')->range($from, $from + self::ENTRY_PAGE_SIZE - 1)->getWithCount();
                $total ??= $page['count'] ?? count($page['rows']);
                if ($page['rows'] === []) {
                    break;
                }
                array_push($entryRows, ...$page['rows']);
            }
        } catch (DataException $e) {
            return ['packs' => [], 'error' => $e->getMessage()];
        }

        $byPack = [];
        foreach ($entryRows as $row) {
            $byPack[$row['pack_id']][] = [
                'mapName' => $row['map_name'],
                'slug' => $row['slug'],
                'displayName' => $row['display_name'],
                'archiveFilename' => $row['archive_filename'],
                // A name the hub does not hold has no row to unlist, so it is not taken down.
                'takenDown' => $row['listed'] === false,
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
