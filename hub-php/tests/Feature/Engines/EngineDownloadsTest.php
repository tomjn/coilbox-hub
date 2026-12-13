<?php

namespace Tests\Feature\Engines;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\SeedsMapRows;
use Tests\Feature\Moderation\ModerationTestCase;
use Tests\Unit\Mirrors\MirrorFixtures;

/** Engine downloads are counted per build, from the engine page and from Coilbox. */
class EngineDownloadsTest extends ModerationTestCase
{
    use MirrorFixtures;
    use RefreshDatabase;
    use SeedsMapRows;

    private const PAGE = '/engines/2026.09.03/arm64-macos';

    private const FILE = 'recoil_2026.09.03_arm64-macos.7z';

    private string $id;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
        foreach (['one' => 'https://one.test', 'two' => 'https://two.test'] as $mirror => $base) {
            DB::table('mirror')->insert([
                'id' => $mirror, 'name' => $mirror, 'base_url' => $base,
                'public_key' => self::fixtureKeys()['mirror_public_key'], 'enabled' => true, 'healthy' => true,
                'takes_engines' => true, 'created_at' => '2026-11-17 12:00:00.000000',
            ]);
        }
        $this->id = $this->engine(str_repeat('a', 64), 'listed');
    }

    private function engine(string $sha256, string $state): string
    {
        $id = (string) Str::uuid();
        DB::table('archive')->insert([
            'id' => $id, 'kind' => 'engine', 'internal_name' => 'recoil', 'version' => '2026.09.03', 'platform' => 'arm64-macos',
            'filename' => self::FILE, 'filename_lower' => self::FILE, 'sha256' => $sha256,
            'size' => 43, 'uploader' => self::MODERATOR, 'state' => $state, 'description' => 'Test build.',
            'listed_at' => '2026-11-18 10:00:00.000000', 'created_at' => '2026-11-18 10:00:00.000000', 'updated_at' => '2026-11-18 10:00:00.000000',
        ]);
        foreach (['one', 'two'] as $mirror) {
            DB::table('archive_mirror')->insert(['archive_id' => $id, 'mirror_id' => $mirror, 'first_seen_at' => '2026-11-18 10:00:00.000000', 'last_seen_at' => '2026-11-18 10:00:00.000000']);
        }

        return $id;
    }

    /** @return list<array{0: string, 1: string, 2: int}> kind, target id and count per counted row */
    private function counted(): array
    {
        return DB::table('download_day')->get()->map(fn ($row) => [$row->kind, $row->target_id, (int) $row->count])->all();
    }

    public function test_a_download_button_redirects_to_its_mirror_and_counts_the_build_once_a_day(): void
    {
        $this->get(self::PAGE.'/download/1')->assertRedirect('https://two.test/engines/'.self::FILE);
        $this->get(self::PAGE.'/download/0')->assertRedirect('https://one.test/engines/'.self::FILE);

        $this->assertSame([['engine', $this->id, 1]], $this->counted());
    }

    public function test_a_download_past_the_end_or_of_no_listed_build_is_not_found_and_not_counted(): void
    {
        $this->get(self::PAGE.'/download/2')->assertNotFound()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->get('/engines/2026.09.04/arm64-macos/download/0')->assertNotFound();
        DB::table('archive')->update(['state' => 'removed']);
        $this->get(self::PAGE.'/download/0')->assertNotFound();

        $this->assertSame([], $this->counted());
    }

    public function test_the_download_asks_crawlers_not_to_index_and_a_crawler_is_not_counted(): void
    {
        $this->withHeader('User-Agent', 'GPTBot/1.2')->get(self::PAGE.'/download/0')
            ->assertRedirect('https://one.test/engines/'.self::FILE)->assertHeader('X-Robots-Tag', 'noindex, nofollow');

        $this->assertSame([], $this->counted());
        $this->get('/robots.txt')->assertSee('Disallow: /engines/*/download/');
    }

    public function test_the_redirect_happens_when_counting_fails(): void
    {
        $this->failQueriesOn('download_seen');

        $this->get(self::PAGE.'/download/0')->assertRedirect('https://one.test/engines/'.self::FILE);
        $this->assertSame([], $this->counted());
    }

    public function test_the_page_links_through_the_counter_and_shows_the_count(): void
    {
        $this->get(self::PAGE)->assertOk()
            ->assertSee(self::PAGE.'/download/0', false)
            ->assertSee(self::PAGE.'/download/1', false)
            ->assertDontSee('href="https://one.test', false)
            ->assertSee('rel="nofollow"', false)
            ->assertDontSee('Downloads</dt>', false);

        $this->get(self::PAGE.'/download/0');

        $this->get(self::PAGE)->assertOk()->assertSee('Downloads</dt>', false)->assertSee('1, 1 in the last 30 days');
    }

    public function test_coilbox_reports_a_download_by_the_builds_hash(): void
    {
        $this->postJson('/api/v1/engines/downloaded', ['sha256' => str_repeat('a', 64)])
            ->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');

        $this->assertSame([['engine', $this->id, 1]], $this->counted());
    }

    public function test_a_report_for_a_build_that_is_not_listed_is_a_404(): void
    {
        $this->engine(str_repeat('b', 64), 'removed');

        foreach ([str_repeat('b', 64), str_repeat('c', 64)] as $sha256) {
            $this->postJson('/api/v1/engines/downloaded', ['sha256' => $sha256])
                ->assertNotFound()->assertExactJson(['error' => 'No such engine.'])->assertHeader('Access-Control-Allow-Origin', '*');
        }
        $this->assertSame([], $this->counted());
    }

    public function test_a_report_without_a_usable_hash_is_a_400(): void
    {
        $this->call('POST', '/api/v1/engines/downloaded', [], [], [], ['CONTENT_TYPE' => 'application/json'], 'not json')
            ->assertStatus(400)->assertExactJson(['error' => 'The request body must be JSON.']);
        foreach ([[], ['sha256' => ''], ['sha256' => 5], ['sha256' => str_repeat('A', 64)], ['sha256' => str_repeat('a', 63)]] as $body) {
            $this->postJson('/api/v1/engines/downloaded', $body)
                ->assertStatus(400)->assertExactJson(['error' => '"sha256" must be the build\'s SHA-256, 64 lowercase hex characters.']);
        }
    }

    public function test_the_report_answers_a_preflight(): void
    {
        $this->call('OPTIONS', '/api/v1/engines/downloaded')->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
    }
}
