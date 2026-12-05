<?php

namespace Tests\Concerns;

use App\Domain\Container\Container;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Rows for the gallery tests: published items, a map's picture and a game's
 * units. A test names only the columns it cares about. The test needs the
 * database migrated (`RefreshDatabase`).
 */
trait SeedsGalleryRows
{
    /**
     * Adds a published item and answers its id. Arrays given for `tags` and
     * `container` are stored as JSON.
     *
     * @param  array<string, mixed>  $over
     */
    protected function galleryItem(array $over = []): string
    {
        $row = $over + [
            'id' => (string) Str::uuid(), 'kind' => 'preset', 'kind_version' => Container::SUPPORTED_KIND_VERSIONS['preset'],
            'title' => 'An item', 'description' => '', 'game_name' => 'Beyond All Reason', 'map_name' => null, 'tags' => [],
            'container' => ['payload' => new \stdClass], 'author_id' => 'aaaaaaaa-0000-4000-8000-00000000000a', 'author_name' => 'Owner',
            'created_at' => '2026-11-01 10:00:00.000000', 'updated_at' => '2026-11-01 10:00:00.000000', 'import_count' => 0,
        ];
        foreach (['tags', 'container'] as $json) {
            $row[$json] = is_string($row[$json]) ? $row[$json] : json_encode($row[$json]);
        }
        DB::table('item')->insert($row);

        return $row['id'];
    }

    /** Adds an approved picture of a map, the way the picture ladder reads it. */
    protected function galleryMapPicture(string $mapName, string $variant = 'minimap', string $tier = 'static'): void
    {
        $this->galleryAsset(['map_name' => $mapName, 'variant' => $variant, 'tier' => $tier, 'path' => 'maps/'.Str::slug($mapName).'.webp', 'width' => 512, 'height' => 512]);
    }

    /**
     * Adds an approved buildpic of a game's unit.
     *
     * @param  array<string, mixed>  $over
     */
    protected function galleryBuildpic(string $game, string $unit, array $over = []): void
    {
        $this->galleryAsset($over + ['game' => $game, 'unit_name' => $unit, 'variant' => 'buildpic', 'path' => 'units/'.$game.'/buildpic/'.$unit.'.webp', 'width' => 256, 'height' => 256]);
    }

    /** @param array<string, mixed> $over */
    private function galleryAsset(array $over): void
    {
        $now = '2026-11-01 10:00:00.000000';
        $key = ($over['map_name'] ?? $over['unit_name']).$over['variant'];
        DB::table('asset')->insert($over + [
            'id' => (string) Str::uuid(), 'game' => null, 'unit_name' => null, 'map_name' => null,
            'source_hash' => 'raw-'.md5($key), 'hash' => md5($key), 'encode_profile' => 'webp-lossless',
            'origin' => 'extracted', 'tier' => 'static', 'mime' => 'image/webp', 'bytes' => 40, 'width' => 256, 'height' => 256,
            'source_archive' => 'archive', 'seen_at' => $now, 'moderation' => 'approved', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }
}
