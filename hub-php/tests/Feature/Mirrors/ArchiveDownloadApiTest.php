<?php

namespace Tests\Feature\Mirrors;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\Concerns\SeedsMapRows;
use Tests\TestCase;

/** `GET /api/v1/archives/{sha256}/download/{mirrorId}`, the counted redirect pr-downloader follows to a mirror copy. */
class ArchiveDownloadApiTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameCatalogue;
    use SeedsMapRows;

    private const MAP_ID = 'aaaaaaaa-0000-4000-8000-000000000001';

    private const GAME_ID = 'bbbbbbbb-0000-4000-8000-000000000001';

    private const MAP_ARCHIVE = 'dddddddd-0000-4000-8000-000000000001';

    private const GAME_ARCHIVE = 'dddddddd-0000-4000-8000-000000000002';

    private const MAP_SHA = '58648994035e7d2b82ee74b1aa5a66e772655bddf03156fc4ee439a1b8872ef2';

    private const GAME_SHA = '1111111111111111111111111111111111111111111111111111111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedMapLicence();
        $this->seedMap(self::MAP_ID, 'Comet Catcher 1.8', 'comet');
        DB::table('game')->insert($this->gameRow(self::GAME_ID, 'bar'));
        DB::table('mirror')->insert([
            'id' => 'jj-darkstars', 'name' => 'jj.darkstars.co.uk', 'base_url' => 'https://mirror.test',
            'public_key' => str_repeat('k', 43), 'enabled' => true, 'healthy' => true,
            'created_at' => '2026-11-17 12:00:00.000000',
        ]);
        $this->archive(self::MAP_ARCHIVE);
        $this->archive(self::GAME_ARCHIVE, [
            'sha256' => self::GAME_SHA, 'filename' => 'BAR test 1.sdz', 'kind' => 'game',
            'internal_name' => 'Beyond All Reason test-1', 'version' => 'test-1', 'shortname' => 'bar', 'game_id' => self::GAME_ID,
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

    /** @return list<array{0: string, 1: string, 2: int}> kind, target id and count per counted row */
    private function counted(): array
    {
        return DB::table('download_day')->get()->map(fn ($row) => [$row->kind, $row->target_id, (int) $row->count])->all();
    }

    public function test_redirects_to_the_mirror_and_counts_a_map(): void
    {
        $this->get('/api/v1/archives/'.self::MAP_SHA.'/download/jj-darkstars')
            ->assertStatus(302)->assertRedirect('https://mirror.test/maps/Comet%20Catcher%201.8.sd7')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $this->assertSame([['map', self::MAP_ID, 1]], $this->counted());
    }

    public function test_counts_a_game_by_shortname(): void
    {
        $this->get('/api/v1/archives/'.self::GAME_SHA.'/download/jj-darkstars')
            ->assertStatus(302)->assertRedirect('https://mirror.test/games/BAR%20test%201.sdz');

        $this->assertSame([['game', self::GAME_ID, 1]], $this->counted());
    }

    public function test_redirects_even_when_the_map_has_no_map_row(): void
    {
        DB::table('map')->delete();

        $this->get('/api/v1/archives/'.self::MAP_SHA.'/download/jj-darkstars')
            ->assertStatus(302)->assertRedirect('https://mirror.test/maps/Comet%20Catcher%201.8.sd7');

        $this->assertSame([], $this->counted());
    }

    public function test_unknown_or_unavailable_copy_is_404(): void
    {
        $url = '/api/v1/archives/'.self::MAP_SHA.'/download/jj-darkstars';

        $this->get('/api/v1/archives/'.str_repeat('0', 64).'/download/jj-darkstars')->assertStatus(404);
        $this->get('/api/v1/archives/'.self::MAP_SHA.'/download/no-such-mirror')->assertStatus(404);

        DB::table('mirror')->update(['healthy' => false]);
        $this->get($url)->assertStatus(404);
        DB::table('mirror')->update(['healthy' => true, 'enabled' => false]);
        $this->get($url)->assertStatus(404);
        DB::table('mirror')->update(['enabled' => true]);

        DB::table('archive_mirror')->where('archive_id', self::MAP_ARCHIVE)->delete();
        $this->get($url)->assertStatus(404);
        $this->archive('dddddddd-0000-4000-8000-000000000003', [
            'state' => 'removed', 'sha256' => str_repeat('2', 64), 'internal_name' => 'Removed Map 1.0', 'filename' => 'removed_map_1.0.sd7',
        ]);
        $this->get('/api/v1/archives/'.str_repeat('2', 64).'/download/jj-darkstars')->assertStatus(404);

        $this->assertSame([], $this->counted());
    }
}
