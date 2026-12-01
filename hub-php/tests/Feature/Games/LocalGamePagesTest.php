<?php

namespace Tests\Feature\Games;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\TestCase;

/**
 * The game, unit, release and compare pages, the games API and the sitemap
 * with the catalogue in MariaDB (#597). No request reaches Supabase for a
 * catalogue table.
 */
class LocalGamePagesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameCatalogue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useLocalCatalogue();
        $this->seedCatalogue();
        $this->fakeSupabaseRemainder([
            'https://sb.test/rest/v1/asset*' => fn (Request $request) => Http::response(
                str_contains(urldecode($request->url()), 'variant=eq.logo')
                    ? [['faction_key' => 'arm', 'path' => 'factions/arm.webp']]
                    : [],
            ),
        ]);
        // Maps, items and the rest of the site the sitemap and layout read.
        Http::fake(['https://sb.test/*' => Http::response([])]);
    }

    protected function tearDown(): void
    {
        Http::assertNotSent(fn (Request $request) => preg_match('#/rest/v1/game[a-z_]*(\?|$)#', $request->url()) === 1);
        parent::tearDown();
    }

    public function test_the_game_page_reads_mariadb_and_draws_the_live_side_logo(): void
    {
        $this->get('/games/BA')->assertOk()
            ->assertSee('Balanced Annihilation')
            ->assertSee('factions/arm.webp');
    }

    public function test_a_hidden_game_is_not_found(): void
    {
        $this->get('/games/HID')->assertNotFound();
    }

    public function test_the_listing_and_the_units_grid(): void
    {
        $this->get('/games')->assertOk()->assertSee('Balanced Annihilation');
        $this->get('/games/BA/units')->assertOk()->assertSee('Arm Commander')->assertDontSee('Old Thing');
        $this->get('/games/BA/units?q=solar')->assertOk()->assertSee('Solar Collector')->assertDontSee('Core Commander');
    }

    public function test_the_units_grid_says_how_many_units_it_holds_and_marks_retired_ones(): void
    {
        $this->get('/games/BA/units')->assertOk()
            ->assertSee('3 units')
            ->assertDontSee('>Retired<', false)
            ->assertDontSee('Clear search');

        $this->get('/games/BA/units?q=solar')->assertOk()
            ->assertSee('1 unit')
            ->assertSee('matching &ldquo;solar&rdquo;', false)
            ->assertSee('Clear search');

        $this->get('/games/BA/units?retired=1')->assertOk()
            ->assertSee('Old Thing')
            ->assertSee('>Retired<', false);
    }

    public function test_a_page_past_the_end_links_to_the_first_page_of_the_same_search(): void
    {
        $this->get('/games/BA/units?faction=arm&q=com&retired=1&page=9')->assertOk()
            ->assertSee('That page is past the last unit.')
            ->assertSee('href="/games/BA/units?q=com&amp;retired=1&amp;faction=arm">Go to the first page', false);
    }

    public function test_a_search_with_no_match_names_what_was_searched_for(): void
    {
        $this->get('/games/BA/units?faction=arm&q=zzz')->assertOk()
            ->assertSee('No unit matches &ldquo;zzz&rdquo;.', false)
            ->assertSee('href="/games/BA/units?faction=arm">Clear the search', false);
    }

    public function test_the_units_grid_pages_with_previous_and_next_links(): void
    {
        DB::table('game_unit')->insert(array_map(fn (int $n) => [
            'id' => 100 + $n, 'game_id' => self::GAME, 'unit_name' => sprintf('armzz%02d', $n), 'full_name' => null, 'faction_key' => 'arm',
            'build_options' => '[]', 'stats' => '{}', 'facts_digest' => 'x', 'source_version' => '2.0', 'removed_at' => null,
            'last_seen_at' => now(), 'created_at' => now(), 'updated_at' => now(), 'snippet' => null, 'morph_targets' => '[]',
        ], range(1, 50)));
        // The grid leaves out units nothing builds, so the commander builds
        // these and no longer the solar collector.
        DB::table('game_unit')->where('unit_name', 'armcom')->update(['build_options' => json_encode(array_map(fn (int $n) => sprintf('armzz%02d', $n), range(1, 50)))]);

        $this->get('/games/BA/units')->assertOk()
            ->assertSee('1 to 48 of 52 units')
            ->assertSee('href="/games/BA/units?page=2" rel="next"', false)
            ->assertDontSee('rel="prev"', false);

        $this->get('/games/BA/units?page=2')->assertOk()
            ->assertSee('49 to 52 of 52 units')
            ->assertSee('href="/games/BA/units" rel="prev"', false)
            ->assertDontSee('rel="next"', false);
    }

    public function test_the_unit_page_header_links_to_its_comparisons(): void
    {
        $this->get('/games/BA/units/armcom')->assertOk()
            ->assertSee('href="#unit-compare"', false)
            ->assertSee('href="#unit-versions"', false)
            ->assertSee('id="unit-versions"', false);

        // A game with one release has nothing to choose between, so no
        // releases list and no link to it.
        DB::table('game_version')->where('version', '2.0')->delete();
        Cache::flush();
        $this->get('/games/BA/units/armcom')->assertOk()
            ->assertSee('href="#unit-compare"', false)
            ->assertDontSee('href="#unit-versions"', false)
            ->assertDontSee('id="unit-versions"', false);
    }

    public function test_a_release_comparison_says_how_far_a_number_moved_and_offers_the_swap(): void
    {
        $this->get('/games/BA/units/armcom/compare?left=1.0&right=2.0')->assertOk()
            ->assertSee('Arm Commander: 1.0 vs 2.0')
            ->assertSee('+500')
            ->assertSee('href="/games/BA/units/armcom/compare?left=2.0&right=1.0"', false)
            // Health and metal cost both differ, so there is nothing to hide.
            ->assertDontSee('id="compare-differences"', false);
    }

    public function test_a_unit_comparison_offers_to_hide_the_stats_that_match(): void
    {
        $this->get('/games/BA/units/armcom/compare?with=armsolar')->assertOk()
            ->assertDontSee('id="compare-differences"', false);

        DB::table('game_unit')->where('unit_name', 'armsolar')->update(['stats' => '{"health":340,"metalCost":0}']);
        DB::table('game_unit_revision')->insert(['id' => 9, 'unit_id' => 2, 'version' => '2.0', 'full_name' => 'Solar Collector', 'faction_key' => 'arm', 'build_options' => '[]', 'stats' => '{"health":340,"metalCost":0}', 'facts_digest' => 'x', 'recorded_at' => now(), 'morph_targets' => '[]']);
        Cache::flush();

        $this->get('/games/BA/units/armcom/compare?with=armsolar')->assertOk()
            ->assertSee('Only show the stat that differs')
            ->assertSee('-2,660')
            ->assertSee('data-same', false);
    }

    public function test_unit_release_and_compare_pages(): void
    {
        $this->get('/games/BA/units/armcom')->assertOk()->assertSee('Arm Commander')->assertSee('3,000');
        $this->get('/games/BA/units/armcom@1.0')->assertOk()->assertSee('2,500');
        $this->get('/games/BA/units/armcom/compare?left=1.0&right=2.0')->assertOk()->assertSee('2,500')->assertSee('3,000');
        $this->get('/games/BA/units/armcom/compare?with=corcom')->assertOk()->assertSee('Core Commander');
        $this->get('/games/BA/units/secret')->assertNotFound();
    }

    public function test_the_tree_and_changes_pages(): void
    {
        $this->get('/games/BA/tree')->assertOk()->assertSee('Solar Collector');
        $this->get('/games/BA/changes?from=1.0&to=2.0')->assertOk();
    }

    public function test_the_games_api_lists_releases_and_downloads(): void
    {
        $this->getJson('/api/v1/games')->assertOk()
            ->assertJsonPath('games.0.shortname', 'BA')
            ->assertJsonPath('games.0.downloads', [['kind' => 'rapid', 'value' => 'ba:stable']])
            ->assertJsonPath('games.0.releases', ['2.0', '1.0'])
            ->assertJsonCount(1, 'games');
    }

    public function test_the_sitemap_names_the_visible_units(): void
    {
        $this->get('/sitemap.xml')->assertOk()
            ->assertSee('/games/BA/units/armcom', false)
            ->assertDontSee('/games/BA/units/armold', false)
            ->assertDontSee('/games/HID', false);
    }
}
