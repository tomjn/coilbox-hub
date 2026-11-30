<?php

namespace Tests\Feature\Games;

use App\Domain\Games\Cached;
use App\Domain\Games\CardArt;
use App\Supabase\Local\Values;
use App\Support\HubCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\TestCase;

/** Unit renders used as artwork on the games listing and a game's page. */
class GameArtworkTest extends TestCase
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
            'source_hash' => 'raw', 'hash' => hash('sha256', $unit.$variant), 'encode_profile' => 'webp', 'path' => 'units/BA/'.$unit.'-'.str_replace(':', '-', $variant).'.webp',
            'origin' => 'rendered', 'tier' => 'static', 'mime' => 'image/webp', 'bytes' => 40, 'width' => 256, 'height' => 256,
            'source_archive' => 'ba', 'seen_at' => $now, 'moderation' => 'approved', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function url(string $unit, string $variant = 'render-angled'): string
    {
        return 'https://tomjn.github.io/coilbox-assets/units/BA/'.$unit.'-'.$variant.'.webp';
    }

    public function test_a_card_with_no_art_shows_start_unit_renders_first(): void
    {
        $this->render('armsolar');
        $this->render('corcom');
        $this->render('armcom');

        $art = CardArt::forGames(Cached::gamesListing()['games'], Cached::gameSides(['BA']))['BA'];

        // Both start units before the other render, and no more than a card shows.
        $this->assertSame([$this->url('armcom'), $this->url('corcom'), $this->url('armsolar')], array_column($art, 'url'));
        $this->assertSame('Arm Commander', $art[0]['label']);
        $this->assertCount(CardArt::SHOWN, $art);
    }

    public function test_the_listing_draws_the_renders_on_the_card(): void
    {
        $this->render('armcom');

        $this->get('/games')->assertOk()
            ->assertSee('data-card-renders', false)
            ->assertSee('src="'.$this->url('armcom').'"', false);
    }

    public function test_only_angled_renders_of_the_unit_itself_are_used(): void
    {
        $this->render('armcom', 'render:front');
        $this->render('corcom', 'buildpic');

        $this->assertSame([], CardArt::forGames(Cached::gamesListing()['games'], Cached::gameSides(['BA'])));
        $this->get('/games')->assertOk()->assertDontSee('data-card-renders', false);
    }

    public function test_a_card_with_its_own_art_keeps_it(): void
    {
        $this->render('armcom');
        DB::table('game')->where('shortname', 'BA')->update(['card_path' => 'games/BA/card.webp', 'card_hash' => 'abc', 'card_staged_tier' => null]);
        HubCache::invalidate([HubCache::GAMES]);

        $this->assertSame([], CardArt::forGames(Cached::gamesListing()['games'], Cached::gameSides(['BA'])));
    }

    public function test_renders_are_read_once_and_kept_until_the_pictures_change(): void
    {
        $this->assertSame([], Cached::angledRenders(['BA' => ['armcom']]));
        $this->render('armcom');
        $this->assertSame([], Cached::angledRenders(['BA' => ['armcom']]));

        HubCache::invalidate([HubCache::ASSETS]);

        $this->assertSame($this->url('armcom'), Cached::angledRenders(['BA' => ['armcom']])['BA']['armcom']['url']);
    }
}
