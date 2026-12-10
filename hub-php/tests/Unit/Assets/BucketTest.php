<?php

namespace Tests\Unit\Assets;

use App\Domain\Account\Caller;
use App\Domain\Assets\Bucket;
use App\Domain\Assets\Cdn;
use App\Domain\Assets\StagedObjects;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Ported from `lib/assets/bucket.test.ts`. */
class BucketTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = 'units/bar/buildpic/abc.webp';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.asset_cdn_base' => null,
            'app.url' => 'https://hub.example',
        ]);
        Storage::fake('staged');
    }

    public function test_a_bucket_path_becomes_the_hubs_own_route(): void
    {
        $this->assertSame('https://hub.example/assets/staged/units/bar/buildpic/abc.webp', Bucket::tierUrl(self::PATH));
        $this->assertSame('https://hub.example/assets/staged/units/bar/buildpic/abc.webp', Bucket::tierUrl('/'.self::PATH));
    }

    /** An asset row at the path, and the object on the disk when `$object` is true. */
    private function stage(string $tier = 'bucket', string $moderation = 'approved', bool $object = true, string $path = self::PATH): void
    {
        DB::table('asset')->insert([
            'id' => '00000000-0000-4000-8000-000000000001', 'game' => 'bar', 'unit_name' => 'armsolar', 'map_name' => null, 'variant' => 'buildpic',
            'source_hash' => 'raw', 'hash' => 'abc', 'encode_profile' => 'webp-lossless-256', 'path' => $path, 'origin' => 'extracted',
            'tier' => $tier, 'mime' => 'image/webp', 'bytes' => 5, 'width' => 256, 'height' => 256, 'map_width' => null, 'map_height' => null,
            'source_archive' => 'a.sdz', 'seen_at' => '2026-09-01 10:00:00.000000', 'promoted_at' => null, 'uploaded_by' => null,
            'moderation' => $moderation, 'approval_source' => $moderation === 'approved' ? 'seed' : null,
            'created_at' => '2026-09-01 10:00:00.000000', 'updated_at' => '2026-09-01 10:00:00.000000',
        ]);
        if ($object) {
            StagedObjects::upload($path, 'hello', 'image/webp', false);
        }
    }

    private function fetch(): ?array
    {
        return Bucket::fetchApprovedStagedPicture(Caller::server(), self::PATH);
    }

    public function test_an_approved_bucket_rows_bytes_are_read_from_the_bucket_at_its_path(): void
    {
        $this->stage();

        $this->assertSame(['bytes' => 'hello', 'mime' => 'image/webp'], $this->fetch());
    }

    public function test_a_row_that_is_not_approved_or_is_at_another_path_is_null(): void
    {
        $this->stage(moderation: 'pending');
        $this->assertNull($this->fetch());
        $this->assertNull(Bucket::fetchApprovedStagedPicture(Caller::server(), 'units/bar/buildpic/other.webp'));
    }

    public function test_a_promoted_row_answers_with_its_durable_url_and_needs_no_object(): void
    {
        $this->stage('static', object: false);

        $this->assertSame(['promoted' => Cdn::staticTierUrl(self::PATH)], $this->fetch());
    }

    public function test_no_approved_row_is_null_even_with_an_object_on_the_disk(): void
    {
        StagedObjects::upload(self::PATH, 'hello', 'image/webp', false);

        $this->assertNull($this->fetch());
    }

    public function test_an_approved_row_with_no_object_is_null(): void
    {
        $this->stage(object: false);
        $this->assertNull($this->fetch());

        // The row says the object is there and the file is gone.
        StagedObjects::upload(self::PATH, 'hello', 'image/webp', false);
        unlink(StagedObjects::file(self::PATH));
        $this->assertNull($this->fetch());
    }

    public function test_a_failed_row_read_throws(): void
    {
        $this->expectException(QueryException::class);
        $this->withBrokenDatabase(fn () => $this->fetch());
    }
}
