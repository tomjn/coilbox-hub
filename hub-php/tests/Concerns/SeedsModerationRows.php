<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\DB;

/**
 * Rows for the moderation tests, written straight into the tables the
 * moderation pages read. Each helper fills every required column, and `$over`
 * changes the ones a test cares about.
 */
trait SeedsModerationRows
{
    /** @param array<string, mixed> $over */
    protected function moderationItem(string $id, array $over = []): void
    {
        DB::table('item')->insert($over + [
            'id' => $id, 'kind' => 'preset', 'kind_version' => 1, 'title' => 'An item', 'description' => '',
            'game_name' => null, 'map_name' => null, 'tags' => '[]', 'container' => '{}',
            'author_id' => '99999999-9999-4999-8999-999999999999', 'author_name' => 'Owner',
            'created_at' => '2026-10-01 00:00:00.000000', 'updated_at' => '2026-10-01 00:00:00.000000', 'import_count' => 0,
        ]);
    }

    /** @param array<string, mixed> $over */
    protected function moderationReport(string $id, array $over = []): void
    {
        // A report must be about something, so one with no target gets an item of its own.
        if (! isset($over['item_id']) && ! isset($over['map_id']) && ! isset($over['replay_id'])) {
            $over['item_id'] = sprintf('eeeeeeee-0000-4000-8000-%012d', (int) $id);
            $this->moderationItem($over['item_id'], ['title' => 'Reported item '.$id]);
        }
        DB::table('report')->insert($over + [
            'id' => $id, 'item_id' => null, 'reporter_id' => null, 'reason' => 'Spam',
            'created_at' => '2026-10-01 00:00:00.000000', 'handled_at' => null, 'handled_by' => null, 'map_id' => null, 'kind' => null,
        ]);
    }

    /** @param array<string, mixed> $over */
    protected function moderationMap(string $id, string $name, string $slug, array $over = []): void
    {
        DB::table('map')->insert($over + [
            'id' => $id, 'map_name' => $name, 'slug' => $slug, 'display_name' => null, 'description' => null, 'map_version' => null,
            'archive_filename' => null, 'width_elmos' => 6144, 'height_elmos' => 6144, 'world_height_min' => -10.0,
            'world_height_max' => 300.0, 'min_wind' => null, 'max_wind' => null, 'tidal_strength' => null, 'void_water' => null,
            'void_ground' => null, 'water_coverage' => null, 'appearance' => '{}', 'curated_tags' => '[]', 'source_hash' => 'h',
            'source_archive' => $name, 'catalog_version' => 1, 'facts_digest' => 'd', 'submitted_by' => null,
            'seen_at' => '2026-10-01 10:00:00.000000', 'created_at' => '2026-10-01 10:00:00.000000',
            'updated_at' => '2026-10-01 10:00:00.000000', 'featured_at' => null, 'featured_by' => null, 'owner_user_id' => null,
        ]);
    }

    /** @param array<string, mixed> $over */
    protected function moderationAsset(string $id, array $over = []): void
    {
        DB::table('asset')->insert($over + [
            'id' => $id, 'game' => 'bar', 'unit_name' => 'armsolar', 'map_name' => null, 'variant' => 'buildpic',
            'source_hash' => 'raw-abc', 'hash' => str_repeat('a', 64), 'encode_profile' => 'webp-lossless-256',
            'path' => 'units/bar/buildpic/abc.webp', 'origin' => 'uploaded', 'tier' => 'bucket', 'mime' => 'image/webp',
            'bytes' => 20480, 'width' => 128, 'height' => 128, 'map_width' => null, 'map_height' => null,
            'source_archive' => 'bar_1.2.sdz', 'seen_at' => '2026-10-01 00:00:00.000000', 'promoted_at' => null,
            'uploaded_by' => null, 'moderation' => 'pending', 'approval_source' => null,
            'created_at' => '2026-10-01 00:00:00.000000', 'updated_at' => '2026-10-01 00:00:00.000000',
            'world_height_min' => null, 'world_height_max' => null, 'rejection_kind' => null, 'blob_path' => null,
            'blob_path_tier' => null, 'bytes_missing_at' => null, 'faction_key' => null,
        ]);
    }

    /** @param array<string, mixed> $over */
    protected function moderationMirror(string $id, array $over = []): void
    {
        DB::table('mirror')->insert($over + [
            'id' => $id, 'name' => $id, 'base_url' => 'https://'.$id.'.example.org', 'public_key' => str_repeat('k', 43),
            'enabled' => true, 'healthy' => true, 'last_report_at' => '2026-11-18 10:00:00.000000', 'last_check_at' => '2026-11-18 10:00:00.000000',
            'last_catalogue_seq' => 12, 'created_at' => '2026-11-17 12:00:00.000000',
        ]);
    }

    /**
     * An archive row. Its sha, filename and internal name come from `$id`, so
     * archives made with different ids never collide on the unique indexes.
     *
     * @param  array<string, mixed>  $over
     */
    protected function moderationArchive(string $id, array $over = []): void
    {
        DB::table('archive')->insert($over + [
            'id' => $id, 'sha256' => hash('sha256', $id), 'filename' => $id.'.sdz', 'filename_lower' => $id.'.sdz',
            'kind' => 'map', 'internal_name' => $id, 'version' => '1', 'shortname' => null, 'author' => null, 'description' => null,
            'size' => 43, 'uploader' => null, 'state' => 'listed', 'game_id' => null, 'upload_mirror_id' => null,
            'reserved_until' => null, 'listed_at' => '2026-11-18 10:00:00.000000',
            'created_at' => '2026-11-18 09:00:00.000000', 'updated_at' => '2026-11-18 10:00:00.000000',
        ]);
    }

    /** A mirror holding a copy of an archive. */
    protected function moderationCopy(string $archiveId, string $mirrorId): void
    {
        DB::table('archive_mirror')->insert(['archive_id' => $archiveId, 'mirror_id' => $mirrorId,
            'first_seen_at' => '2026-11-18 10:00:00.000000', 'last_seen_at' => '2026-11-18 10:00:00.000000']);
    }
}
