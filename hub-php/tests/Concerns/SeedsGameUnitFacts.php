<?php

namespace Tests\Concerns;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use stdClass;

/**
 * Rows for a game's units, revisions, releases and sides in the database, shaped
 * the way the catalogue reads return them, so a test names only the columns it
 * cares about. The test needs the database migrated (`RefreshDatabase`).
 */
trait SeedsGameUnitFacts
{
    /**
     * Adds a game and answers its id. `$over` replaces any `game` column.
     *
     * @param  array<string, mixed>  $over
     */
    protected function insertGame(string $shortname = 'BA', array $over = []): string
    {
        $now = Carbon::parse('2026-01-01T00:00:00Z')->utc()->format('Y-m-d H:i:s.u');
        $id = (string) Str::uuid();
        $row = $over + [
            'id' => $id, 'shortname' => $shortname, 'display_name' => null, 'description' => null, 'links' => [],
            'start_units' => null, 'submitted_by' => null, 'created_at' => $now, 'updated_at' => $now, 'owner_user_id' => null,
            'logo_path' => null, 'logo_hash' => null, 'banner_path' => null, 'banner_hash' => null, 'hidden_at' => null,
            'hidden_by' => null, 'logo_staged_tier' => null, 'banner_staged_tier' => null, 'featured_at' => null,
            'featured_by' => null, 'card_path' => null, 'card_hash' => null, 'card_staged_tier' => null,
            'conquest_factions' => [], 'base_game' => null,
        ];
        foreach (['links', 'start_units', 'conquest_factions'] as $json) {
            $row[$json] = $row[$json] === null ? null : json_encode($row[$json]);
        }
        foreach (['created_at', 'updated_at', 'hidden_at', 'featured_at'] as $time) {
            $row[$time] = $row[$time] === null ? null : Carbon::parse((string) $row[$time])->utc()->format('Y-m-d H:i:s.u');
        }
        DB::table('game')->insert($row);

        return (string) $row['id'];
    }

    protected function gameId(string $shortname): string
    {
        return (string) DB::table('game')->where('shortname', $shortname)->value('id');
    }

    /**
     * Adds releases to a game. Each is `['version' => ..., 'last_seen_at' => ..., 'reported_in_full' => ...]`.
     *
     * @param  list<array<string, mixed>>  $releases
     */
    protected function insertReleases(string $shortname, array $releases): void
    {
        $gameId = $this->gameId($shortname);
        foreach ($releases as $release) {
            $seen = Carbon::parse($release['last_seen_at'] ?? '2026-01-01T00:00:00Z')->utc()->format('Y-m-d H:i:s.u');
            DB::table('game_version')->insert([
                'game_id' => $gameId,
                'version' => $release['version'],
                'first_seen_at' => $seen,
                'last_seen_at' => $seen,
                'reported_in_full' => $release['reported_in_full'] ?? false,
            ]);
        }
    }

    /**
     * Adds sides to a game. Each is `['key' => ..., 'name' => ...]`.
     *
     * @param  list<array<string, mixed>>  $factions
     */
    protected function insertFactions(string $shortname, array $factions): void
    {
        $gameId = $this->gameId($shortname);
        foreach ($factions as $faction) {
            DB::table('game_faction')->insert([
                'game_id' => $gameId, 'key' => $faction['key'], 'name' => $faction['name'],
                'logo_path' => $faction['logo_path'] ?? null, 'logo_hash' => null,
            ]);
        }
    }

    /**
     * Adds units to a game, each with the columns it names and its `game_unit_revision`
     * rows when it has any. Answers the unit ids by name.
     *
     * @param  list<array<string, mixed>>  $units
     * @return array<string, int>
     */
    protected function insertUnits(string $shortname, array $units): array
    {
        $gameId = $this->gameId($shortname);
        $now = Carbon::parse('2026-01-01T00:00:00Z')->utc()->format('Y-m-d H:i:s.u');
        $ids = [];
        foreach ($units as $unit) {
            $revisions = $unit['game_unit_revision'] ?? [];
            unset($unit['game_unit_revision']);
            $row = $unit + [
                'full_name' => null, 'faction_key' => null, 'build_options' => [], 'stats' => [], 'morph_targets' => [],
                'source_version' => null, 'removed_at' => null, 'snippet' => null,
            ];
            $id = DB::table('game_unit')->insertGetId([
                'game_id' => $gameId,
                'unit_name' => $row['unit_name'],
                'full_name' => $row['full_name'],
                'faction_key' => $row['faction_key'],
                'build_options' => json_encode($row['build_options']),
                'stats' => json_encode($row['stats'] ?: new stdClass),
                'facts_digest' => 'digest-'.$row['unit_name'],
                'source_version' => $row['source_version'],
                'removed_at' => $row['removed_at'] === null ? null : Carbon::parse((string) $row['removed_at'])->utc()->format('Y-m-d H:i:s.u'),
                'last_seen_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
                'snippet' => $row['snippet'],
                'morph_targets' => json_encode($row['morph_targets']),
            ]);
            $ids[$row['unit_name']] = $id;
            foreach ($revisions as $revision) {
                DB::table('game_unit_revision')->insert([
                    'unit_id' => $id,
                    'version' => $revision['version'],
                    'full_name' => $revision['full_name'] ?? null,
                    'faction_key' => $revision['faction_key'] ?? null,
                    'build_options' => json_encode($revision['build_options'] ?? []),
                    'stats' => json_encode(($revision['stats'] ?? []) ?: new stdClass),
                    'facts_digest' => 'digest-'.$row['unit_name'].'-'.$revision['version'],
                    'recorded_at' => $now,
                    'morph_targets' => json_encode($revision['morph_targets'] ?? []),
                ]);
            }
        }

        return $ids;
    }

    /**
     * An approved picture for a unit, as the picture ladder reads it.
     *
     * @param  array<string, mixed>  $over
     */
    protected function insertUnitPicture(string $game, string $unit, string $variant, array $over = []): void
    {
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        DB::table('asset')->insert($over + [
            'id' => (string) Str::uuid(), 'game' => $game, 'unit_name' => $unit, 'map_name' => null, 'variant' => $variant,
            'source_hash' => 'raw-'.md5($unit.$variant), 'hash' => md5($unit.$variant), 'encode_profile' => 'webp-lossless-256',
            'path' => "units/{$game}/{$unit}/".str_replace(':', '-', $variant).'.webp', 'origin' => 'extracted', 'tier' => 'static',
            'mime' => 'image/webp', 'bytes' => 40, 'width' => 256, 'height' => 256, 'map_width' => null, 'map_height' => null,
            'source_archive' => 'ba_1.0.sdz', 'seen_at' => $now, 'promoted_at' => null, 'uploaded_by' => null,
            'moderation' => 'approved', 'approval_source' => null, 'created_at' => $now, 'updated_at' => $now,
            'world_height_min' => null, 'world_height_max' => null, 'rejection_kind' => null, 'blob_path' => null,
            'blob_path_tier' => null, 'bytes_missing_at' => null, 'faction_key' => null,
        ]);
    }
}
