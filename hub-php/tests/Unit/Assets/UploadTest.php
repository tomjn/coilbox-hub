<?php

namespace Tests\Unit\Assets;

use App\Data\Data;
use App\Domain\Assets\AssetResolver;
use App\Domain\Assets\Caps;
use App\Domain\Assets\Upload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The upload rules against the real `asset` and `game` tables. A test names the
 * world it needs and `world()` writes it.
 */
class UploadTest extends TestCase
{
    use RefreshDatabase;

    private const USER = '11111111-1111-1111-1111-111111111111';

    private const HASH = 'encabc';

    private const LOST = '2026-09-14 12:00:00.000000';

    /** @var list<string> every query run since the last reset, for asserting what was and was not asked */
    private array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->hubToken(self::USER);
        DB::listen(function ($query) {
            $this->asked[] = $query->sql;
        });
    }

    private function declaration(array $over = []): array
    {
        return [...[
            'identity' => AssetResolver::unit('BYAR', 'armsolar'),
            'sourceHash' => 'raw-abc', 'encodeProfile' => 'webp-lossless-256', 'origin' => 'extracted',
            'mime' => 'image/webp', 'bytes' => 4096, 'mapWidth' => null, 'mapHeight' => null,
            'worldHeightMin' => null, 'worldHeightMax' => null, 'sourceArchive' => 'byar_1.2.sdz',
        ], ...$over];
    }

    /** The picture of the declared identity, as the hub holds it, with `$over` changed. */
    private function held(array $over = []): array
    {
        return [...['id' => 'held', 'source_hash' => 'raw-old', 'source_archive' => 'byar_1.1.sdz', 'uploaded_by' => self::USER, 'moderation' => 'approved', 'tier' => 'bucket', 'bytes' => 4096, 'bytes_missing_at' => null], ...$over];
    }

    /** @return array<string, mixed> */
    private function row(array $over = []): array
    {
        return [...[
            'id' => (string) Str::uuid(), 'game' => 'BYAR', 'unit_name' => 'armsolar', 'map_name' => null, 'variant' => 'buildpic',
            'source_hash' => 'raw-x', 'hash' => 'x', 'encode_profile' => 'webp-lossless-256', 'path' => 'units/x.webp',
            'origin' => 'extracted', 'tier' => 'bucket', 'mime' => 'image/webp', 'bytes' => 4096, 'width' => 128, 'height' => 128,
            'map_width' => null, 'map_height' => null, 'source_archive' => 'byar_1.1.sdz', 'seen_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            'promoted_at' => null, 'uploaded_by' => 'other', 'moderation' => 'approved', 'approval_source' => null,
            'created_at' => '2026-09-01 10:00:00.000000', 'updated_at' => '2026-09-01 10:00:00.000000', 'world_height_min' => null,
            'world_height_max' => null, 'rejection_kind' => null, 'blob_path' => null, 'blob_path_tier' => null,
            'bytes_missing_at' => null, 'faction_key' => null,
        ], ...$over];
    }

    /** @param list<array<string, mixed>> $rows */
    private function insertRows(array $rows): void
    {
        foreach (array_chunk($rows, 50) as $chunk) {
            DB::table('asset')->insert($chunk);
        }
    }

    /** @param array{existing?: array|null, unitRenders?: int, recent?: int, factionExists?: bool} $world */
    private function world(array $world = []): void
    {
        $world = [...['existing' => null, 'unitRenders' => 0, 'recent' => 0, 'factionExists' => true], ...$world];

        DB::table('asset')->delete();
        DB::table('game_faction')->delete();
        DB::table('game')->delete();
        $game = '00000000-0000-4000-8000-0000000000aa';
        DB::table('game')->insert(['id' => $game, 'shortname' => 'BYAR', 'links' => '[]', 'conquest_factions' => '[]', 'created_at' => '2026-09-01 10:00:00.000000', 'updated_at' => '2026-09-01 10:00:00.000000']);
        if ($world['factionExists']) {
            DB::table('game_faction')->insert(['game_id' => $game, 'key' => 'armada', 'name' => 'Armada']);
        }

        $rows = [];
        if ($world['existing'] !== null) {
            $rows[] = $this->row($world['existing']);
        }
        // A replacement is one of the stored renders already.
        $fillers = $world['unitRenders'] - (str_starts_with($world['existing']['variant'] ?? '', 'render:') ? 1 : 0);
        for ($i = 0; $i < $fillers; $i++) {
            $rows[] = $this->row(['variant' => 'render:fill'.$i]);
        }
        for ($i = 0; $i < $world['recent']; $i++) {
            $rows[] = $this->row(['unit_name' => 'recent'.$i, 'uploaded_by' => self::USER]);
        }
        $this->insertRows($rows);
        $this->asked = [];
    }

    private function check(array $world = [], array $over = [], ?\Closure $mayReplace = null): array
    {
        $this->world($world);

        return Upload::check(Data::admin(), self::USER, $this->declaration($over), self::HASH, $mayReplace);
    }

    private function refusal(array $result): string
    {
        $this->assertFalse($result['ok']);

        return $result['status'].' '.$result['error'];
    }

    private function grant(string ...$capabilities): void
    {
        foreach ($capabilities as $capability) {
            DB::table('user_capability')->insert(['user_id' => self::USER, 'capability' => $capability, 'granted_at' => '2026-01-01 00:00:00.000000']);
        }
    }

    public function test_a_declaration_that_clears_everything_comes_back_with_its_path(): void
    {
        $this->assertSame(['ok' => true, 'path' => 'units/BYAR/buildpic/encabc.webp', 'replacing' => null, 'conflict' => null], $this->check());
    }

    public function test_pure_refusals_never_ask_the_database(): void
    {
        $this->assertSame('415 `mime` must be one of image/webp, image/png.', $this->refusal($this->check([], ['mime' => 'image/gif'])));
        $this->assertSame('413 A "buildpic" may be at most 262144 bytes. That one declares 262145.', $this->refusal($this->check([], ['bytes' => 262145])));
        $this->assertSame(
            '400 `variant` has to be storable as path segments: letters, digits, dots, dashes and underscores, with segments separated by a colon.',
            $this->refusal($this->check([], ['identity' => AssetResolver::unit('BYAR', 'armsolar', 'render:../x')])),
        );
        $this->assertSame([], $this->asked);
    }

    public function test_the_object_cap_is_the_classs_or_the_backstop(): void
    {
        $this->assertSame(Caps::all()['minimap']['maxBytes'], 512 * 512 * 4);
        $this->assertTrue($this->check([], ['identity' => AssetResolver::map('Comet', 'minimap'), 'bytes' => 512 * 512 * 4])['ok']);
        $this->assertSame('413 A "overlay:metal" may be at most 2097152 bytes. That one declares 2097153.', $this->refusal($this->check([], ['identity' => AssetResolver::map('Comet', 'overlay:metal'), 'bytes' => 2097153])));
    }

    public function test_replacement_rules(): void
    {
        $this->assertSame(['ok' => true, 'path' => 'units/BYAR/buildpic/encabc.webp', 'replacing' => 'held', 'conflict' => null], $this->check(['existing' => $this->held()]));
        $this->assertSame('409 Another account uploaded the asset with that identity, so it cannot be replaced.', $this->refusal($this->check(['existing' => $this->held(['uploaded_by' => 'someone-else'])])));
        $this->assertSame('409 Another account uploaded the asset with that identity, so it cannot be replaced.', $this->refusal($this->check(['existing' => $this->held(['uploaded_by' => null])])));
        $this->assertSame('409 That asset was rejected, and a rejection is not something an upload can undo.', $this->refusal($this->check(['existing' => $this->held(['moderation' => 'rejected'])])));
        $this->assertSame(
            '409 The hub already holds that asset with the same `source_hash`. Check `/api/v1/assets/have` before uploading.',
            $this->refusal($this->check(['existing' => $this->held(['source_hash' => 'raw-abc'])])),
        );
        // The hub lost the bytes, so the same source bytes are exactly what is wanted.
        $this->assertTrue($this->check(['existing' => $this->held(['source_hash' => 'raw-abc', 'bytes_missing_at' => self::LOST])])['ok']);
        $this->assertSame('409 That asset was rejected, and a rejection is not something an upload can undo.', $this->refusal($this->check(['existing' => $this->held(['moderation' => 'rejected', 'bytes_missing_at' => self::LOST])])));
    }

    public function test_source_conflicts_ride_along(): void
    {
        $this->assertNull($this->check(['existing' => $this->held()])['conflict']);

        // The uploader replacing their own picture.
        $own = $this->check(['existing' => $this->held(['source_archive' => 'byar_1.2.sdz'])]);
        $this->assertTrue($own['ok']);
        $this->assertNull($own['conflict']);

        $takeover = $this->check(['existing' => $this->held(['source_archive' => 'byar_1.2.sdz', 'uploaded_by' => 'stranger'])], [], fn () => true);
        $this->assertTrue($takeover['ok']);
        $this->assertSame(['assetId' => 'held', 'sourceArchive' => 'byar_1.2.sdz', 'heldSourceHash' => 'raw-old', 'reportedSourceHash' => 'raw-abc', 'reportedBy' => self::USER], $takeover['conflict']);

        $refused = $this->check(['existing' => $this->held(['source_archive' => 'byar_1.2.sdz', 'uploaded_by' => 'stranger'])]);
        $this->assertSame(409, $refused['status']);
        $this->assertSame('held', $refused['conflict']['assetId']);
    }

    /** A render is drawn by the client, so its bytes change with the client and say nothing about the archive. */
    public function test_a_render_never_carries_a_source_conflict(): void
    {
        $render = ['identity' => AssetResolver::unit('BYAR', 'armsolar', 'render:top')];
        $world = ['existing' => $this->held(['variant' => 'render:top', 'source_archive' => 'byar_1.2.sdz', 'uploaded_by' => 'stranger'])];

        $this->assertNull($this->check($world, $render, fn () => true)['conflict']);
        $refused = $this->check($world, $render);
        $this->assertSame(409, $refused['status']);
        $this->assertNull($refused['conflict']);
    }

    public function test_the_render_ceiling(): void
    {
        $render = ['identity' => AssetResolver::unit('BYAR', 'armsolar', 'render:315')];
        $this->assertSame('409 That unit already has 8 stored renders, which is the ceiling of 8.', $this->refusal($this->check(['unitRenders' => 8], $render)));
        $this->assertTrue($this->check(['unitRenders' => 8, 'existing' => $this->held(['variant' => 'render:315'])], $render)['ok']);
        $this->assertTrue($this->check(['unitRenders' => 8])['ok']);
        $this->assertTrue($this->check(['unitRenders' => 8], ['identity' => AssetResolver::map('Comet')])['ok']);

        // The renders of another unit are not this unit's.
        $this->world();
        $this->insertRows(array_map(fn ($i) => $this->row(['unit_name' => 'armwin', 'variant' => 'render:'.$i]), range(1, 8)));
        $this->assertTrue(Upload::check(Data::admin(), self::USER, $this->declaration($render), self::HASH)['ok']);
    }

    public function test_the_hourly_limit(): void
    {
        $this->assertTrue($this->check(['recent' => Upload::SUBJECT_UPLOADS_PER_HOUR - 1])['ok']);
        $this->assertSame('429 Too many uploads for that subject in the last hour, which is capped at 5000. Try again later.', $this->refusal($this->check(['recent' => Upload::SUBJECT_UPLOADS_PER_HOUR])));

        // Uploads to another game, and uploads older than an hour, do not count.
        $limit = Upload::SUBJECT_UPLOADS_PER_HOUR;
        $this->world();
        $this->insertRows(array_map(fn ($i) => $this->row(['game' => 'OTHER', 'unit_name' => 'u'.$i, 'uploaded_by' => self::USER]), range(1, $limit)));
        $this->assertTrue(Upload::check(Data::admin(), self::USER, $this->declaration(), self::HASH)['ok']);

        $this->world();
        $this->insertRows(array_map(fn ($i) => $this->row(['unit_name' => 'u'.$i, 'uploaded_by' => self::USER, 'seen_at' => now('UTC')->subHours(2)->format('Y-m-d H:i:s.u')]), range(1, $limit)));
        $this->assertTrue(Upload::check(Data::admin(), self::USER, $this->declaration(), self::HASH)['ok']);
    }

    public function test_a_quota_that_cannot_be_read_refuses(): void
    {
        $this->world();
        $result = $this->withBrokenDatabase(fn () => Upload::check(Data::admin(), self::USER, $this->declaration(), self::HASH));
        $this->assertSame('503 The upload quotas could not be read just now. Try again shortly.', $this->refusal($result));
    }

    public function test_two_limits_always_report_the_same_one(): void
    {
        $world = ['unitRenders' => 8, 'recent' => 5000];
        $this->assertSame(409, $this->check($world, ['identity' => AssetResolver::unit('BYAR', 'armsolar', 'render:1')])['status']);
        $this->assertSame(429, $this->check($world)['status']);
    }

    public function test_faction_logos(): void
    {
        $logo = ['identity' => AssetResolver::faction('BYAR', 'armada'), 'bytes' => 3000];
        $this->assertSame(['ok' => true, 'path' => 'factions/BYAR/logo/encabc.webp', 'replacing' => null, 'conflict' => null], $this->check([], $logo));
        $this->assertSame('404 The game "BYAR" has no faction with the key "armada".', $this->refusal($this->check(['factionExists' => false], $logo)));

        $this->assertSame('413 A "logo" may be at most 65536 bytes. That one declares 65537.', $this->refusal($this->check([], [...$logo, 'bytes' => 65537])));

    }

    public function test_replace_any_asset(): void
    {
        $asked = 0;
        $may = function () use (&$asked) {
            $asked++;

            return true;
        };
        $this->assertSame('held', $this->check(['existing' => $this->held(['uploaded_by' => 'other'])], [], $may)['replacing']);
        $this->assertSame(1, $asked);

        $this->check(['existing' => $this->held()], [], $may);
        $this->assertSame(1, $asked, 'asked only when the picture is somebody else\'s');

        $this->assertSame(409, $this->check(['existing' => $this->held(['uploaded_by' => 'other', 'moderation' => 'rejected'])], [], $may)['status']);
        $this->assertSame(409, $this->check(['existing' => $this->held(['uploaded_by' => 'other', 'source_hash' => 'raw-abc'])], [], $may)['status']);
        $this->assertSame(429, $this->check(['existing' => $this->held(['uploaded_by' => 'other']), 'recent' => 5000], [], $may)['status']);
    }

    public function test_capabilities(): void
    {
        $this->grant('can_moderate');
        $user = Data::forUser(self::USER, 'aal1');
        $this->assertTrue(Upload::skipsQueue($user));
        $this->assertFalse(Upload::mayReplaceAnyAsset($user));

        DB::table('user_capability')->delete();
        $this->grant('can_publish_unreviewed');
        $this->assertTrue(Upload::skipsQueue($user));

        DB::table('user_capability')->delete();
        $this->grant('can_seed_assets');
        $this->assertFalse(Upload::skipsQueue($user));

        DB::table('user_capability')->delete();
        $this->grant('can_replace_any_asset');
        $this->assertTrue(Upload::mayReplaceAnyAsset($user));
    }

    public function test_a_capability_that_could_not_be_read_is_no(): void
    {
        $this->grant('can_moderate', 'can_replace_any_asset');
        $user = Data::forUser(self::USER, 'aal1');
        $this->withBrokenDatabase(function () use ($user) {
            $this->assertFalse(Upload::skipsQueue($user));
            $this->assertFalse(Upload::mayReplaceAnyAsset($user));
        });
    }

    public function test_a_new_row(): void
    {
        $this->world();
        $id = Upload::write(Data::admin(), self::USER, $this->declaration(), self::HASH, 'units/BYAR/buildpic/encabc.webp', ['width' => 128, 'height' => 128], null, false);

        $row = (array) DB::table('asset')->sole();
        $this->assertSame($id, $row['id']);
        $this->assertEquals([
            'game' => 'BYAR', 'unit_name' => 'armsolar', 'map_name' => null, 'faction_key' => null, 'variant' => 'buildpic',
            'source_hash' => 'raw-abc', 'hash' => 'encabc', 'encode_profile' => 'webp-lossless-256', 'path' => 'units/BYAR/buildpic/encabc.webp',
            'origin' => 'extracted', 'tier' => 'bucket', 'mime' => 'image/webp', 'bytes' => 4096, 'width' => 128, 'height' => 128,
            'map_width' => null, 'map_height' => null, 'world_height_min' => null, 'world_height_max' => null, 'source_archive' => 'byar_1.2.sdz',
            'moderation' => 'pending', 'approval_source' => null, 'uploaded_by' => self::USER,
        ], array_intersect_key($row, array_flip([
            'game', 'unit_name', 'map_name', 'faction_key', 'variant', 'source_hash', 'hash', 'encode_profile', 'path', 'origin', 'tier', 'mime', 'bytes',
            'width', 'height', 'map_width', 'map_height', 'world_height_min', 'world_height_max', 'source_archive', 'moderation', 'approval_source', 'uploaded_by',
        ])));
    }

    public function test_a_faction_row_names_its_faction_and_no_unit_or_map(): void
    {
        $this->world();
        Upload::write(Data::admin(), self::USER, $this->declaration(['identity' => AssetResolver::faction('BYAR', 'armada')]), self::HASH, 'p', ['width' => 64, 'height' => 64], null, true);

        $row = DB::table('asset')->sole();
        $this->assertSame(['BYAR', 'armada', null, null, 'approved', 'bypass'], [$row->game, $row->faction_key, $row->unit_name, $row->map_name, $row->moderation, $row->approval_source]);
    }

    public function test_a_replacement_goes_back_to_the_queue_as_the_uploaders(): void
    {
        $this->world(['existing' => $this->held(['bytes_missing_at' => self::LOST, 'approval_source' => 'moderator'])]);
        // The database refuses to hand a picture to another account that lacks this.
        DB::table('user_capability')->insert(['user_id' => 'new-owner', 'capability' => 'can_replace_any_asset', 'granted_at' => '2026-01-01 00:00:00.000000']);
        $id = Upload::write(Data::admin(), 'new-owner', $this->declaration(), self::HASH, 'p', ['width' => 128, 'height' => 128], 'held', false);
        $this->assertSame('held', $id);

        $row = DB::table('asset')->sole();
        $this->assertSame(['pending', null, 'bucket', null, 'new-owner', 'p', 'raw-abc'], [
            $row->moderation, $row->approval_source, $row->tier, $row->bytes_missing_at, $row->uploaded_by, $row->path, $row->source_hash,
        ]);
        $this->assertGreaterThan(now('UTC')->subMinute()->format('Y-m-d H:i:s'), $row->seen_at);
    }

    public function test_a_failed_write_is_null(): void
    {
        $this->world();
        $this->withBrokenDatabase(function () {
            $this->assertNull(Upload::write(Data::admin(), self::USER, $this->declaration(), self::HASH, 'p', ['width' => 1, 'height' => 1], null, false));
            $this->assertNull(Upload::write(Data::admin(), self::USER, $this->declaration(), self::HASH, 'p', ['width' => 1, 'height' => 1], 'held', false));
        });
    }
}
