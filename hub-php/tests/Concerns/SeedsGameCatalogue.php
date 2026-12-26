<?php

namespace Tests\Concerns;

use App\Domain\Assets\Asset;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** A small game catalogue in the hub's tables. */
trait SeedsGameCatalogue
{
    protected const GAME = '00000000-0000-4000-8000-0000000000aa';

    protected const HIDDEN_GAME = '00000000-0000-4000-8000-0000000000bb';

    protected const OWNER = '11111111-1111-1111-1111-111111111111';

    protected const STRANGER = '22222222-2222-2222-2222-222222222222';

    protected function seedCatalogue(): void
    {
        $at = fn (string $time) => Carbon::parse($time)->utc()->format('Y-m-d H:i:s.u');
        DB::table('game')->insert([
            $this->gameRow(self::GAME, 'BA', ['display_name' => 'Balanced Annihilation', 'owner_user_id' => self::OWNER, 'start_units' => '["armcom","corcom"]', 'created_at' => $at('2026-08-21T10:00:00Z')]),
            $this->gameRow(self::HIDDEN_GAME, 'HID', ['hidden_at' => $at('2026-09-01T00:00:00Z'), 'created_at' => $at('2026-08-22T10:00:00Z')]),
        ]);
        DB::table('game_version')->insert([
            ['id' => 1, 'game_id' => self::GAME, 'version' => '1.0', 'first_seen_at' => $at('2026-08-21T10:00:00Z'), 'last_seen_at' => $at('2026-08-21T10:00:00.5Z'), 'reported_in_full' => true],
            ['id' => 2, 'game_id' => self::GAME, 'version' => '2.0', 'first_seen_at' => $at('2026-09-21T10:00:00Z'), 'last_seen_at' => $at('2026-09-21T10:00:00.123456Z'), 'reported_in_full' => false],
            ['id' => 3, 'game_id' => self::HIDDEN_GAME, 'version' => '0.1', 'first_seen_at' => $at('2026-08-22T10:00:00Z'), 'last_seen_at' => $at('2026-08-22T10:00:00Z'), 'reported_in_full' => false],
        ]);
        DB::table('game_faction')->insert([
            ['id' => 1, 'game_id' => self::GAME, 'key' => 'arm', 'name' => 'Arm', 'logo_path' => null, 'logo_hash' => null],
            ['id' => 2, 'game_id' => self::GAME, 'key' => 'core', 'name' => 'Core', 'logo_path' => null, 'logo_hash' => null],
            ['id' => 3, 'game_id' => self::GAME, 'key' => 'random', 'name' => 'Random', 'logo_path' => null, 'logo_hash' => null],
        ]);
        DB::table('game_unit')->insert([
            $this->unitRow(1, self::GAME, 'armcom', ['full_name' => 'Arm Commander', 'faction_key' => 'arm', 'build_options' => '["armsolar","armlab"]', 'stats' => '{"health":3000,"metalCost":0}']),
            $this->unitRow(2, self::GAME, 'armsolar', ['full_name' => 'Solar Collector', 'faction_key' => 'arm', 'stats' => '{"health":340}']),
            $this->unitRow(3, self::GAME, 'corcom', ['full_name' => 'Core Commander', 'faction_key' => 'core']),
            $this->unitRow(4, self::GAME, 'armold', ['full_name' => 'Old Thing', 'faction_key' => 'arm', 'removed_at' => $at('2026-09-21T10:00:00Z')]),
            $this->unitRow(5, self::HIDDEN_GAME, 'secret', ['full_name' => 'Secret']),
        ]);
        DB::table('game_unit_revision')->insert([
            $this->revisionRow(1, 1, '1.0', ['full_name' => 'Arm Commander', 'stats' => '{"health":2500}']),
            $this->revisionRow(2, 1, '2.0', ['full_name' => 'Arm Commander', 'stats' => '{"health":3000,"metalCost":0}']),
            $this->revisionRow(3, 5, '0.1', ['full_name' => 'Secret']),
        ]);
        DB::table('game_download_source')->insert([
            ['id' => 1, 'game_id' => self::GAME, 'kind' => 'rapid', 'value' => 'ba:stable', 'asset' => null, 'filename' => null, 'sort_order' => 0],
        ]);
    }

