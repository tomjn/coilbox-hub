<?php

namespace Tests\Feature\Mirrors;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** `GET /api/v1/archives/search`, the springfiles-shaped lookup pr-downloader asks when springfiles lacks an archive. */
class ArchiveSearchApiTest extends TestCase
{
    use RefreshDatabase;

    private const MAP = 'dddddddd-0000-4000-8000-000000000001';

    private const GAME = 'dddddddd-0000-4000-8000-000000000002';

    private const MAP_SHA = '58648994035e7d2b82ee74b1aa5a66e772655bddf03156fc4ee439a1b8872ef2';

    private const GAME_SHA = '1111111111111111111111111111111111111111111111111111111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
        DB::table('mirror')->insert([
            'id' => 'jj-darkstars', 'name' => 'jj.darkstars.co.uk', 'base_url' => 'https://mirror.test',
            'public_key' => str_repeat('k', 43), 'enabled' => true, 'healthy' => true,
            'created_at' => '2026-11-17 12:00:00.000000',
        ]);
    }

    /** @param array<string, mixed> $over */
    private function archive(string $id, array $over = []): void
    {
        $filename = $over['filename'] ?? 'Comet Catcher 1.8.sd7';
        DB::table('archive')->insert($over + [
            'id' => $id, 'sha256' => self::MAP_SHA, 'filename' => $filename, 'filename_lower' => mb_strtolower($filename),
            'kind' => 'map', 'internal_name' => 'Comet Catcher 1.8', 'version' => '', 'shortname' => null, 'author' => null,
            'description' => null, 'size' => 43, 'uploader' => null, 'state' => 'listed', 'game_id' => null,
            'upload_mirror_id' => 'jj-darkstars', 'reserved_until' => null, 'listed_at' => '2026-11-18 10:00:00.000000',
            'created_at' => '2026-11-18 09:00:00.000000', 'updated_at' => '2026-11-18 10:00:00.000000',
        ]);
        DB::table('archive_mirror')->insert([
            'archive_id' => $id, 'mirror_id' => 'jj-darkstars',
            'first_seen_at' => '2026-11-18 10:00:00.000000', 'last_seen_at' => '2026-11-18 10:00:00.000000',
        ]);
    }

    private function game(): void
    {
        $this->archive(self::GAME, [
            'sha256' => self::GAME_SHA, 'filename' => 'bar-test-1.sdz', 'kind' => 'game',
            'internal_name' => 'Beyond All Reason test-1', 'version' => 'test-1', 'shortname' => 'bar',
        ]);
    }

    public function test_a_listed_map_held_by_a_healthy_mirror_is_found(): void
    {
        $this->archive(self::MAP);

        $response = $this->get('/api/v1/archives/search?category=map&springname=Comet%20Catcher%201.8');

        $response->assertOk()->assertExactJson([[
            'category' => 'map', 'springname' => 'Comet Catcher 1.8', 'version' => '',
            'filename' => 'Comet Catcher 1.8.sd7', 'size' => 43, 'sha256' => self::MAP_SHA,
            'mirrors' => ['https://hub.test/api/v1/archives/'.self::MAP_SHA.'/download/jj-darkstars'],
        ]]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }

    public function test_a_listed_game_is_found_without_a_category(): void
    {
        $this->game();

        $body = $this->get('/api/v1/archives/search?springname=Beyond%20All%20Reason%20test-1')->assertOk()->json();

        $this->assertCount(1, $body);
        $this->assertSame('game', $body[0]['category']);
        $this->assertSame('bar-test-1.sdz', $body[0]['filename']);
        $this->assertSame(['https://hub.test/api/v1/archives/'.self::GAME_SHA.'/download/jj-darkstars'], $body[0]['mirrors']);
    }

    public function test_category_filters_by_kind(): void
    {
        $this->archive(self::MAP);

        $this->get('/api/v1/archives/search?category=game&springname=Comet%20Catcher%201.8')->assertOk()->assertExactJson([]);
    }

    public function test_engine_category_returns_nothing(): void
    {
        $this->archive(self::MAP);

        $this->get('/api/v1/archives/search?category=engine&springname=Comet%20Catcher%201.8')->assertOk()->assertExactJson([]);
    }

    public function test_unlisted_archive_is_not_found(): void
    {
        $this->archive(self::MAP, ['state' => 'uploading', 'listed_at' => null]);

        $this->get('/api/v1/archives/search?springname=Comet%20Catcher%201.8')->assertOk()->assertExactJson([]);
    }

    public function test_archive_without_a_healthy_copy_is_left_out(): void
    {
        $this->archive(self::MAP);

        DB::table('mirror')->update(['healthy' => false]);
        $this->get('/api/v1/archives/search?springname=Comet%20Catcher%201.8')->assertOk()->assertExactJson([]);

        DB::table('mirror')->update(['healthy' => true, 'enabled' => false]);
        $this->get('/api/v1/archives/search?springname=Comet%20Catcher%201.8')->assertOk()->assertExactJson([]);
    }

    public function test_bad_springname_is_rejected(): void
    {
        foreach (['', '?springname=', '?springname='.str_repeat('a', 257)] as $query) {
            $response = $this->get('/api/v1/archives/search'.$query)->assertStatus(400);
            $this->assertIsString($response->json('error'));
        }
    }
}
