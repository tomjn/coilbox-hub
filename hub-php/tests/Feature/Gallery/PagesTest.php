<?php

namespace Tests\Feature\Gallery;

use App\Domain\Container\Container;
use App\Domain\Gallery\ApiItems;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The gallery's public pages, with PostgREST faked. */
class PagesTest extends TestCase
{
    // The gallery reads widget listings from the database (#710).
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'cache.default' => 'array',
            'hub.supabase.url' => 'https://sb.test',
            'hub.supabase.publishable_key' => 'pk',
            'app.url' => 'https://hub.test',
        ]);
    }

    /** Every read answers with no rows. */
    private function fakeEmpty(): void
    {
        Http::fake(['https://sb.test/*' => Http::response([], 200, ['Content-Range' => '*/0'])]);
    }

    /** @return list<string> */
    private function itemUrls(): array
    {
        return Http::recorded(fn (Request $request) => str_contains($request->url(), '/rest/v1/item?'))
            ->map(fn ($pair) => urldecode($pair[0]->url()))->values()->all();
    }

    public function test_the_landing_page_renders_with_no_items(): void
    {
        $this->fakeEmpty();

        $this->get('/')->assertOk();
    }

    public function test_the_developers_page_documents_every_items_parameter(): void
    {
        $response = $this->get('/developers')->assertOk();

        foreach (ApiItems::FILTER_KEYS as $name) {
            // The parameter's own row, because a short name such as q appears all over the page.
            $response->assertSee('<dt class="font-mono text-neutral-100">'.$name.' <span', false);
        }
        $response->assertSee('widgets=1');
    }

    public function test_the_developers_page_documents_the_map_by_slug_route(): void
    {
        $this->get('/developers')->assertOk()
            ->assertSee('id="map-by-slug"', false)
            ->assertSee('GET /api/v1/maps/by-slug/[slug]')
            ->assertSee('coilbox-hub-map-by-slug')
            ->assertSee('Set SUPABASE_SERVICE_ROLE_KEY.');
    }

    public function test_the_gallery_with_an_unknown_kind_still_renders(): void
    {
        $this->fakeEmpty();

        $this->get('/gallery?kind=nope')->assertOk();
    }

    public function test_two_kinds_reach_postgrest_as_one_in_filter(): void
    {
        $this->fakeEmpty();

        $this->get('/gallery?kind=preset&kind=blueprint')->assertOk();

        $matching = array_filter($this->itemUrls(), fn ($url) => str_contains($url, 'kind=in.(preset,blueprint)'));
        $this->assertNotEmpty($matching, 'No item read carried kind=in.(preset,blueprint). Saw: '.implode(' | ', $this->itemUrls()));
    }

    public function test_the_feed_with_an_unknown_kind_is_a_400_naming_the_kinds(): void
    {
        Http::fake();

        $response = $this->get('/feed.xml?kind=nope');

        $response->assertStatus(400);
        $this->assertStringContainsString('text/plain', $response->headers->get('Content-Type'));
        foreach (Container::GALLERY_KINDS as $kind) {
            $this->assertStringContainsString($kind, $response->getContent());
        }
        Http::assertNothingSent();
    }

    public function test_a_profile_address_naming_nobody_is_a_404_after_one_name_lookup(): void
    {
        Http::fake();

        $this->get('/profile/not-a-name')->assertNotFound()->assertSee('Error 404');
        // The hub's 404 page reads the games for its unit render, so only the people lookups are counted.
        $urls = Http::recorded()->map(fn ($pair) => $pair[0]->url())->reject(fn (string $url) => str_contains($url, '/rest/v1/game_browse?'))->values()->all();
        $this->assertCount(1, $urls);
        $this->assertStringContainsString('/rest/v1/profile?', $urls[0]);
    }

    public function test_an_item_page_is_a_404_when_postgrest_returns_nothing(): void
    {
        $this->fakeEmpty();

        $this->get('/item/11111111-1111-4111-8111-111111111111')->assertNotFound();
    }

    public function test_a_missing_item_shows_the_hub_404_page_with_no_withdrawn_link_for_a_stranger(): void
    {
        $this->fakeEmpty();

        $this->get('/item/11111111-1111-4111-8111-111111111111')
            ->assertNotFound()
            ->assertSee('Error 404')
            ->assertDontSee('/withdrawn', false);
    }

    public function test_a_missing_item_points_a_signed_in_visitor_at_its_withdrawn_page(): void
    {
        $this->fakeEmpty();

        $this->withSession(['nav' => ['id' => 'user-1', 'name' => 'Test reviewer', 'moderation' => 'none']])
            ->get('/item/11111111-1111-4111-8111-111111111111')
            ->assertNotFound()
            ->assertSee('Error 404')
            ->assertSee('href="/item/11111111-1111-4111-8111-111111111111/withdrawn"', false);
    }

    public function test_the_home_page_says_when_signing_in_failed_or_an_account_was_deleted(): void
    {
        $this->fakeEmpty();

        $this->get('/?error=sign_in_failed&provider=github')->assertOk()->assertSee('Signing in with GitHub did not work.');
        $this->get('/?error=sign_in_failed&provider=nope')->assertOk()->assertSee('Signing in did not work.');
        $this->get('/?error=no_code')->assertOk()->assertSee('Signing in was not finished.');
        $this->get('/?deleted=1')->assertOk()->assertSee('Your account has been deleted.');
        $this->get('/')->assertOk()->assertDontSee('role="alert"', false)->assertDontSee('role="status"', false);
    }
}
