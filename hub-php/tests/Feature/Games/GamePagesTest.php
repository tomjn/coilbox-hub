<?php

namespace Tests\Feature\Games;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The games listing, a game's page and its units grid, against a faked Supabase. */
class GamePagesTest extends TestCase
{
    use RefreshDatabase;

    private const GAME = [
        'shortname' => 'BA', 'display_name' => 'Balanced Annihilation', 'description' => 'A **classic** game.',
        'links' => [['label' => 'Home', 'url' => 'https://ba.test/']], 'conquest_factions' => null,
        'owner_user_id' => null, 'hidden_at' => null, 'base_game' => null,
        'logo_path' => null, 'logo_hash' => null, 'logo_staged_tier' => null,
        'banner_path' => null, 'banner_hash' => null, 'banner_staged_tier' => null,
        'card_path' => null, 'card_hash' => null, 'card_staged_tier' => null,
        'game_download_source' => [['kind' => 'rapid', 'value' => 'ba:stable', 'asset' => null, 'filename' => null, 'sort_order' => 0]],
        'game_faction' => [['key' => 'arm', 'name' => 'ARM', 'logo_path' => null], ['key' => 'random', 'name' => 'Random', 'logo_path' => null]],
        'game_version' => [['version' => '1.2', 'last_seen_at' => '2026-01-01']],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['hub.supabase.url' => 'https://sb.test', 'hub.supabase.publishable_key' => 'pk', 'cache.default' => 'array']);
    }

    /** Answers each table with rows, and everything else with an empty list. */
    private function fakeTables(array $tables): void
    {
        Http::fake(function (Request $request) use ($tables) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            foreach ($tables as $key => $rows) {
                // `table` or `table?text the query must contain`.
                [$table, $needle] = array_pad(explode('?', $key, 2), 2, '');
                if ($path === '/rest/v1/'.$table && str_contains(urldecode((string) parse_url($request->url(), PHP_URL_QUERY)), $needle)) {
                    return Http::response($rows, 200, ['Content-Range' => '0-0/'.count($rows)]);
                }
            }

            return Http::response([], 200, ['Content-Range' => '*/0']);
        });
    }

    public function test_the_listing_draws_featured_then_the_rest(): void
    {
        $this->fakeTables(['game_browse' => [
            ['shortname' => 'BA', 'display_name' => null, 'description' => null, 'featured_at' => null, 'downloads' => [], 'faction_count' => 1, 'unit_count' => 3, 'item_count' => 0, 'base_game' => null],
            ['shortname' => 'ZK', 'display_name' => 'Zero-K', 'description' => 'ZK', 'featured_at' => '2026-01-01', 'downloads' => [], 'faction_count' => 1, 'unit_count' => 1, 'item_count' => 0, 'base_game' => null],
            ['shortname' => 'BA-Rush', 'display_name' => null, 'description' => null, 'featured_at' => null, 'downloads' => [], 'faction_count' => 0, 'unit_count' => 0, 'item_count' => 0, 'base_game' => 'BA'],
        ]]);

        $this->get('/games')->assertOk()
            ->assertSeeInOrder(['Featured', 'Zero-K', 'All games', 'BA'])
            ->assertSee('<span class="font-medium text-neutral-100">1</span> faction', false)
            ->assertDontSee('BA-Rush');
    }

    public function test_the_listing_says_so_when_the_catalog_cannot_be_read(): void
    {
        Http::fake(['https://sb.test/*' => Http::response(['message' => 'down'], 500)]);

        $this->get('/games')->assertOk()->assertSee('The catalog could not be read just now.');
    }

    public function test_a_game_page_draws_its_row(): void
    {
        $this->fakeTables([
            'game' => [self::GAME],
            'game_browse?select=faction_count' => [['faction_count' => 1, 'unit_count' => 40, 'item_count' => 1]],
        ]);

        $this->get('/games/BA')->assertOk()
            ->assertSee('<title>Balanced Annihilation - Coilbox Hub</title>', false)
            ->assertSee('A <strong>classic</strong> game.', false)
            ->assertSee('Game version 1.2')
            ->assertSee('Install with rapid:')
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
        $this->fakeTables([
            'game' => [['game_download_source' => [['kind' => 'url', 'value' => 'https://owner.test/ba.sdz', 'asset' => null, 'filename' => 'ba.sdz', 'sort_order' => 0]]] + self::GAME],
            'game_browse?select=faction_count' => [['faction_count' => 1, 'unit_count' => 40, 'item_count' => 1]],
        ]);

        $this->get('/games/BA')->assertOk()->assertSee('Download ba.sdz from owner.test');
    }

    public function test_a_game_page_shows_its_download_count(): void
    {
        $this->fakeTables([
            'game' => [['id' => 'bbbbbbbb-0000-0000-0000-000000000001'] + self::GAME],
            'game_browse?select=faction_count' => [['faction_count' => 1, 'unit_count' => 40, 'item_count' => 1]],
        ]);
        DB::table('download_day')->insert([
            ['kind' => 'game', 'target_id' => 'bbbbbbbb-0000-0000-0000-000000000001', 'day' => now()->toDateString(), 'count' => 87],
            ['kind' => 'game', 'target_id' => 'bbbbbbbb-0000-0000-0000-000000000001', 'day' => now()->subDays(40)->toDateString(), 'count' => 1117],
        ]);
        $this->get('/games/BA')->assertOk()->assertSee('>Downloads</dt>', false)->assertSee('1,204, 87 in the last 30 days');
    }

    public function test_the_game_page_is_cached_under_the_v4_key_with_its_id(): void
    {
        $this->fakeTables([
            'game' => [['id' => 'game-ba'] + self::GAME],
            'game_browse?select=faction_count' => [['faction_count' => 1, 'unit_count' => 40, 'item_count' => 1]],
        ]);
        \App\Domain\Games\Cached::gamePage('BA');

        $tags = [\App\Support\HubCache::GAMES, \App\Support\HubCache::DOWNLOADS];
        $held = \App\Support\HubCache::remember('games:page:v4:BA', $tags, \App\Support\HubCache::WEEKS, fn () => 'not cached');
        $this->assertSame('game-ba', $held['id']);
        // A games write still reaches the entry, and so does a mirror change to its downloads.
        \App\Support\HubCache::invalidate([\App\Support\HubCache::GAMES]);
        $this->assertSame('reloaded', \App\Support\HubCache::remember('games:page:v4:BA', $tags, \App\Support\HubCache::WEEKS, fn () => 'reloaded'));
        \App\Support\HubCache::invalidate([\App\Support\HubCache::DOWNLOADS]);
        $this->assertSame('again', \App\Support\HubCache::remember('games:page:v4:BA', $tags, \App\Support\HubCache::WEEKS, fn () => 'again'));
    }

    public function test_a_game_with_no_downloads_shows_no_downloads_line(): void
    {
        $this->fakeTables([
            'game' => [['id' => 'game-ba'] + self::GAME],
            'game_browse?select=faction_count' => [['faction_count' => 1, 'unit_count' => 40, 'item_count' => 1]],
        ]);
        $this->get('/games/BA')->assertOk()->assertDontSee('Downloads</dt>', false);
    }

    public function test_a_failed_count_read_leaves_the_game_page_standing(): void
    {
        $this->fakeTables([
            'game' => [['id' => 'game-ba'] + self::GAME],
            'game_browse?select=faction_count' => [['faction_count' => 1, 'unit_count' => 40, 'item_count' => 1]],
        ]);
        $this->withBrokenDatabase(fn () => $this->get('/games/BA')->assertOk()->assertSee('Balanced Annihilation')->assertDontSee('Downloads</dt>', false));
    }

    public function test_an_unknown_game_is_not_found_at_every_level(): void
    {
        $this->fakeTables([]);

        $this->get('/games/nope')->assertNotFound();
        $this->get('/games/nope/units')->assertNotFound();
    }

    public function test_the_units_grid_draws_cells_and_keeps_the_filters_in_its_links(): void
    {
        $this->fakeTables([
            'game' => [self::GAME],
            'game_browse?select=faction_count' => [['faction_count' => 1, 'unit_count' => 2, 'item_count' => 0]],
            'game_unit' => [['unit_name' => 'armcom', 'full_name' => 'Commander', 'faction_key' => 'arm', 'game' => ['shortname' => 'BA']]],
        ]);

        $this->get('/games/BA/units?q=com&retired=1')->assertOk()
            ->assertSee('<title>Balanced Annihilation units - Coilbox Hub</title>', false)
            ->assertSee('href="/games/BA/units/armcom"', false)
            ->assertSee('Commander')
            ->assertSee('value="com"', false);
    }
}
