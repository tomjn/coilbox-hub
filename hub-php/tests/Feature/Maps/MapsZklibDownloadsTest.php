<?php

namespace Tests\Feature\Maps;

use App\Domain\Games\Download;
use App\Domain\Maps\Lookup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** `maps:zklib-downloads`: the ZK Library's copy of each map becomes its first download source. */
class MapsZklibDownloadsTest extends TestCase
{
    use RefreshDatabase;

    private const COMET = 'aaaaaaaa-0000-4000-8000-000000000001';

    private const DELTA = 'aaaaaaaa-0000-4000-8000-000000000002';

    private const COMET_HASH = '1111111111111111111111111111111111111111111111111111111111111111';

    private const DELTA_HASH = '2222222222222222222222222222222222222222222222222222222222222222';

    private const COMET_URL = 'https://cdn.zklib.nk0.dev/maps/Comet/comet.sd7';

    protected function setUp(): void
    {
        parent::setUp();
        $this->map(self::COMET, 'Comet', 'comet.sd7', self::COMET_HASH);
        $this->map(self::DELTA, 'Delta', 'delta.sd7', self::DELTA_HASH);
        DB::table('map_download_source')->insert([
            ['map_id' => self::COMET, 'kind' => 'url', 'value' => 'https://cdn.zk.smkt.ca/maps/Comet/comet.sd7', 'filename' => 'comet.sd7', 'sort_order' => 0],
            ['map_id' => self::COMET, 'kind' => 'url', 'value' => 'https://zero-k.info/content/maps/comet.sd7', 'filename' => 'comet.sd7', 'sort_order' => 1],
            ['map_id' => self::DELTA, 'kind' => 'url', 'value' => 'https://zero-k.info/content/maps/delta.sd7', 'filename' => 'delta.sd7', 'sort_order' => 0],
        ]);
    }

    private function map(string $id, string $name, string $filename, string $hash): void
    {
        DB::table('map')->insert([
            'id' => $id, 'map_name' => $name, 'slug' => strtolower($name), 'archive_filename' => $filename, 'width_elmos' => 6144,
            'height_elmos' => 6144, 'world_height_min' => -10.0, 'world_height_max' => 300.0, 'appearance' => '{}', 'curated_tags' => '[]',
            'source_hash' => $hash, 'source_archive' => $name, 'catalog_version' => 1, 'facts_digest' => 'd',
            'seen_at' => '2026-10-01 10:00:00.000000', 'created_at' => '2026-10-01 10:00:00.000000',
            'updated_at' => '2026-10-01 10:00:00.000000',
        ]);
    }

    /**
     * @param  list<array<string, mixed>>  $files
     * @return array<string, mixed>
     */
    private static function page(array $files, ?string $next): array
    {
        $maps = array_map(fn (array $file, int $i) => ['mapId' => $i + 1, 'name' => $file['name'], 'files' => [$file]], $files, array_keys($files));

        return ['maps' => $maps, 'pagination' => ['limit' => 40, 'offset' => 0, 'hasMore' => $next !== null, 'next' => $next]];
    }

    /** @return array<string, mixed> */
    private static function file(string $name, string $url, ?string $sha256): array
    {
        return ['name' => $name, 'upstreamUrls' => [], 'zklibUrl' => $url, 'sizeBytes' => 10, 'sha256' => $sha256, 'archivedAt' => null, 'downloadUrl' => $url];
    }

    /** Comet on the first page, then an unknown map and another build of Delta on the second. */
    private function fakeTwoPages(): void
    {
        Http::fake(fn (Request $request) => match ($request->url()) {
            'https://api.zklib.nk0.dev/v1/maps/downloads?source=mirror' => Http::response(
                self::page([self::file('comet.sd7', self::COMET_URL, self::COMET_HASH)], '/v1/maps/downloads?source=mirror&beforeId=1'),
            ),
            'https://api.zklib.nk0.dev/v1/maps/downloads?source=mirror&beforeId=1' => Http::response(self::page([
                self::file('other.sd7', 'https://cdn.zklib.nk0.dev/maps/Other/other.sd7', str_repeat('3', 64)),
                self::file('Delta.sd7', 'https://cdn.zklib.nk0.dev/maps/Delta/delta.sd7', str_repeat('4', 64)),
                self::file('nohash.sd7', 'https://cdn.zklib.nk0.dev/maps/NoHash/nohash.sd7', null),
            ], null)),
            default => Http::response('', 404),
        });
    }

    /** @return list<array{value: string, sha256: ?string, sort_order: int}> */
    private function sources(string $mapId): array
    {
        return DB::table('map_download_source')->where('map_id', $mapId)->orderBy('sort_order')
            ->get(['value', 'sha256', 'sort_order'])->map(fn ($row) => ['value' => $row->value, 'sha256' => $row->sha256, 'sort_order' => (int) $row->sort_order])->all();
    }

