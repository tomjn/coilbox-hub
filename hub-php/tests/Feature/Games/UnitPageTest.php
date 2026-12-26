<?php

namespace Tests\Feature\Games;

use App\Domain\Games\Cached;
use App\Domain\Games\Units;
use App\Support\Ui;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGameUnitFacts;
use Tests\Concerns\SeedsMapRows;
use Tests\TestCase;

/** One unit's page and its comparisons, from the game's rows in the database. */
class UnitPageTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameUnitFacts;
    use SeedsMapRows;

    private const COM = [
        'unit_name' => 'armcom', 'full_name' => 'Commander', 'faction_key' => 'arm',
        'build_options' => ['armsolar'], 'snippet' => 'Starts every match.', 'source_version' => 'r2', 'removed_at' => null,
        'stats' => ['metalCost' => 2700, 'health' => 3700, 'weapons' => [['range' => 300, 'damage' => 75]]],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
    }

    /** Balanced Annihilation with two releases, one side and no units. */
    private function addGame(): void
    {
        $this->insertGame('BA', ['display_name' => 'Balanced Annihilation']);
        $this->insertReleases('BA', [
            ['version' => 'r1', 'last_seen_at' => '2026-01-01'],
            ['version' => 'r2', 'last_seen_at' => '2026-01-02'],
        ]);
        $this->insertFactions('BA', [['key' => 'arm', 'name' => 'ARM']]);
    }

    /** The commander and the solar collector it builds. */
    private function addUnitCatalog(): void
    {
        $this->addGame();
        $this->insertUnits('BA', [
            self::COM,
            ['unit_name' => 'armsolar', 'full_name' => 'Solar Collector', 'faction_key' => 'arm'],
        ]);
    }

    public function test_the_release_query_redirects_into_the_path(): void
    {
        $this->addUnitCatalog();

        $response = $this->get('/games/BA/units/armcom?v=r1&x=1');

        $response->assertStatus(308);
        $this->assertSame('/games/BA/units/armcom@r1?x=1', $response->headers->get('Location'));
        $this->assertSame('0;url=/games/BA/units/armcom@r1?x=1', $response->headers->get('Refresh'));
        $this->get($response->headers->get('Location'))->assertOk();
    }

    public function test_a_release_already_in_the_path_is_kept_over_the_query(): void
    {
        $this->addUnitCatalog();

        $response = $this->get('/games/BA/units/armcom@r1?v=r1');

        $response->assertStatus(308);
        $this->assertSame('/games/BA/units/armcom@r1', $response->headers->get('Location'));
        $this->get($response->headers->get('Location'))->assertOk();
    }

    public function test_an_empty_release_query_does_not_redirect(): void
    {
        $this->addUnitCatalog();

        $this->get('/games/BA/units/armcom?v=')->assertOk();
    }

    public function test_a_unit_page_draws_its_facts(): void
    {
        $this->addUnitCatalog();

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
        $this->addUnitCatalog();

        $this->get('/games/BA/units/armcom/compare?with=')->assertOk()
            ->assertDontSee('<option value="armsolar"', false)
            ->assertSee('data-compare-suggestions=', false);
    }

    public function test_the_compare_form_is_still_a_plain_get_with_a_typed_name(): void
    {
        $this->addUnitCatalog();

        $this->get('/games/BA/units/armcom')->assertOk()
            ->assertSee('action="/games/BA/units/armcom/compare" method="get"', false)
            ->assertSee('name="with"', false);
        $this->get('/games/BA/units/armcom/compare?with=Solar+Collector')->assertOk()
            ->assertSee('Compare Commander with Solar Collector');
    }

    public function test_suggestions_answer_with_the_units_matching_the_name_or_the_label(): void
    {
        $this->addUnitCatalog();

        $this->getJson('/games/BA/unit-suggestions?q=SOLAR')->assertOk()
            ->assertExactJson([['name' => 'armsolar', 'label' => 'Solar Collector']]);
        $this->getJson('/games/BA/unit-suggestions?q=collect')->assertOk()
            ->assertExactJson([['name' => 'armsolar', 'label' => 'Solar Collector']]);
        $this->getJson('/games/BA/unit-suggestions?q=zzz')->assertOk()->assertExactJson([]);
    }

    public function test_suggestions_leave_out_the_unit_being_compared(): void
    {
        $this->addUnitCatalog();

        $this->getJson('/games/BA/unit-suggestions?q=arm')->assertOk()
            ->assertJsonCount(2);
        $this->getJson('/games/BA/unit-suggestions?q=arm&without=armcom')->assertOk()
            ->assertExactJson([['name' => 'armsolar', 'label' => 'Solar Collector']]);
    }

    public function test_suggestions_are_capped_at_the_unit_page_size_and_can_be_cached(): void
    {
        $this->addGame();
        $units = [];
        for ($i = 0; $i < Units::UNIT_PAGE_SIZE + 10; $i++) {
            $units[] = ['unit_name' => 'unit'.$i, 'full_name' => 'Unit '.$i];
        }
        $this->insertUnits('BA', $units);

        $response = $this->getJson('/games/BA/unit-suggestions?q=unit');
        $response->assertOk()->assertJsonCount(Units::UNIT_PAGE_SIZE);
        $this->assertStringContainsString('max-age=60', (string) $response->headers->get('Cache-Control'));
    }

    public function test_suggestions_for_a_failed_unit_read_are_a_503_no_cache_keeps(): void
    {
        // The game page is cached and reads fine, and the unit list read fails.
        $this->addUnitCatalog();
        $this->assertNotNull(Cached::gamePage('BA'));

        $response = $this->withBrokenDatabase(fn () => $this->getJson('/games/BA/unit-suggestions?q=arm'));

        $response->assertStatus(503);
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    }

    public function test_suggestions_for_an_unknown_game_are_not_found(): void
    {
        $this->getJson('/games/nope/unit-suggestions?q=arm')->assertNotFound();
    }

    public function test_a_release_a_unit_has_no_record_in_says_so(): void
    {
        $this->addUnitCatalog();

        $this->get('/games/BA/units/armcom@nope')->assertOk()
            ->assertSee('No record of this unit in release nope; showing current facts.');
    }

    public function test_an_unknown_unit_is_not_found(): void
    {
        $this->addGame();

        $this->get('/games/BA/units/nothing')->assertNotFound();
    }

    public function test_a_comparison_with_no_pair_is_not_found(): void
    {
        $this->addUnitCatalog();

        $this->get('/games/BA/units/armcom/compare')->assertNotFound();
        $this->get('/games/BA/units/armcom/compare?left=r1')->assertNotFound();
    }

    public function test_two_releases_of_a_unit_draw_a_table_with_a_dash_for_a_missing_record(): void
    {
        $this->addGame();
        $this->insertUnits('BA', [[
            'unit_name' => 'armcom',
            'game_unit_revision' => [['version' => 'r1', 'full_name' => 'Commander', 'faction_key' => 'arm', 'build_options' => [], 'stats' => ['health' => 3000, 'metalCost' => 2700]]],
        ]]);

        $this->get('/games/BA/units/armcom/compare?left=r1&right=r9')->assertOk()
            ->assertSee('<title>Compare Commander - Balanced Annihilation - Coilbox Hub</title>', false)
            ->assertSee('r1 vs r9')
            ->assertSee('2 stats differ between these releases.')
            ->assertSee('A dash means this release has no record of the unit.');
    }

    public function test_a_comparison_with_no_unit_named_asks_for_one(): void
    {
        $this->addUnitCatalog();

        $this->get('/games/BA/units/armcom/compare?with=')->assertOk()
            ->assertSee('<title>Compare Commander with another unit - Balanced Annihilation - Coilbox Hub</title>', false)
            ->assertSee('Choose a unit from Balanced Annihilation to compare with Commander.')
            ->assertSee('Compare with');
    }

    public function test_a_comparison_names_a_unit_it_cannot_find(): void
    {
        $this->addUnitCatalog();

        $this->get('/games/BA/units/armcom/compare?with=zzz')->assertOk()
            ->assertSee('Balanced Annihilation has no unit called &quot;zzz&quot;.', false);
    }

    public function test_a_comparison_with_the_unit_itself_says_so(): void
    {
        $this->addUnitCatalog();

        $this->get('/games/BA/units/armcom/compare?with=ARMCOM')->assertOk()
            ->assertSee('That is the unit you are already looking at.');
    }

    public function test_the_first_of_a_repeated_with_key_is_read(): void
    {
        $this->addUnitCatalog();

        $this->get('/games/BA/units/armcom/compare?with=zzz&with=armsolar')->assertOk()
            ->assertSee('has no unit called &quot;zzz&quot;', false);
    }

    public function test_a_comparison_whose_pair_cannot_be_read_says_so(): void
    {
        $this->addUnitCatalog();
        // The game and its unit names are cached by the first visit, so the pair
        // read is the only one that fails.
        $this->get('/games/BA/units/armcom/compare?with=')->assertOk();
        $response = $this->withBrokenDatabase(fn () => $this->get('/games/BA/units/armcom/compare?with=armsolar'));

        $response->assertOk()
            ->assertSee('Compare Commander with Solar Collector')
            ->assertSee('The catalogue could not be read just now. Try again in a moment.');
    }

    public function test_a_comparison_whose_unit_list_cannot_be_read_is_an_error_not_a_missing_page(): void
    {
        $this->addUnitCatalog();
        // The game page is cached and reads fine, and the unit list read fails.
        $this->assertNotNull(Cached::gamePage('BA'));

        $this->withBrokenDatabase(fn () => $this->get('/games/BA/units/armcom/compare?with=armsolar'))->assertStatus(500);

        $this->get('/games/BA/units/armcom/compare?with=armsolar')->assertOk();
    }

    public function test_a_comparison_of_a_hidden_or_unknown_unit_is_not_found(): void
    {
        $this->addGame();

        $this->get('/games/BA/units/armcom/compare?with=armsolar')->assertNotFound();
    }

    public function test_a_unit_page_read_that_failed_is_not_kept(): void
    {
        $this->addUnitCatalog();
        $this->get('/games/BA')->assertOk();

        $this->failQueriesOn('game_unit');
        $this->get('/games/BA/units/armcom')->assertStatus(500);

        $this->failQueriesOn(null);
        $this->get('/games/BA/units/armcom')->assertOk()->assertSee('Solar Collector');
    }

    public function test_a_tree_read_that_failed_is_not_kept(): void
    {
        $this->addUnitCatalog();
        $this->get('/games/BA')->assertOk();

        $this->failQueriesOn('game_unit');
        $this->get('/games/BA/tree')->assertStatus(500);

        $this->failQueriesOn(null);
        $this->get('/games/BA/tree')->assertOk();
    }

    public function test_a_changes_read_that_failed_is_not_kept(): void
    {
        $this->addGame();
        $this->insertUnits('BA', [[
            'unit_name' => 'armcom',
            'game_unit_revision' => [
                ['version' => 'r1', 'full_name' => 'Commander', 'faction_key' => 'arm', 'build_options' => [], 'stats' => ['health' => 3000]],
                ['version' => 'r2', 'full_name' => 'Commander', 'faction_key' => 'arm', 'build_options' => [], 'stats' => ['health' => 3500]],
            ],
        ]]);
        $this->get('/games/BA')->assertOk();

        $this->failQueriesOn('game_unit');
        $this->get('/games/BA/changes')->assertOk()->assertSee('The catalogue could not be read just now.');

        $this->failQueriesOn(null);
        $this->get('/games/BA/changes')->assertOk()->assertDontSee('could not be read')->assertSee('3,500');
    }

    public function test_a_release_comparison_read_that_failed_is_not_kept(): void
    {
        $this->addUnitCatalog();
        $this->get('/games/BA')->assertOk();

        $this->failQueriesOn('game_unit');
        $this->get('/games/BA/units/armcom/compare?left=r1&right=r2')->assertStatus(500);

        $this->failQueriesOn(null);
        $this->get('/games/BA/units/armcom/compare?left=r1&right=r2')->assertOk();
    }

    public function test_a_unit_page_built_without_the_unit_list_is_not_kept(): void
    {
        $this->addUnitCatalog();
        $failing = true;
        // Only the game's whole unit list reads these three columns together.
        DB::beforeExecuting(function (string $sql, array $bindings, $connection) use (&$failing) {
            if ($failing && preg_match('/build_options.{1,8}morph_targets.{1,8}removed_at/', $sql) === 1) {
                throw new QueryException($connection->getName(), $sql, $bindings, new \Exception('The read failed.'));
            }
        });

        $this->get('/games/BA/units/armsolar')->assertOk()->assertSee('Nothing builds this.');

        $failing = false;
        $this->get('/games/BA/units/armsolar')->assertOk()->assertDontSee('Nothing builds this.');
    }
}
