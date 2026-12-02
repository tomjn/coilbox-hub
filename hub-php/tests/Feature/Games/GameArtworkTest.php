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

    public function test_the_games_api_sends_the_same_renders_as_the_listing(): void
    {
        $this->render('armsolar');
        $this->render('corcom');
        $this->render('armcom');

        $games = $this->getJson('/api/v1/games')->assertOk()->json('games');

        // Every game carries the field, so a client can tell an older hub from a game with nothing to show.
        foreach ($games as $game) {
            $this->assertArrayHasKey('card_renders', $game);
        }
        $ba = collect($games)->firstWhere('shortname', 'BA');
        $this->assertSame(CardArt::forGames(Cached::gamesListing()['games'], Cached::gameSides(['BA']))['BA'], $ba['card_renders']);
        $this->assertSame(['url' => $this->url('armcom'), 'width' => 256, 'height' => 256, 'label' => 'Arm Commander'], $ba['card_renders'][0]);
    }

    public function test_the_games_api_sends_no_renders_for_a_game_with_its_own_card(): void
    {
        $this->render('armcom');
        DB::table('game')->where('shortname', 'BA')->update(['card_path' => 'games/BA/card.webp', 'card_hash' => str_repeat('a', 64)]);
        HubCache::invalidate([HubCache::GAMES]);

        $ba = collect($this->getJson('/api/v1/games')->assertOk()->json('games'))->firstWhere('shortname', 'BA');
        $this->assertNotNull($ba['card']);
        $this->assertSame([], $ba['card_renders']);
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

    public function test_a_game_page_with_no_banner_shows_its_renders_there(): void
    {
        $this->render('armcom');
        $this->render('corcom');

        $this->get('/games/BA')->assertOk()
            ->assertSee('data-banner-renders', false)
            ->assertSee('src="'.$this->url('corcom').'"', false);
    }

    public function test_a_game_page_with_no_renders_draws_no_banner_row(): void
    {
        $this->get('/games/BA')->assertOk()->assertDontSee('data-banner-renders', false);
    }

    public function test_each_side_shows_its_start_unit_render(): void
    {
        $this->render('armcom');

        $this->get('/games/BA')->assertOk()
            ->assertSeeInOrder(['href="/games/BA/units?faction=arm"', 'Arm', 'src="'.$this->url('armcom').'"', 'href="/games/BA/units?faction=core"'], false);
    }

    public function test_the_replay_tables_link_known_units_with_their_buildpics(): void
    {
        $this->render('armsolar', 'buildpic');
        DB::table('replay_game_total')->insert(['game' => 'Balanced Annihilation', 'game_version' => '2.0', 'replays' => 1, 'figures' => json_encode([
            'lengths' => ['600' => [1]],
            'from' => ['orders' => [1]],
            'orders' => ['armsolar' => [9, 1], 'corcom' => [2, 1], 'nosuchunit' => [1, 1]],
        ])]);

        $response = $this->get('/games/BA')->assertOk();

        $response->assertSeeInOrder(['href="/games/BA/units/armsolar"', 'src="'.$this->url('armsolar', 'buildpic').'"', 'Solar Collector'], false)
            ->assertSee('href="/games/BA/units/corcom"', false);
        // A unit the catalogue does not hold has no page to go to.
        $response->assertSee('nosuchunit')->assertDontSee('/games/BA/units/nosuchunit', false);
    }

    public function test_a_failed_render_read_is_not_kept(): void
    {
        $this->render('armcom');

        $this->assertSame([], $this->withBrokenDatabase(fn () => Cached::angledRenders(['BA' => ['armcom']])));

        $this->assertSame($this->url('armcom'), Cached::angledRenders(['BA' => ['armcom']])['BA']['armcom']['url']);
    }

    public function test_the_replay_tables_show_no_picture_for_a_unit_with_only_a_render(): void
    {
        $this->render('armsolar');
        DB::table('replay_game_total')->insert(['game' => 'Balanced Annihilation', 'game_version' => '2.0', 'replays' => 1, 'figures' => json_encode([
            'lengths' => ['600' => [1]],
            'from' => ['orders' => [1]],
            'orders' => ['armsolar' => [9, 1]],
        ])]);

        $this->get('/games/BA')->assertOk()
            ->assertSee('href="/games/BA/units/armsolar"', false)
            ->assertDontSee('class="size-7 shrink-0 rounded bg-black object-cover"', false);
    }

    public function test_the_replay_tables_link_a_catalogue_unit_with_no_full_name(): void
    {
        DB::table('game_unit')->insert(['id' => 99, 'unit_name' => 'armnoname', 'full_name' => null] + (array) DB::table('game_unit')->where('unit_name', 'armsolar')->first());
        DB::table('replay_game_total')->insert(['game' => 'Balanced Annihilation', 'game_version' => '2.0', 'replays' => 1, 'figures' => json_encode([
            'lengths' => ['600' => [1]],
            'from' => ['orders' => [1]],
            'orders' => ['armnoname' => [9, 1]],
        ])]);

        $this->get('/games/BA')->assertOk()->assertSee('href="/games/BA/units/armnoname"', false);
    }

    public function test_a_failed_unit_name_read_is_not_kept(): void
    {
        $this->assertSame([], $this->withBrokenDatabase(fn () => Cached::unitNameLabels('BA')));

        $this->assertSame('armcom', Cached::unitNameLabels('BA')['armcom']['name']);
    }

    public function test_a_failed_unit_roles_read_is_not_kept(): void
    {
        $this->assertSame([], $this->withBrokenDatabase(fn () => Cached::unitRoles('BA')));

        $this->assertSame('builder', Cached::unitRoles('BA')['armcom']);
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