    /** @return array<string, mixed> */
    private function gameRow(string $id, string $shortname, array $over = []): array
    {
        $now = Carbon::parse('2026-08-21T10:00:00Z')->utc()->format('Y-m-d H:i:s.u');

        return $over + [
            'id' => $id, 'shortname' => $shortname, 'display_name' => null, 'description' => null, 'links' => '[]',
            'start_units' => null, 'submitted_by' => null, 'created_at' => $now, 'updated_at' => $now, 'owner_user_id' => null,
            'logo_path' => null, 'logo_hash' => null, 'banner_path' => null, 'banner_hash' => null, 'hidden_at' => null,
            'hidden_by' => null, 'logo_staged_tier' => null, 'banner_staged_tier' => null, 'featured_at' => null,
            'featured_by' => null, 'card_path' => null, 'card_hash' => null, 'card_staged_tier' => null,
            'conquest_factions' => '[]', 'base_game' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function unitRow(int $id, string $gameId, string $name, array $over = []): array
    {
        $now = Carbon::parse('2026-08-21T10:00:00Z')->utc()->format('Y-m-d H:i:s.u');

        return $over + [
            'id' => $id, 'game_id' => $gameId, 'unit_name' => $name, 'full_name' => null, 'faction_key' => null,
            'build_options' => '[]', 'stats' => '{}', 'facts_digest' => 'digest-'.$name, 'source_version' => '2.0',
            'removed_at' => null, 'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now, 'snippet' => null,
            'morph_targets' => '[]',
        ];
    }

    /** @return array<string, mixed> */
    private function revisionRow(int $id, int $unitId, string $version, array $over = []): array
    {
        return $over + [
            'id' => $id, 'unit_id' => $unitId, 'version' => $version, 'full_name' => null, 'faction_key' => null,
            'build_options' => '[]', 'stats' => '{}', 'facts_digest' => 'digest-'.$id,
            'recorded_at' => Carbon::parse('2026-08-21T10:00:00Z')->utc()->format('Y-m-d H:i:s.u'), 'morph_targets' => '[]',
        ];
    }

    /** An approved static tier faction logo, as the game page draws it. */
    protected function seedFactionLogo(string $shortname, string $factionKey, string $path): void
    {
        DB::table('asset')->insert([
            'id' => '55555555-5555-4555-8555-'.substr(md5($shortname.$factionKey), 0, 12), 'game' => $shortname, 'unit_name' => null,
            'map_name' => null, 'variant' => Asset::factionLogoVariant(), 'source_hash' => 'raw-'.$factionKey, 'hash' => str_repeat('b', 64),
            'encode_profile' => 'webp-lossless-256', 'path' => $path, 'origin' => 'extracted', 'tier' => 'static', 'mime' => 'image/webp',
            'bytes' => 40, 'width' => 128, 'height' => 128, 'map_width' => null, 'map_height' => null, 'source_archive' => 'ba.sdz',
            'seen_at' => '2026-11-01 10:00:00.000000', 'promoted_at' => null, 'uploaded_by' => null, 'moderation' => 'approved',
            'approval_source' => 'seed', 'created_at' => '2026-11-01 10:00:00.000000', 'updated_at' => '2026-11-01 10:00:00.000000',
            'world_height_min' => null, 'world_height_max' => null, 'rejection_kind' => null, 'blob_path' => null, 'blob_path_tier' => null,
            'bytes_missing_at' => null, 'faction_key' => $factionKey,
        ]);
    }

    /** The game `$displayName`, shortname SF, with a Heavy Tank that has an approved buildpic. */
    protected function seedHeavyTank(string $displayName): void
    {
        $id = 'dddddddd-0000-4000-8000-000000000002';
        $now = '2026-10-01 10:00:00.000000';
        DB::table('game')->insert($this->gameRow($id, 'SF', ['display_name' => $displayName]));
        DB::table('game_unit')->insert([
            'game_id' => $id, 'unit_name' => 'tank', 'full_name' => 'Heavy Tank', 'build_options' => '[]', 'stats' => '{}',
            'facts_digest' => 'd', 'morph_targets' => '[]', 'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('asset')->insert([
            'id' => 'cccccccc-0000-4000-8000-000000000098', 'game' => 'SF', 'unit_name' => 'tank', 'variant' => 'buildpic',
            'source_hash' => 'raw', 'hash' => str_repeat('8', 64), 'encode_profile' => 'webp', 'path' => 'units/tank.webp',
            'origin' => 'extracted', 'tier' => 'static', 'mime' => 'image/webp', 'bytes' => 40, 'width' => 64, 'height' => 64,
            'source_archive' => 'sf', 'seen_at' => $now, 'moderation' => 'approved', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    /** A published item for a game, counted in the games listing's item count. */
    protected function seedItem(string $id, string $gameKey): void
    {
        DB::table('item')->insert([
            'id' => $id, 'kind' => 'preset', 'kind_version' => 1, 'title' => 'An item', 'description' => '', 'game_key' => $gameKey,
            'tags' => '[]', 'container' => '{}', 'author_id' => self::OWNER, 'author_name' => 'Owner',
            'created_at' => '2026-11-01 10:00:00.000000', 'updated_at' => '2026-11-01 10:00:00.000000', 'import_count' => 0,
        ]);
    }

    /** A listed archive of a game held by a healthy mirror at https://m.test. */
    protected function seedGameMirrorCopy(string $gameId, string $filename, string $sha256): void
    {
        DB::table('mirror')->insertOrIgnore([
            'id' => 'm-test', 'name' => 'm.test', 'base_url' => 'https://m.test', 'public_key' => 'k', 'enabled' => true,
            'healthy' => true, 'created_at' => '2026-11-17 12:00:00.000000',
        ]);
        $archive = '44444444-4444-4444-8444-'.substr(md5($sha256), 0, 12);
        DB::table('archive')->insert([
            'id' => $archive, 'sha256' => $sha256, 'filename' => $filename, 'filename_lower' => mb_strtolower($filename),
            'kind' => 'game', 'internal_name' => '', 'version' => '1.0', 'shortname' => null, 'author' => null,
            'description' => null, 'size' => 43, 'uploader' => self::OWNER, 'state' => 'listed', 'game_id' => $gameId,
            'upload_mirror_id' => 'm-test', 'reserved_until' => null, 'listed_at' => '2026-11-18 10:00:00.000000',
            'created_at' => '2026-11-18 09:00:00.000000', 'updated_at' => '2026-11-18 10:00:00.000000',
        ]);
        DB::table('archive_mirror')->insert(['archive_id' => $archive, 'mirror_id' => 'm-test', 'first_seen_at' => '2026-11-18 10:00:00.000000', 'last_seen_at' => '2026-11-18 10:00:00.000000']);
    }
}
