<?php

namespace Tests\Concerns;

use App\Domain\Maps\AuthorNames;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Rows for the map tests: a map, its credits and start points, the licence
 * rows that decide whether the hub may publish it, and the mirror copies of
 * its archive.
 */
trait SeedsMapRows
{
    /** The table whose reads fail while a test says so, see {@see failQueriesOn()}. */
    private ?string $failingTable = null;

    private bool $failureListening = false;

    /**
     * Makes every query that reads or writes this table throw, as a MariaDB
     * that lost one table would. Pass null to let reads work again. Dropping the table
     * instead would commit on MariaDB and outlive the test.
     */
    protected function failQueriesOn(?string $table): void
    {
        $this->failingTable = $table;
        if ($table === null || $this->failureListening) {
            return;
        }
        $this->failureListening = true;
        // Before the query runs, so a write to the table never happens.
        DB::beforeExecuting(function (string $sql, array $bindings, $connection) {
            if ($this->failingTable !== null && preg_match('/\b(from|join|into|update)\s+[`"]?'.preg_quote($this->failingTable, '/').'[`"]?(\s|$)/i', $sql) === 1) {
                throw new QueryException($connection->getName(), $sql, $bindings, new \Exception('The table is unreadable.'));
            }
        });
    }

    /** @param array<string, mixed> $over */
    protected function seedMap(string $id, string $name, string $slug, array $over = []): void
    {
        DB::table('map')->insert([
            'id' => $id, 'map_name' => $name, 'slug' => $slug, 'display_name' => null, 'description' => null, 'map_version' => null,
            'archive_filename' => null, 'width_elmos' => 6144, 'height_elmos' => 6144, 'world_height_min' => -10.0,
            'world_height_max' => 300.0, 'min_wind' => null, 'max_wind' => null, 'tidal_strength' => null, 'void_water' => null,
            'void_ground' => null, 'water_coverage' => null, 'appearance' => '{}', 'curated_tags' => '[]', 'source_hash' => 'h',
            'source_archive' => $name, 'catalog_version' => 1, 'facts_digest' => 'd', 'submitted_by' => null,
            'seen_at' => '2026-10-01 10:00:00.000000', 'created_at' => '2026-10-01 10:00:00.000000',
            'updated_at' => '2026-10-01 10:00:00.000000', 'featured_at' => null, 'featured_by' => null, 'owner_user_id' => null, ...$over,
        ]);
    }

    /** @param list<array{0: string, 1: string}> $credits raw and key, in credit order */
    protected function seedCredits(string $mapId, array $credits): void
    {
        foreach ($credits as $index => [$raw, $key]) {
            DB::table('map_author')->insert(['map_id' => $mapId, 'credit_index' => $index, 'raw' => $raw, 'key' => $key]);
        }
        // Storing a map's facts keeps the names search reads.
        AuthorNames::store([$mapId]);
    }

    protected function seedStarts(string $mapId, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            DB::table('map_point')->insert(['map_id' => $mapId, 'kind' => 'start', 'ordinal' => $i, 'x' => 1.0, 'z' => 1.0]);
        }
        // Storing a map's facts keeps the count on the map.
        DB::table('map')->where('id', $mapId)->increment('start_positions', $count);
    }

    /**
     * A licence row. With no map name it is the blanket row for every map.
     * A takedown permits neither kind of picture.
     */
    protected function seedMapLicence(?string $mapName = null, string $extracted = 'allowed', string $rendered = 'allowed'): void
    {
        $now = '2026-10-01 10:00:00.000000';
        DB::table('asset_licence')->insert([
            'id' => (string) Str::uuid(), 'all_maps' => $mapName === null ? true : null, 'map_name' => $mapName,
            'checked_at' => $now, 'checked_by' => 'test', 'redistribute_extracted' => $extracted, 'redistribute_rendered' => $rendered,
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** An approved minimap for a map. @param array<string, mixed> $over */
    protected function seedMapPicture(string $mapName, array $over = []): void
    {
        $now = '2026-10-01 10:00:00.000000';
        DB::table('asset')->insert(array_merge([
            'id' => (string) Str::uuid(), 'game' => null, 'unit_name' => null, 'map_name' => $mapName, 'variant' => 'minimap',
            'source_hash' => 'raw', 'hash' => str_repeat('9', 64), 'encode_profile' => 'webp', 'path' => 'maps/comet.webp',
            'origin' => 'extracted', 'tier' => 'static', 'mime' => 'image/webp', 'bytes' => 40, 'width' => 256, 'height' => 256,
            'source_archive' => $mapName, 'seen_at' => $now, 'moderation' => 'approved', 'created_at' => $now, 'updated_at' => $now,
        ], $over));
    }

    protected function seedMapMirrorHost(string $name = 'hakora', string $template = 'http://hakora.xyz/{filename}', int $sort = 0): void
    {
        DB::table('map_mirror_host')->insert(['name' => $name, 'url_template' => $template, 'enabled' => true, 'sort_order' => $sort]);
    }

    /**
     * A listed archive of a map, held by a healthy hub mirror at each base
     * address. The mirror copies then show on the map's facts and listing.
     *
     * @param  list<string>  $baseUrls
     */
    protected function seedMapArchive(string $mapName, array $baseUrls, string $filename = 'comet.sd7', string $listedAt = '2026-11-01 10:00:00.000000'): string
    {
        $id = (string) Str::uuid();
        DB::table('archive')->insert([
            'id' => $id, 'sha256' => str_repeat('ab', 32), 'filename' => $filename, 'filename_lower' => mb_strtolower($filename),
            'kind' => 'map', 'internal_name' => $mapName, 'version' => '', 'shortname' => null, 'author' => null,
            'description' => null, 'size' => 43, 'uploader' => null, 'state' => 'listed', 'game_id' => null,
            'upload_mirror_id' => null, 'reserved_until' => null, 'listed_at' => $listedAt,
            'created_at' => $listedAt, 'updated_at' => $listedAt,
        ]);
        foreach ($baseUrls as $base) {
            // The address is the id, so the mirrors keep the order they were given in.
            $mirror = $base;
            DB::table('mirror')->insertOrIgnore([
                'id' => $mirror, 'name' => $base, 'base_url' => $base, 'public_key' => str_repeat('k', 43),
                'enabled' => true, 'healthy' => true, 'created_at' => $listedAt,
            ]);
            DB::table('archive_mirror')->insert(['archive_id' => $id, 'mirror_id' => $mirror, 'first_seen_at' => $listedAt, 'last_seen_at' => $listedAt]);
        }

        return $id;
    }
}
