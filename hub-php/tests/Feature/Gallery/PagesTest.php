<?php

namespace Tests\Feature\Gallery;

use App\Domain\Assets\AuthDiscovery;
use App\Domain\Container\Container;
use App\Domain\Gallery\ApiItems;
use App\Domain\Gallery\Listings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGalleryRows;
use Tests\Concerns\SeedsMapRows;
use Tests\TestCase;

/** The gallery's public pages. */
class PagesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGalleryRows;
    use SeedsMapRows;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array', 'app.url' => 'https://hub.test']);
    }

    public function test_the_landing_page_renders_with_no_items(): void
    {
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
            ->assertSee('coilbox-hub-map-by-slug');
    }

    /** The page's `GET /api/v1/auth` example says its digests are the real ones (#948). */
    public function test_the_developers_page_shows_the_digests_the_hub_serves(): void
    {
        $this->get('/developers')->assertOk()
            ->assertSee(AuthDiscovery::digest('asset-vocabulary.json'))
            ->assertSee(AuthDiscovery::digest('map-catalog.json'));
    }

    public function test_the_gallery_with_an_unknown_kind_still_renders(): void
    {
        $this->get('/gallery?kind=nope')->assertOk();
    }

    public function test_two_kinds_list_the_items_of_either_kind(): void
    {
        $this->galleryItem(['title' => 'A preset to find', 'kind' => 'preset']);
        $this->galleryItem(['title' => 'A blueprint to find', 'kind' => 'blueprint']);
        $this->galleryItem(['title' => 'A scenario to skip', 'kind' => 'scenario']);

        $this->get('/gallery?kind=preset&kind=blueprint')->assertOk()
            ->assertSee('A preset to find')
            ->assertSee('A blueprint to find')
            ->assertDontSee('A scenario to skip');
    }

    public function test_the_feed_with_an_unknown_kind_is_a_400_naming_the_kinds(): void
    {
        DB::enableQueryLog();

        $response = $this->get('/feed.xml?kind=nope');

        $response->assertStatus(400);
        $this->assertStringContainsString('text/plain', $response->headers->get('Content-Type'));
        foreach (Container::GALLERY_KINDS as $kind) {
            $this->assertStringContainsString($kind, $response->getContent());
        }
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_a_profile_address_naming_nobody_is_a_404_after_one_name_lookup(): void
    {
        DB::enableQueryLog();

        $this->get('/profile/not-a-name')->assertNotFound()->assertSee('Error 404');
        // The hub's 404 page reads the games for its unit render, so only the people lookups are counted.
        $lookups = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql) => preg_match('/from\s+[`"]?profile[`"]?(\s|$)/i', $sql) === 1);
        $this->assertCount(1, $lookups);
    }

    public function test_an_item_page_is_a_404_when_there_is_no_such_item(): void
    {
        $this->get('/item/11111111-1111-4111-8111-111111111111')->assertNotFound();
    }

    public function test_a_missing_item_shows_the_hub_404_page_with_no_withdrawn_link_for_a_stranger(): void
    {
        $this->get('/item/11111111-1111-4111-8111-111111111111')
            ->assertNotFound()
            ->assertSee('Error 404')
            ->assertDontSee('/withdrawn', false);
    }

    public function test_a_missing_item_points_a_signed_in_visitor_at_its_withdrawn_page(): void
    {
        $this->withSession(['nav' => ['id' => 'user-1', 'name' => 'Test reviewer', 'moderation' => 'none']])
            ->get('/item/11111111-1111-4111-8111-111111111111')
            ->assertNotFound()
            ->assertSee('Error 404')
            ->assertSee('href="/item/11111111-1111-4111-8111-111111111111/withdrawn"', false);
    }

    public function test_the_home_page_says_when_signing_in_failed_or_an_account_was_deleted(): void
    {
        $this->get('/?error=sign_in_failed&provider=github')->assertOk()->assertSee('Signing in with GitHub did not work.');
        $this->get('/?error=sign_in_failed&provider=nope')->assertOk()->assertSee('Signing in did not work.');
        $this->get('/?error=no_code')->assertOk()->assertSee('Signing in was not finished.');
        $this->get('/?deleted=1')->assertOk()->assertSee('Your account has been deleted.');
        $this->get('/')->assertOk()->assertDontSee('role="alert"', false)->assertDontSee('role="status"', false);
    }

    public function test_an_item_page_read_that_failed_is_not_kept(): void
    {
        $id = $this->galleryItem(['title' => 'Kept item']);

        $this->failQueriesOn('item');
        $this->get('/item/'.$id)->assertStatus(500);

        $this->failQueriesOn(null);
        $this->get('/item/'.$id)->assertOk()->assertSee('Kept item');
    }

    public function test_a_gallery_read_that_failed_is_not_kept(): void
    {
        $this->galleryItem(['title' => 'Kept item']);

        $this->failQueriesOn('item');
        $this->get('/gallery')->assertOk()->assertSee('The gallery could not be read just now')->assertDontSee('Kept item');

        $this->failQueriesOn(null);
        $this->get('/gallery')->assertOk()->assertDontSee('could not be read')->assertSee('Kept item');
    }

    public function test_a_landing_page_read_that_failed_is_not_kept(): void
    {
        $this->galleryItem(['title' => 'Kept item', 'featured_at' => '2026-11-02 10:00:00.000000']);

        $this->failQueriesOn('item');
        $this->get('/')->assertOk()->assertDontSee('Kept item');

        $this->failQueriesOn(null);
        $this->get('/')->assertOk()->assertSee('Kept item');
        $this->assertCount(1, Listings::featured()['cards']);
        $this->assertCount(1, Listings::newest()['cards']);
    }

    public function test_cards_drawn_without_their_pictures_are_not_kept(): void
    {
        $this->galleryItem(['map_name' => 'Seed Map']);
        $this->galleryMapPicture('Seed Map');

        $this->failQueriesOn('asset');
        $this->get('/gallery')->assertOk()->assertSee('An item')->assertDontSee('maps/seed-map.webp');

        $this->failQueriesOn(null);
        $this->get('/gallery')->assertOk()->assertSee('maps/seed-map.webp');
    }

    public function test_filter_chips_read_that_failed_are_not_kept(): void
    {
        $this->galleryItem();

        $this->failQueriesOn('item');
        $this->assertSame([], Listings::facets()['kinds']);

        $this->failQueriesOn(null);
        $this->assertSame(['preset'], Listings::facets()['kinds']);
    }

    public function test_an_unknown_item_is_still_kept_as_not_found(): void
    {
        $id = '11111111-1111-4111-8111-111111111111';
        $this->get('/item/'.$id)->assertNotFound();

        $this->galleryItem(['id' => $id]);
        $this->get('/item/'.$id)->assertNotFound();
    }
}
