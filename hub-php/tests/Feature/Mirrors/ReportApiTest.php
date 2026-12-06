<?php

namespace Tests\Feature\Mirrors;

use App\Domain\Mirrors\B64;
use App\Support\HubCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Unit\Mirrors\MirrorFixtures;

/** `POST /api/v1/mirrors/report`, against the hub's database and a faked mirror. */
class ReportApiTest extends TestCase
{
    use MirrorFixtures;
    use RefreshDatabase;

    private const ARCHIVE = 'dddddddd-0000-4000-8000-000000000001';

    /** The first hash both fixture reports hold. */
    private const HELD = '58648994035e7d2b82ee74b1aa5a66e772655bddf03156fc4ee439a1b8872ef2';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.mirrors.secret_key' => self::fixtureKeys()['hub_secret_key'],
            'hub.mirrors.next_secret_key' => '',
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function mirror(array $overrides = []): void
    {
        DB::table('mirror')->insert($overrides + [
            'id' => 'jj-darkstars',
            'name' => 'jj.darkstars.co.uk',
            'base_url' => 'https://mirror.test',
            'public_key' => self::fixtureKeys()['mirror_public_key'],
            'enabled' => true,
            'healthy' => true,
            'created_at' => '2026-11-17 12:00:00.000000',
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function archive(array $overrides = []): void
    {
        $filename = $overrides['filename'] ?? 'Test Map (v1.2) é.sd7';
        DB::table('archive')->insert($overrides + [
            'id' => self::ARCHIVE, 'sha256' => self::HELD, 'filename' => $filename, 'filename_lower' => mb_strtolower($filename),
            'kind' => 'map', 'internal_name' => 'Test Map 1.2', 'version' => '', 'shortname' => null, 'author' => null,
            'description' => null, 'size' => 43, 'uploader' => null, 'state' => 'uploading', 'game_id' => null,
            'upload_mirror_id' => 'jj-darkstars', 'reserved_until' => '2099-01-01 00:00:00.000000', 'listed_at' => null,
            'created_at' => '2026-11-18 09:00:00.000000', 'updated_at' => '2026-11-18 09:00:00.000000',
        ]);
    }

    private function send(string $fixture = 'report-upload.json'): TestResponse
    {
        return $this->call('POST', '/api/v1/mirrors/report', [], [], [], ['CONTENT_TYPE' => 'application/json'], self::fixture($fixture));
    }

    public function test_fixture_report_is_recorded_checked_and_answered_200(): void
    {
        $this->mirror(['healthy' => false]);
        $this->archive();
        Http::fake([
            'https://mirror.test/engines/' => Http::response('', 200),
            'https://mirror.test/maps/*' => Http::response('', 200, ['Content-Length' => '43']),
        ]);

        $response = $this->send();

        $response->assertOk()->assertExactJson(['ok' => true]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        Http::assertSent(fn (Request $r) => $r->method() === 'HEAD'
            && $r->url() === 'https://mirror.test/maps/Test%20Map%20%28v1.2%29%20%C3%A9.sd7');
        $this->assertSame('listed', DB::table('archive')->where('id', self::ARCHIVE)->value('state'));
        $this->assertSame(1, DB::table('archive_mirror')->where('archive_id', self::ARCHIVE)->where('mirror_id', 'jj-darkstars')->count());
        $mirror = DB::table('mirror')->where('id', 'jj-darkstars')->first();
        $this->assertSame(1794787260, (int) $mirror->last_report_sent_at);
        $this->assertTrue((bool) $mirror->healthy);
    }

    public function test_a_fixture_report_with_replace_track_marks_the_mirror_able_to_replace_tracks(): void
    {
        $this->mirror();
        Http::fake([
            'https://mirror.test/engines/' => Http::response('', 200),
            'https://mirror.test/listing.json' => Http::response('{}', 200),
        ]);

        $this->send('report-sync.json')->assertOk();

        $mirror = DB::table('mirror')->where('id', 'jj-darkstars')->first();
        $this->assertTrue((bool) $mirror->takes_tracks);
        $this->assertTrue((bool) $mirror->replaces_tracks);
    }

    public function test_a_report_with_engine_in_kinds_and_no_engines_folder_marks_the_mirror_unhealthy(): void
    {
        $this->assertContains('engine', json_decode(B64::decode(json_decode(self::fixture('report-sync.json'), true)['payload']), true)['kinds']);
        $this->mirror();
        Http::fake([
            'https://mirror.test/engines/' => Http::response('', 404),
            'https://mirror.test/listing.json' => Http::response('{}', 200),
        ]);

        $this->send('report-sync.json')->assertOk();

        $this->assertFalse((bool) DB::table('mirror')->where('id', 'jj-darkstars')->value('healthy'));
    }

    /**
     * Whether a map page and a game page, cached under their loaders' tags
     * before the report, are still served after it. The mirror starts
     * healthy unless `$healthy` says otherwise, and holds a listed archive the
     * hub has not yet recorded a copy of when `$newCopy` is true.
     */
    private function cachedPagesSurvive(bool $newCopy, bool $healthy): bool
    {
        $this->mirror(['healthy' => $healthy]);
        if ($newCopy) {
            $this->archive(['state' => 'listed', 'reserved_until' => null, 'listed_at' => '2026-11-18 10:00:00.000000']);
        }
        Http::fake([
            'https://mirror.test/engines/' => Http::response('', 200),
            'https://mirror.test/maps/*' => Http::response('', 200, ['Content-Length' => '43']),
            'https://mirror.test/listing.json' => Http::response('{}', 200),
        ]);
        HubCache::remember('maps:test', [HubCache::MAPS], 60, fn () => 'before');
        HubCache::remember('games:test', [HubCache::GAMES, HubCache::DOWNLOADS], 60, fn () => 'before');
        HubCache::remember('games:unit:test', [HubCache::GAMES, HubCache::ASSETS, HubCache::unit('BA', 'armcom')], 60, fn () => 'before');

        $this->send('report-sync.json')->assertOk();

        $maps = HubCache::remember('maps:test', [HubCache::MAPS], 60, fn () => 'after');
        $games = HubCache::remember('games:test', [HubCache::GAMES, HubCache::DOWNLOADS], 60, fn () => 'after');
        $this->assertSame($maps, $games);
        // A unit page lists no downloads, so no report drops it.
        $this->assertSame('before', HubCache::remember('games:unit:test', [HubCache::GAMES, HubCache::ASSETS, HubCache::unit('BA', 'armcom')], 60, fn () => 'after'));

        return $maps === 'before';
    }

    public function test_a_report_that_changed_a_download_list_drops_cached_map_and_game_pages(): void
    {
        $this->assertFalse($this->cachedPagesSurvive(newCopy: true, healthy: true));
    }

    public function test_a_health_change_drops_cached_map_and_game_pages(): void
    {
        $this->assertFalse($this->cachedPagesSurvive(newCopy: false, healthy: false));
    }

    public function test_a_report_that_changed_nothing_keeps_cached_pages(): void
    {
        $this->assertTrue($this->cachedPagesSurvive(newCopy: false, healthy: true));
    }

    public function test_a_failed_catalogue_refresh_does_not_fail_the_report(): void
    {
        $this->mirror();
        DB::table('catalogue_state')->delete();
        Http::fake([
            'https://mirror.test/engines/' => Http::response('', 200),
            'https://mirror.test/listing.json' => Http::response('{}', 200),
        ]);

        $this->send('report-sync.json')->assertOk()->assertExactJson(['ok' => true]);

        $this->assertNotNull(DB::table('mirror')->where('id', 'jj-darkstars')->value('last_report_at'));
    }

    public function test_disabled_or_unknown_mirror_is_403_and_nothing_recorded(): void
    {
        $this->mirror(['enabled' => false]);
        $this->archive();

        $this->send()->assertStatus(403)->assertExactJson(['error' => 'unknown_mirror']);
        DB::table('archive')->delete();
        DB::table('mirror')->delete();
        $this->send()->assertStatus(403)->assertExactJson(['error' => 'unknown_mirror']);

        $this->assertSame(0, DB::table('archive_mirror')->count());
    }

    public function test_wrong_key_is_403_and_nothing_recorded(): void
    {
        $this->mirror(['public_key' => self::fixtureKeys()['other_mirror_public_key']]);
        $this->archive();

        $this->send()->assertStatus(403)->assertExactJson(['error' => 'bad_signature']);

        $this->assertNull(DB::table('mirror')->value('last_report_at'));
        $this->assertSame('uploading', DB::table('archive')->where('id', self::ARCHIVE)->value('state'));
    }

    public function test_a_malformed_body_is_400_before_any_lookup(): void
    {
        Http::fake();

        $this->call('POST', '/api/v1/mirrors/report', [], [], [], [], 'nonsense')
            ->assertStatus(400)->assertExactJson(['error' => 'bad_request']);

        Http::assertNothingSent();
    }

    public function test_stale_report_is_409(): void
    {
        $this->mirror();
        DB::table('mirror')->update(['last_report_sent_at' => 1794787261]);
        Http::fake();

        $this->send()->assertStatus(409)->assertExactJson(['error' => 'stale']);

        $this->assertNull(DB::table('mirror')->value('last_report_at'));
        $this->assertNull(DB::table('mirror')->value('last_check_at'));
        Http::assertNothingSent();
    }

    public function test_the_database_failing_is_503(): void
    {
        $this->withBrokenDatabase(fn () => $this->send()->assertStatus(503));
    }
}
