<?php

namespace Tests\Feature\Games;

use App\Domain\Games\Units;
use App\Support\Ui;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** One unit's page and its comparisons, against a faked Supabase. */
class UnitPageTest extends TestCase
{
    private const GAME = [
        'shortname' => 'BA', 'display_name' => 'Balanced Annihilation', 'description' => null, 'links' => [],
        'conquest_factions' => null, 'owner_user_id' => null, 'hidden_at' => null, 'base_game' => null,
        'logo_path' => null, 'logo_hash' => null, 'logo_staged_tier' => null,
        'banner_path' => null, 'banner_hash' => null, 'banner_staged_tier' => null,
        'card_path' => null, 'card_hash' => null, 'card_staged_tier' => null,
        'game_download_source' => [], 'game_faction' => [['key' => 'arm', 'name' => 'ARM', 'logo_path' => null]],
        'game_version' => [['version' => 'r2', 'last_seen_at' => '2026-01-02']],
    ];

    private const COM = [
        'id' => 1, 'unit_name' => 'armcom', 'full_name' => 'Commander', 'faction_key' => 'arm',
        'build_options' => ['armsolar'], 'snippet' => 'Starts every match.', 'source_version' => 'r2', 'removed_at' => null,
        'stats' => ['metalCost' => 2700, 'health' => 3700, 'weapons' => [['range' => 300, 'damage' => 75]]],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['hub.supabase.url' => 'https://sb.test', 'hub.supabase.publishable_key' => 'pk', 'cache.default' => 'array']);
    }

    /** Answers the first table and query text that match, and everything else with an empty list. */
    private function fakeTables(array $tables): void
    {
        Http::fake(function (Request $request) use ($tables) {
            $path = parse_url($request->url(), PHP_URL_PATH);
            foreach ($tables as $key => $rows) {
                [$table, $needle] = array_pad(explode('?', $key, 2), 2, '');
                if ($path === '/rest/v1/'.$table && str_contains(urldecode((string) parse_url($request->url(), PHP_URL_QUERY)), $needle)) {
                    // False stands for a read that fails.
                    return $rows === false
                        ? Http::response(['message' => 'down'], 500)
                        : Http::response($rows, 200, ['Content-Range' => '0-0/'.count($rows)]);
                }
            }

            return Http::response([], 200, ['Content-Range' => '*/0']);
        });
    }

    private function fakeUnitCatalog(): void
    {
        $this->fakeTables([
            'game_browse?select=faction_count' => [['faction_count' => 1, 'unit_count' => 2, 'item_count' => 0]],
            'game' => [self::GAME],
            'game_version' => [['version' => 'r2', 'last_seen_at' => '2026-01-02'], ['version' => 'r1', 'last_seen_at' => '2026-01-01']],
            'game_faction' => [['key' => 'arm', 'name' => 'ARM']],
            'game_unit?select=id,unit_name' => [self::COM],
            'game_unit?unit_name=in.' => [['unit_name' => 'armsolar', 'full_name' => 'Solar Collector']],
            // Nothing builds the commander.
            'game_unit?build_options=cs.' => [],
            'game_unit?select=unit_name,full_name' => [
                ['unit_name' => 'armcom', 'full_name' => 'Commander'],
                ['unit_name' => 'armsolar', 'full_name' => 'Solar Collector'],
            ],
        ]);
    }

    public function test_the_release_query_redirects_into_the_path_as_next_does(): void
    {
        Http::fake();

        $response = $this->get('/games/BA/units/armcom?v=r1&x=1');

        $response->assertStatus(308);
        $this->assertSame('/games/BA/units/armcom@r1?v=r1&x=1', $response->headers->get('Location'));
        Http::assertNothingSent();
    }

    public function test_an_empty_release_query_does_not_redirect(): void
    {
        $this->fakeUnitCatalog();

        $this->get('/games/BA/units/armcom?v=')->assertOk();
    }

    public function test_a_unit_page_draws_its_facts(): void
    {
        $this->fakeUnitCatalog();

        $this->get('/games/BA/units/armcom')->assertOk()
            ->assertSee('<title>Commander - Balanced Annihilation - Coilbox Hub</title>', false)
            ->assertSee('rel="canonical" href="'.url('/games/BA/units/armcom').'"', false)
            ->assertSee('<h1 class="'.Ui::H1.'">Commander</h1>', false)
            ->assertSee('Facts as of release r2.')
            ->assertSee('From the author')
            ->assertSee('Starts every match.')
            ->assertSeeInOrder(['Health', '3,700', 'Metal cost', '2,700', 'Weapons'])
            // The weapons table scrolls on a phone, so a keyboard can reach it.
            ->assertSee('tabindex="0" role="region" aria-label="Weapons"', false)
            ->assertSee('Nothing builds this.')
            ->assertSee('Solar Collector')
            ->assertSee('href="/games/BA/units/armcom@r1"', false)
            ->assertSee('Compare releases')
            ->assertDontSee('<option value="armsolar"', false)
            ->assertSee('data-compare-suggestions="/games/BA/unit-suggestions?without=armcom"', false);
    }

    public function test_the_compare_page_picker_carries_no_option_list_either(): void
    {
        $this->fakeUnitCatalog();

        $this->get('/games/BA/units/armcom/compare?with=')->assertOk()
            ->assertDontSee('<option value="armsolar"', false)
            ->assertSee('data-compare-suggestions=', false);
    }

    public function test_the_compare_form_is_still_a_plain_get_with_a_typed_name(): void
    {
        $this->fakeUnitCatalog();

        $this->get('/games/BA/units/armcom')->assertOk()
            ->assertSee('action="/games/BA/units/armcom/compare" method="get"', false)
            ->assertSee('name="with"', false);
        $this->get('/games/BA/units/armcom/compare?with=Solar+Collector')->assertOk()
            ->assertSee('Compare Commander with Solar Collector');
    }

    public function test_suggestions_answer_with_the_units_matching_the_name_or_the_label(): void
    {
        $this->fakeUnitCatalog();

        $this->getJson('/games/BA/unit-suggestions?q=SOLAR')->assertOk()
            ->assertExactJson([['name' => 'armsolar', 'label' => 'Solar Collector']]);
        $this->getJson('/games/BA/unit-suggestions?q=collect')->assertOk()
            ->assertExactJson([['name' => 'armsolar', 'label' => 'Solar Collector']]);
        $this->getJson('/games/BA/unit-suggestions?q=zzz')->assertOk()->assertExactJson([]);
    }

    public function test_suggestions_leave_out_the_unit_being_compared(): void
    {
        $this->fakeUnitCatalog();

        $this->getJson('/games/BA/unit-suggestions?q=arm')->assertOk()
            ->assertJsonCount(2);
        $this->getJson('/games/BA/unit-suggestions?q=arm&without=armcom')->assertOk()
            ->assertExactJson([['name' => 'armsolar', 'label' => 'Solar Collector']]);
    }

    public function test_suggestions_are_capped_at_the_unit_page_size_and_can_be_cached(): void
    {
        $units = [];
        for ($i = 0; $i < Units::UNIT_PAGE_SIZE + 10; $i++) {
            $units[] = ['unit_name' => 'unit'.$i, 'full_name' => 'Unit '.$i];
        }
        $this->fakeTables([
            'game_browse?select=faction_count' => [['faction_count' => 1, 'unit_count' => count($units), 'item_count' => 0]],
            'game' => [self::GAME],
            'game_unit?select=unit_name,full_name' => $units,
        ]);

        $response = $this->getJson('/games/BA/unit-suggestions?q=unit');
        $response->assertOk()->assertJsonCount(Units::UNIT_PAGE_SIZE);
        $this->assertStringContainsString('max-age=60', (string) $response->headers->get('Cache-Control'));
    }

    public function test_suggestions_for_a_failed_unit_read_are_a_503_no_cache_keeps(): void
    {
        // The game page reads fine and the unit list read fails.
        $this->fakeTables([
            'game_browse?select=faction_count' => [['faction_count' => 1, 'unit_count' => 2, 'item_count' => 0]],
            'game' => [self::GAME],
            'game_unit?select=unit_name,full_name' => false,
        ]);

        $response = $this->getJson('/games/BA/unit-suggestions?q=arm');

        $response->assertStatus(503);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_suggestions_for_an_unknown_game_are_not_found(): void
    {
        $this->fakeTables([]);

        $this->getJson('/games/nope/unit-suggestions?q=arm')->assertNotFound();
    }

    public function test_a_release_a_unit_has_no_record_in_says_so(): void
    {
        $this->fakeUnitCatalog();

        $this->get('/games/BA/units/armcom@nope')->assertOk()
            ->assertSee('No record of this unit in release nope; showing current facts.');
    }

    public function test_an_unknown_unit_is_not_found(): void
    {
        $this->fakeTables(['game' => [self::GAME]]);

        $this->get('/games/BA/units/nothing')->assertNotFound();
    }

    public function test_a_comparison_with_no_pair_is_not_found(): void
    {
        $this->fakeUnitCatalog();

        $this->get('/games/BA/units/armcom/compare')->assertNotFound();
        $this->get('/games/BA/units/armcom/compare?left=r1')->assertNotFound();
    }

    public function test_two_releases_of_a_unit_draw_a_table_with_a_dash_for_a_missing_record(): void
    {
        $this->fakeTables([
            'game_browse?select=faction_count' => [['faction_count' => 1, 'unit_count' => 2, 'item_count' => 0]],
            'game' => [self::GAME],
            'game_unit?select=unit_name,game' => [[
                'unit_name' => 'armcom',
                'game_unit_revision' => [['version' => 'r1', 'full_name' => 'Commander', 'faction_key' => 'arm', 'build_options' => [], 'stats' => ['health' => 3000, 'metalCost' => 2700]]],
            ]],
        ]);

        $this->get('/games/BA/units/armcom/compare?left=r1&right=r9')->assertOk()
            ->assertSee('<title>Compare Commander - Balanced Annihilation - Coilbox Hub</title>', false)
            ->assertSee('r1 vs r9')
            ->assertSee('2 stats differ between these releases.')
            ->assertSee('A dash means this release has no record of the unit.');
    }

    public function test_a_comparison_with_no_unit_named_asks_for_one(): void
    {
        $this->fakeUnitCatalog();

        $this->get('/games/BA/units/armcom/compare?with=')->assertOk()
            ->assertSee('<title>Compare Commander with another unit - Balanced Annihilation - Coilbox Hub</title>', false)
            ->assertSee('Choose a unit from Balanced Annihilation to compare with Commander.')
            ->assertSee('Compare with');
    }

    public function test_a_comparison_names_a_unit_it_cannot_find(): void
    {
        $this->fakeUnitCatalog();

        $this->get('/games/BA/units/armcom/compare?with=zzz')->assertOk()
            ->assertSee('Balanced Annihilation has no unit called &quot;zzz&quot;.', false);
    }

    public function test_a_comparison_with_the_unit_itself_says_so(): void
    {
        $this->fakeUnitCatalog();

        $this->get('/games/BA/units/armcom/compare?with=ARMCOM')->assertOk()
            ->assertSee('That is the unit you are already looking at.');
    }

    public function test_the_first_of_a_repeated_with_key_is_read(): void
    {
        $this->fakeUnitCatalog();

        $this->get('/games/BA/units/armcom/compare?with=zzz&with=armsolar')->assertOk()
            ->assertSee('has no unit called &quot;zzz&quot;', false);
    }

    public function test_a_comparison_whose_pair_cannot_be_read_says_so(): void
    {
        $this->fakeUnitCatalog();
        // The pair read answers with only one of the two units, as a failed
        // or partial read does.
        $this->get('/games/BA/units/armcom/compare?with=armsolar')->assertOk()
            ->assertSee('Compare Commander with Solar Collector')
            ->assertSee('The catalogue could not be read just now. Try again in a moment.');
    }

    public function test_a_comparison_of_a_hidden_or_unknown_unit_is_not_found(): void
    {
        $this->fakeTables(['game' => [self::GAME]]);

        $this->get('/games/BA/units/armcom/compare?with=armsolar')->assertNotFound();
    }
}