    public function test_a_dry_run_counts_and_writes_nothing(): void
    {
        $this->fakeTwoPages();
        $before = $this->sources(self::COMET);

        $this->artisan('maps:zklib-downloads', ['--dry-run' => true])
            ->expectsOutput('Read 3 ZK Library files.')
            ->expectsOutput('Delta: the ZK Library has another build of Delta.sd7')
            ->expectsOutput('Would add 1 ZK Library sources.')
            ->expectsOutput('1 ZK Library files are another build of a hub map, so were left out.')
            ->expectsOutput('1 ZK Library files match no hub map.')
            ->expectsOutput('1 hub maps with a zero-k.info source have no ZK Library copy.')
            ->expectsOutput('Dry run: nothing was written.')
            ->assertExitCode(0);

        $this->assertSame($before, $this->sources(self::COMET));
        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.zklib.nk0.dev/v1/maps/downloads?source=mirror&beforeId=1');
    }

    public function test_the_copy_goes_first_with_its_hash_and_a_second_run_adds_nothing(): void
    {
        $this->fakeTwoPages();
        $this->artisan('maps:zklib-downloads')->expectsOutput('Added 1 ZK Library sources.')->assertExitCode(0);

        $this->assertSame([
            ['value' => self::COMET_URL, 'sha256' => self::COMET_HASH, 'sort_order' => 0],
            ['value' => 'https://cdn.zk.smkt.ca/maps/Comet/comet.sd7', 'sha256' => null, 'sort_order' => 1],
            ['value' => 'https://zero-k.info/content/maps/comet.sd7', 'sha256' => null, 'sort_order' => 2],
        ], $this->sources(self::COMET));
        // The other build of Delta is left alone.
        $this->assertCount(1, $this->sources(self::DELTA));

        $this->artisan('maps:zklib-downloads')
            ->expectsOutput('Added 0 ZK Library sources.')
            ->expectsOutput('1 maps already list their ZK Library copy.')
            ->assertExitCode(0);
        $this->assertCount(3, $this->sources(self::COMET));
    }

    public function test_the_lookup_hands_the_hash_to_coilbox(): void
    {
        $this->fakeTwoPages();
        $this->artisan('maps:zklib-downloads')->assertExitCode(0);

        $downloads = Lookup::held(['Comet'])[0]['facts']['downloads'];
        // In jsonb's key order, as the hub's mirror copies are.
        $this->assertSame(['kind' => 'url', 'value' => self::COMET_URL, 'sha256' => self::COMET_HASH, 'filename' => 'comet.sd7'], $downloads[0]);
        $this->assertArrayNotHasKey('sha256', $downloads[1]);
        $this->assertSame(self::COMET_HASH, Download::readDownloads($downloads)[0]['sha256']);
    }

    public function test_a_listed_copy_with_no_hash_gets_one(): void
    {
        DB::table('map_download_source')->insert(['map_id' => self::COMET, 'kind' => 'url', 'value' => self::COMET_URL, 'filename' => 'comet.sd7', 'sort_order' => 2]);
        $this->fakeTwoPages();

        $this->artisan('maps:zklib-downloads')
            ->expectsOutput('Added 0 ZK Library sources.')
            ->expectsOutput('Added a hash to 1 ZK Library sources already listed.')
            ->assertExitCode(0);

        $this->assertSame(['value' => self::COMET_URL, 'sha256' => self::COMET_HASH, 'sort_order' => 2], $this->sources(self::COMET)[2]);
    }

    public function test_a_map_with_no_room_is_skipped(): void
    {
        $rows = [];
        for ($i = 2; $i < Download::MAX_DOWNLOADS; $i++) {
            $rows[] = ['map_id' => self::COMET, 'kind' => 'url', 'value' => "https://maps.example.test/{$i}/comet.sd7", 'filename' => 'comet.sd7', 'sort_order' => $i];
        }
        DB::table('map_download_source')->insert($rows);
        $this->fakeTwoPages();

        $this->artisan('maps:zklib-downloads')
            ->expectsOutput('Comet: already has '.Download::MAX_DOWNLOADS.' download sources')
            ->expectsOutput('Added 0 ZK Library sources.')
            ->expectsOutput('1 maps have no room for another source.')
            ->assertExitCode(0);
        $this->assertCount(Download::MAX_DOWNLOADS, $this->sources(self::COMET));
    }

    public function test_a_failed_page_writes_nothing(): void
    {
        Http::fake([
            'api.zklib.nk0.dev/*' => Http::sequence()
                ->push(self::page([self::file('comet.sd7', self::COMET_URL, self::COMET_HASH)], '/v1/maps/downloads?source=mirror&beforeId=1'))
                ->push(['error' => 'down'], 503),
        ]);
        $before = $this->sources(self::COMET);

        $this->artisan('maps:zklib-downloads')
            ->expectsOutput('The ZK Library answered 503 for /v1/maps/downloads?source=mirror&beforeId=1')
            ->assertExitCode(1);
        $this->assertSame($before, $this->sources(self::COMET));
    }
}
