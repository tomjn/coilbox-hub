<?php

namespace Tests\Feature;

use App\Domain\Assets\UnitArt;
use App\Supabase\Local\Values;
use App\Support\HubCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\TestCase;

class UnitArtTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameCatalogue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useLocalCatalogue();
        config(['hub.pictures_store' => 'mariadb']);
        $this->fakeSupabaseRemainder();
        $this->seedCatalogue();
    }

    private function render(string $unit, string $variant = 'render:angled', array $over = []): void
    {
        $now = Values::stored('2026-10-01T10:00:00Z');
        DB::table('asset')->insert($over + [
            'id' => sprintf('cccccccc-0000-4000-8000-%012d', DB::table('asset')->count() + 1), 'game' => 'BA', 'unit_name' => $unit, 'variant' => $variant,
            'source_hash' => 'raw', 'hash' => hash('sha256', $unit.$variant), 'encode_profile' => 'webp', 'path' => 'units/BA/'.$unit.'.webp',
            'origin' => 'rendered', 'tier' => 'static', 'mime' => 'image/webp', 'bytes' => 40, 'width' => 256, 'height' => 256,
            'source_archive' => 'ba', 'seen_at' => $now, 'moderation' => 'approved', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    public function test_it_picks_an_approved_angled_render_with_its_unit_named(): void
    {
        $this->render('armcom');

        $art = UnitArt::pick('BA');

        $this->assertSame('https://tomjn.github.io/coilbox-assets/units/BA/armcom.webp', $art['url']);
        $this->assertSame(256, $art['width']);
        $this->assertSame('Arm Commander', $art['label']);
        $this->assertSame('Balanced Annihilation', $art['gameName']);
        $this->assertSame('/games/BA/units/armcom', $art['href']);
    }

    public function test_it_leaves_out_other_angles_pending_rows_and_missing_bytes(): void
    {
        $this->render('armcom', 'render:front');
        $this->render('armsolar', 'render:angled', ['moderation' => 'pending']);
        $this->render('corcom', 'render:angled', ['bytes_missing_at' => Values::stored('2026-10-02T10:00:00Z')]);

        $this->assertNull(UnitArt::pick('BA'));
    }

    public function test_a_retired_or_unknown_unit_keeps_its_render_but_is_not_named(): void
    {
        $this->render('armold');

        $art = UnitArt::pick('BA');

        $this->assertNotNull($art);
        $this->assertNull($art['label']);
        $this->assertNull($art['href']);
    }

    public function test_a_random_pick_finds_a_game_with_units(): void
    {
        $this->render('corcom');

        $this->assertSame('corcom', UnitArt::pick()['unit']);
    }

    public function test_the_pool_is_cached_until_the_pictures_change(): void
    {
        $this->assertNull(UnitArt::pick('BA'));
        $this->render('armcom');
        $this->assertNull(UnitArt::pick('BA'));

        HubCache::invalidate([HubCache::ASSETS]);

        $this->assertSame('armcom', UnitArt::pick('BA')['unit']);
    }

    public function test_the_component_draws_a_decorative_picture_and_a_caption_link(): void
    {
        $this->render('armcom');

        $html = Blade::render('<x-ui.unit-art game="BA" class="w-40" />');

        $this->assertMatchesRegularExpression('#<img src="https://tomjn\.github\.io/coilbox-assets/units/BA/armcom\.webp" alt=""#', $html);
        $this->assertStringContainsString('href="/games/BA/units/armcom"', $html);
        $this->assertStringContainsString('Arm Commander, Balanced Annihilation', $html);
    }

    public function test_the_component_draws_nothing_with_no_render(): void
    {
        $this->assertSame('', trim(Blade::render('<x-ui.unit-art game="BA" />')));
    }

    public function test_the_404_page_shows_a_render(): void
    {
        $this->render('armcom');

        $this->get('/no-such-page')->assertNotFound()->assertSee('data-unit-art', false)->assertSee('Arm Commander');
    }

    public function test_other_error_pages_show_no_render(): void
    {
        $this->render('armcom');
        config(['app.debug' => false]);
        Route::middleware('web')->get('/test-forbidden', fn () => abort(403));

        $this->get('/test-forbidden')->assertForbidden()->assertDontSee('data-unit-art', false);
    }
}
