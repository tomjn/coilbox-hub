<?php

namespace Tests\Feature\Games;

use App\Domain\Games\Cached;
use App\Support\HubCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\Concerns\SeedsMapRows;
use Tests\TestCase;

/** The games listing, a game's page and its units grid, over the game tables. */
class GamePagesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameCatalogue;
    use SeedsMapRows;

    /**
     * Balanced Annihilation with one release, a side, the lobby's random slot,
     * a rapid download, forty units and one community item.
     *
     * @param  array<string, mixed>  $over
     */
    private function seedBa(array $over = []): void
    {
        DB::table('game')->insert($this->gameRow(self::GAME, 'BA', $over + [
            'display_name' => 'Balanced Annihilation', 'description' => 'A **classic** game.',
            'links' => json_encode([['label' => 'Home', 'url' => 'https://ba.test/']]),
        ]));
        DB::table('game_version')->insert(['id' => 1, 'game_id' => self::GAME, 'version' => '1.2', 'first_seen_at' => '2026-01-01 00:00:00.000000', 'last_seen_at' => '2026-01-01 00:00:00.000000', 'reported_in_full' => false]);
        DB::table('game_faction')->insert([
            ['id' => 1, 'game_id' => self::GAME, 'key' => 'arm', 'name' => 'ARM', 'logo_path' => null, 'logo_hash' => null],
            ['id' => 2, 'game_id' => self::GAME, 'key' => 'random', 'name' => 'Random', 'logo_path' => null, 'logo_hash' => null],
        ]);
        DB::table('game_download_source')->insert(['id' => 1, 'game_id' => self::GAME, 'kind' => 'rapid', 'value' => 'ba:stable', 'asset' => null, 'filename' => null, 'sort_order' => 0]);
        DB::table('game_unit')->insert(array_map(fn (int $n) => $this->unitRow($n, self::GAME, sprintf('armu%02d', $n), ['faction_key' => 'arm']), range(1, 40)));
        $this->seedItem('33333333-3333-4333-8333-000000000001', 'BA');
    }

    public function test_the_listing_draws_featured_then_the_rest(): void
    {
        DB::table('game')->insert([
            $this->gameRow('00000000-0000-4000-8000-000000000001', 'BA'),
            $this->gameRow('00000000-0000-4000-8000-000000000002', 'ZK', ['display_name' => 'Zero-K', 'description' => 'ZK', 'featured_at' => '2026-01-01 00:00:00.000000']),
            $this->gameRow('00000000-0000-4000-8000-000000000003', 'BA-Rush', ['base_game' => 'BA']),
        ]);
        DB::table('game_faction')->insert([
            ['id' => 1, 'game_id' => '00000000-0000-4000-8000-000000000001', 'key' => 'arm', 'name' => 'ARM', 'logo_path' => null, 'logo_hash' => null],
            ['id' => 2, 'game_id' => '00000000-0000-4000-8000-000000000002', 'key' => 'zk', 'name' => 'ZK', 'logo_path' => null, 'logo_hash' => null],
        ]);
        DB::table('game_unit')->insert(array_map(fn (int $n) => $this->unitRow($n, '00000000-0000-4000-8000-000000000001', 'armu'.$n), [1, 2, 3]));

        $this->get('/games')->assertOk()
            ->assertSeeInOrder(['Featured', 'Zero-K', 'All games', 'BA'])
            ->assertSee('<span class="font-medium text-neutral-100">1</span> faction', false)
            ->assertDontSee('BA-Rush');
    }

    public function test_the_listing_says_so_when_the_catalog_cannot_be_read(): void
    {
        $this->withBrokenDatabase(fn () => $this->get('/games'))->assertOk()->assertSee('The catalog could not be read just now.');
    }

    public function test_a_game_page_draws_its_row(): void
    {
        $this->seedBa();

        $this->get('/games/BA')->assertOk()
            ->assertSee('<title>Balanced Annihilation - Coilbox Hub</title>', false)
            ->assertSee('A <strong>classic</strong> game.', false)
            ->assertSee('Game version 1.2')
            ->assertSee('Install with rapid')
            ->assertSee('ba:stable')
            ->assertSee('href="/games/BA/units?faction=arm"', false)
            ->assertDontSee('>Random<', false)
            ->assertSee('1 faction, 40 units')
            ->assertSee('1 community item')
            ->assertSee('https://ba.test/')
            // One release cannot be compared with anything.
            ->assertDontSee('Release changes');
    }

    public function test_an_owner_address_is_labelled_with_its_host(): void
    {
        $this->seedBa();
        DB::table('game_download_source')->delete();
        DB::table('game_download_source')->insert(['id' => 2, 'game_id' => self::GAME, 'kind' => 'url', 'value' => 'https://owner.test/ba.sdz', 'asset' => null, 'filename' => 'ba.sdz', 'sort_order' => 0]);

        $this->get('/games/BA')->assertOk()->assertSee('Download ba.sdz from owner.test');
    }

    public function test_a_game_page_shows_its_download_count(): void
    {
        $this->seedBa();
        DB::table('download_day')->insert([
            ['kind' => 'game', 'target_id' => self::GAME, 'day' => now()->toDateString(), 'count' => 87],
            ['kind' => 'game', 'target_id' => self::GAME, 'day' => now()->subDays(40)->toDateString(), 'count' => 1117],
        ]);
        $this->get('/games/BA')->assertOk()->assertSeeInOrder(['data-testid="download-count"', '1,204', 'downloads, 87 in the last 30 days'], false);
    }

    public function test_the_game_page_is_cached_under_the_v4_key_with_its_id(): void
    {
        $this->seedBa();
        Cached::gamePage('BA');

        $tags = [HubCache::GAMES, HubCache::DOWNLOADS];
        $held = HubCache::remember('games:page:v4:BA', $tags, HubCache::WEEKS, fn () => 'not cached');
        $this->assertSame(self::GAME, $held['id']);
        // A games write still reaches the entry, and so does a mirror change to its downloads.
        HubCache::invalidate([HubCache::GAMES]);
        $this->assertSame('reloaded', HubCache::remember('games:page:v4:BA', $tags, HubCache::WEEKS, fn () => 'reloaded'));
        HubCache::invalidate([HubCache::DOWNLOADS]);
        $this->assertSame('again', HubCache::remember('games:page:v4:BA', $tags, HubCache::WEEKS, fn () => 'again'));
    }

    public function test_a_game_with_no_downloads_shows_no_downloads_line(): void
    {
        $this->seedBa();
        $this->get('/games/BA')->assertOk()->assertDontSee('data-testid="download-count"', false);
    }

    public function test_a_failed_count_read_leaves_the_game_page_standing(): void
    {
        $this->seedBa();
        DB::table('download_day')->insert(['kind' => 'game', 'target_id' => self::GAME, 'day' => now()->toDateString(), 'count' => 87]);
        // The page's game is cached, so only the count read meets the broken database.
        Cached::gamePage('BA');
        $this->withBrokenDatabase(fn () => $this->get('/games/BA')->assertOk()->assertSee('Balanced Annihilation')->assertDontSee('data-testid="download-count"', false));
    }

    public function test_an_unknown_game_is_not_found_at_every_level(): void
    {
        $this->get('/games/nope')->assertNotFound();
        $this->get('/games/nope/units')->assertNotFound();
    }

    public function test_the_units_grid_draws_cells_and_keeps_the_filters_in_its_links(): void
    {
        $this->seedBa(['start_units' => '["armu01"]']);
        DB::table('game_unit')->where('unit_name', 'armu01')->update(['full_name' => 'Commander']);

        $this->get('/games/BA/units?q=com&retired=1')->assertOk()
            ->assertSee('<title>Balanced Annihilation units - Coilbox Hub</title>', false)
            ->assertSee('href="/games/BA/units/armu01"', false)
            ->assertSee('Commander')
            ->assertSee('value="com"', false);
    }

    public function test_a_unit_card_encodes_the_unit_name_in_its_link(): void
    {
        $html = Blade::render('<x-games.unit-card game="BA" :unit="$unit" :picture="$picture" />', [
            'unit' => ['unit_name' => 'arm#1%', 'full_name' => 'Arm'],
            'picture' => ['from' => 'asset', 'url' => '/p.png'],
        ]);

        $this->assertStringContainsString('href="/games/BA/units/arm%231%25"', $html);
    }

    public function test_a_list_in_the_units_address_is_treated_as_missing(): void
    {
        $this->seedBa();

        foreach (['q', 'faction', 'retired', 'page'] as $name) {
            $this->get('/games/BA/units?'.$name.'[0][]=x')->assertOk()->assertSee('href="/games/BA/units/armu01"', false);
        }
    }

    public function test_a_game_page_read_that_failed_is_not_kept(): void
    {
        $this->seedBa();

        $this->failQueriesOn('game');
        $this->get('/games/BA')->assertStatus(500);

        $this->failQueriesOn(null);
        $this->get('/games/BA')->assertOk()->assertSee('Balanced Annihilation');
    }

    public function test_a_listing_read_that_failed_is_not_kept(): void
    {
        $this->seedBa();

        $this->failQueriesOn('game');
        $this->get('/games')->assertOk()->assertSee('The catalog could not be read just now.');

        $this->failQueriesOn(null);
        $this->get('/games')->assertOk()->assertSee('Balanced Annihilation');
    }

    public function test_a_unit_grid_read_that_failed_is_not_kept(): void
    {
        $this->seedBa();
        $this->get('/games/BA')->assertOk();

        $this->failQueriesOn('game_unit');
        $this->get('/games/BA/units')->assertOk()->assertSee('The catalogue could not be read just now.');

        $this->failQueriesOn(null);
        $this->get('/games/BA/units')->assertOk()->assertSee('href="/games/BA/units/armu01"', false);
    }

    public function test_an_unknown_game_is_still_kept_as_not_found(): void
    {
        $this->get('/games/BA')->assertNotFound();
        $this->seedBa();

        $this->get('/games/BA')->assertNotFound();
    }
}
