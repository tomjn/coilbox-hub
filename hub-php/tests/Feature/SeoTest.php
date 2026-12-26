<?php

namespace Tests\Feature;

use App\Domain\Assets\StagedObjects;
use App\Domain\Games\Cached;
use App\Http\Middleware\NoRobots;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\SeedsGalleryRows;
use Tests\Concerns\SeedsGameUnitFacts;
use Tests\Concerns\SeedsMapRows;
use Tests\TestCase;

/** `/robots.txt`, `/sitemap.xml` and the link preview cards. */
class SeoTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGalleryRows;
    use SeedsGameUnitFacts;
    use SeedsMapRows;

    private const ITEM = '11111111-1111-4111-8111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
    }

    public function test_robots_names_the_sitemap_on_this_host(): void
    {
        $this->get('/robots.txt')
            ->assertOk()
            ->assertHeader('Content-Type', 'text/plain; charset=utf-8')
            ->assertSee('Sitemap: https://hub.test/sitemap.xml', false);
    }

    /** Whether a crawler that reads `robots.txt` as Google does may fetch the path. */
    private function disallowed(string $robots, string $path): bool
    {
        // Only the rules for every crawler, before the blocked crawlers' group.
        $everyone = explode("\n\n", $robots)[0];
        preg_match_all('/^Disallow: (.+)$/m', $everyone, $rules);
        foreach ($rules[1] as $rule) {
            $pattern = '#^'.str_replace('\*', '.*', preg_quote($rule, '#')).'#';
            if (preg_match($pattern, $path) === 1) {
                return true;
            }
        }

        return false;
    }

    public function test_robots_disallows_every_download_route_and_no_page(): void
    {
        $robots = $this->get('/robots.txt')->assertOk()->getContent();
        $downloads = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => in_array(NoRobots::class, $route->gatherMiddleware(), true))
            ->map(fn ($route) => preg_replace('/\{[^}]+\}/', 'x', '/'.$route->uri()))
            ->values()->all();
        $this->assertContains('/map/x/download/x', $downloads);
        $this->assertContains('/map/x/mirror', $downloads);
        $this->assertContains('/games/x/download/x', $downloads);
        $this->assertContains('/replays/data/x/x', $downloads);
        $this->assertContains('/api/v1/archives/x/download/x', $downloads);

        foreach ($downloads as $path) {
            $this->assertTrue($this->disallowed($robots, $path), "robots.txt lets crawlers fetch {$path}");
        }
        foreach (['/map/comet', '/map/comet/opengraph-image', '/games/BA', '/games/BA/units', '/engines', '/replays/data', '/replays/abc'] as $page) {
            $this->assertFalse($this->disallowed($robots, $page), "robots.txt keeps crawlers off {$page}");
        }
    }

    public function test_the_sitemap_lists_items_maps_and_games(): void
    {
        $this->galleryItem(['id' => self::ITEM, 'updated_at' => '2026-10-03 09:00:00.000000']);
        $this->seedMap('22222222-2222-4222-8222-222222222222', 'Seed', 'seed');
        $this->seedMap('33333333-3333-4333-8333-333333333333', 'Gone', 'gone', ['listed' => false]);
        $this->insertGame('BAR');
        $this->insertReleases('BAR', [['version' => '1.0'], ['version' => '2.0']]);
        $this->insertUnits('BAR', [['unit_name' => 'armcom']]);

        $response = $this->get('/sitemap.xml')->assertOk()->assertHeader('Content-Type', 'application/xml');
        $body = $response->getContent();
        $this->assertStringContainsString('<loc>https://hub.test/item/'.self::ITEM.'</loc>', $body);
        $this->assertStringContainsString('<lastmod>2026-10-03T09:00:00.000Z</lastmod>', $body);
        $this->assertStringContainsString('<loc>https://hub.test/map/seed</loc>', $body);
        $this->assertStringNotContainsString('/map/gone', $body);
        $this->assertStringContainsString('<loc>https://hub.test/games/BAR/changes</loc>', $body);
        $this->assertStringContainsString('<loc>https://hub.test/games/BAR/units/armcom</loc>', $body);
    }

    public function test_a_failed_read_is_an_error_rather_than_a_short_sitemap(): void
    {
        $this->withBrokenDatabase(fn () => $this->get('/sitemap.xml')->assertStatus(500));
    }

    public function test_an_unknown_item_gets_the_generic_card(): void
    {
        $response = $this->get('/item/nope/opengraph-image')
            ->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Cache-Control', 'public, s-maxage=3600, stale-while-revalidate=86400');
        $this->assertSame([1200, 630], array_slice(getimagesizefromstring($response->getContent()), 0, 2));
    }

    public function test_the_home_card_needs_no_database(): void
    {
        DB::enableQueryLog();

        $this->get('/opengraph-image')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_pages_link_their_card(): void
    {
        $this->get('/publish')->assertSee('<meta property="og:image" content="https://hub.test/opengraph-image">', false);
    }

    /** A small red PNG. */
    private function png(): string
    {
        $image = imagecreatetruecolor(64, 64);
        imagefill($image, 0, 0, 0xFF0000);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    public function test_a_map_card_drawn_without_its_minimap_is_not_kept(): void
    {
        $this->seedMap('22222222-2222-4222-8222-222222222222', 'Seed', 'seed');
        $this->seedMapLicence();
        $this->seedMapPicture('Seed');
        $down = true;
        Http::fake(function () use (&$down) {
            return $down ? throw new ConnectionException('The fetch failed.') : Http::response($this->png());
        });

        $without = $this->get('/map/seed/opengraph-image')->assertOk()->getContent();

        $down = false;
        $this->assertNotSame($without, $this->get('/map/seed/opengraph-image')->assertOk()->getContent());
    }

    public function test_a_game_card_drawn_without_its_logo_is_not_kept(): void
    {
        Storage::fake('staged');
        $logo = $this->png();
        StagedObjects::upload('games/BA/logo.png', $logo, 'image/png', false);
        $this->insertGame('BA', ['logo_path' => 'games/BA/logo.png', 'logo_hash' => hash('sha256', $logo), 'logo_staged_tier' => 'bucket']);
        // The page is cached, so only the logo read fails.
        $this->assertNotNull(Cached::gamePage('BA'));

        $this->failQueriesOn('game');
        $without = $this->get('/games/BA/opengraph-image')->assertOk()->getContent();

        $this->failQueriesOn(null);
        $this->assertNotSame($without, $this->get('/games/BA/opengraph-image')->assertOk()->getContent());
    }

    public function test_a_map_card_whose_minimap_fetch_got_a_server_error_is_not_kept(): void
    {
        $this->seedMap('22222222-2222-4222-8222-222222222222', 'Seed', 'seed');
        $this->seedMapLicence();
        $this->seedMapPicture('Seed');
        $status = 503;
        Http::fake(function () use (&$status) {
            return Http::response($status === 200 ? $this->png() : '', $status);
        });

        $without = $this->get('/map/seed/opengraph-image')->assertOk()->getContent();

        $status = 200;
        $this->assertNotSame($without, $this->get('/map/seed/opengraph-image')->assertOk()->getContent());
    }

    public function test_a_game_card_whose_logo_fetch_got_a_server_error_is_not_kept(): void
    {
        $this->insertGame('BA', ['logo_path' => 'games/BA/logo.png', 'logo_hash' => 'h']);
        $status = 503;
        Http::fake(function () use (&$status) {
            return Http::response($status === 200 ? $this->png() : '', $status, ['Content-Type' => 'image/png']);
        });

        $without = $this->get('/games/BA/opengraph-image')->assertOk()->getContent();

        $status = 200;
        $this->assertNotSame($without, $this->get('/games/BA/opengraph-image')->assertOk()->getContent());
    }

    public function test_a_map_card_whose_minimap_does_not_exist_is_kept(): void
    {
        $this->seedMap('22222222-2222-4222-8222-222222222222', 'Seed', 'seed');
        $this->seedMapLicence();
        $this->seedMapPicture('Seed');
        $status = 404;
        Http::fake(function () use (&$status) {
            return Http::response($status === 200 ? $this->png() : '', $status);
        });

        $without = $this->get('/map/seed/opengraph-image')->assertOk()->getContent();

        $status = 200;
        $this->assertSame($without, $this->get('/map/seed/opengraph-image')->assertOk()->getContent());
    }
}
