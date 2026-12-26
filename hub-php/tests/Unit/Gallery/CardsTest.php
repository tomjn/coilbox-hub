<?php

namespace Tests\Unit\Gallery;

use App\Domain\Gallery\Cards;
use App\Support\HubCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGalleryRows;
use Tests\Concerns\SeedsGameUnitFacts;
use Tests\TestCase;

/**
 * Ported from the Next app's `cardTitles`, `itemCardArt`, `cardShapes`
 * (`itemHasCardShape` and the fetching cases), `cardCounts` and `cardPictures`
 * tests. The galaxy, run and layout generators run in the browser, so their
 * cases are not ported.
 */
class CardsTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGalleryRows;
    use SeedsGameUnitFacts;

    /** A made up item id the test can name in a word. */
    private function id(string $name): string
    {
        return sprintf('00000000-0000-4000-8000-%012s', bin2hex($name));
    }

    /** The queries run since the test began reading, for one table. @return list<string> */
    private function queriesOn(string $table): array
    {
        return array_values(array_filter(
            array_column(DB::getQueryLog(), 'query'),
            fn (string $sql) => preg_match('/\bfrom\s+[`"]?'.$table.'[`"]?(\s|$)/i', $sql) === 1,
        ));
    }

    // cardTitles

    public function test_a_title_with_no_twin_on_the_page_keeps_its_own_title_untouched(): void
    {
        $titles = Cards::titles([
            ['id' => '11111111-1111-1111-1111-111111111111', 'title' => 'SF Double Cold Fusion'],
            ['id' => '22222222-2222-2222-2222-222222222222', 'title' => 'Something else entirely'],
        ]);

        $this->assertSame(['title' => 'SF Double Cold Fusion', 'tail' => null], $titles['11111111-1111-1111-1111-111111111111']);
    }

    public function test_a_title_shared_by_two_rows_gets_a_different_tail_on_each(): void
    {
        $titles = Cards::titles([
            ['id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaab460ed', 'title' => 'SF Double Cold Fusion'],
            ['id' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbabeed', 'title' => 'SF Double Cold Fusion'],
        ]);

        $this->assertSame(['title' => 'SF Double Cold Fusion', 'tail' => 'b460ed'], $titles['aaaaaaaa-aaaa-aaaa-aaaa-aaaaaab460ed']);
        $this->assertSame(['title' => 'SF Double Cold Fusion', 'tail' => 'babeed'], $titles['bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbabeed']);
    }

    public function test_a_title_shared_by_three_rows_gets_a_tail_on_all_three(): void
    {
        $items = [
            ['id' => '11111111-1111-1111-1111-111111111111', 'title' => 'Duplicate'],
            ['id' => '22222222-2222-2222-2222-222222222222', 'title' => 'Duplicate'],
            ['id' => '33333333-3333-3333-3333-333333333333', 'title' => 'Duplicate'],
        ];

        $titles = Cards::titles($items);
        foreach ($items as $item) {
            $this->assertNotNull($titles[$item['id']]['tail']);
        }
    }

    public function test_titles_are_compared_trimmed_and_case_folded(): void
    {
        $titles = Cards::titles([
            ['id' => '11111111-1111-1111-1111-111111111111', 'title' => 'Foo'],
            ['id' => '22222222-2222-2222-2222-222222222222', 'title' => 'foo '],
        ]);

        $this->assertNotNull($titles['11111111-1111-1111-1111-111111111111']['tail']);
        $this->assertNotNull($titles['22222222-2222-2222-2222-222222222222']['tail']);
    }

    public function test_the_tail_is_the_last_six_characters_of_the_id(): void
    {
        $titles = Cards::titles([
            ['id' => 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaab460ed', 'title' => 'Duplicate'],
            ['id' => 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbabeed', 'title' => 'Duplicate'],
        ]);

        $this->assertSame('b460ed', $titles['aaaaaaaa-aaaa-aaaa-aaaa-aaaaaab460ed']['tail']);
    }

    public function test_an_empty_page_returns_no_titles(): void
    {
        $this->assertSame([], Cards::titles([]));
    }

    // itemCardArt

    private const PICTURE = ['from' => 'static', 'url' => 'https://example.test/comet.webp', 'substituted' => false, 'width' => 512, 'height' => 512];

    private const PLACEHOLDER = ['from' => 'placeholder', 'name' => 'Comet Catcher', 'keyedOn' => 'map', 'footprint' => null];

    private const GALAXY_SHAPE = ['kind' => 'challenge', 'mode' => 'conquest', 'parts' => ['settings' => []], 'roles' => []];

    private const RUN_SHAPE = ['kind' => 'challenge', 'mode' => 'warpath', 'parts' => ['settings' => []], 'roles' => []];

    private const BLUEPRINT_SHAPE = ['kind' => 'blueprint', 'mode' => null, 'parts' => ['buildings' => []], 'roles' => []];

    public function test_names_its_map_is_true_only_for_a_scenario_or_a_preset_that_names_one(): void
    {
        $this->assertTrue(Cards::namesItsMap(['kind' => 'scenario', 'map_name' => 'Comet Catcher']));
        $this->assertTrue(Cards::namesItsMap(['kind' => 'preset', 'map_name' => 'Comet Catcher']));
        $this->assertFalse(Cards::namesItsMap(['kind' => 'setup-pack', 'map_name' => 'Comet Catcher']));
        $this->assertFalse(Cards::namesItsMap(['kind' => 'blueprint', 'map_name' => 'Comet Catcher']));
        $this->assertFalse(Cards::namesItsMap(['kind' => 'challenge', 'map_name' => 'Comet Catcher']));
        $this->assertFalse(Cards::namesItsMap(['kind' => 'scenario', 'map_name' => null]));
    }

    public function test_a_scenario_with_a_map_and_a_resolved_picture_gets_the_map(): void
    {
        $this->assertSame('map', Cards::artChoice(['kind' => 'scenario', 'map_name' => 'Comet Catcher'], self::PICTURE, null));
    }

    public function test_a_preset_with_a_map_and_a_resolved_picture_gets_the_map(): void
    {
        $this->assertSame('map', Cards::artChoice(['kind' => 'preset', 'map_name' => 'Comet Catcher'], self::PICTURE, null));
    }

    public function test_a_map_resolved_to_the_placeholder_still_counts_as_the_maps_own_art(): void
    {
        $this->assertSame('map', Cards::artChoice(['kind' => 'scenario', 'map_name' => 'Comet Catcher'], self::PLACEHOLDER, null));
    }

    public function test_a_scenario_or_preset_with_no_map_name_gets_the_plate(): void
    {
        $this->assertSame('plate', Cards::artChoice(['kind' => 'scenario', 'map_name' => null], self::PICTURE, null));
        $this->assertSame('plate', Cards::artChoice(['kind' => 'preset', 'map_name' => null], self::PICTURE, null));
    }

    public function test_a_setup_pack_never_draws_its_map_name(): void
    {
        $this->assertSame('plate', Cards::artChoice(['kind' => 'setup-pack', 'map_name' => 'Comet Catcher'], self::PICTURE, null));
    }

    public function test_a_blueprint_or_challenge_gets_the_plate(): void
    {
        $this->assertSame('plate', Cards::artChoice(['kind' => 'blueprint', 'map_name' => null], null, null));
        $this->assertSame('plate', Cards::artChoice(['kind' => 'challenge', 'map_name' => null], null, null));
    }

    public function test_a_row_nothing_was_looked_up_for_falls_back_to_the_plate_rather_than_throwing(): void
    {
        $this->assertSame('plate', Cards::artChoice(['kind' => 'scenario', 'map_name' => 'Comet Catcher'], null, null));
    }

    public function test_a_conquest_challenge_whose_shape_rebuilt_to_a_galaxy_draws_it(): void
    {
        $this->assertSame('art', Cards::artChoice(['kind' => 'challenge', 'map_name' => null], null, self::GALAXY_SHAPE));
    }

    public function test_a_warpath_challenge_whose_shape_rebuilt_to_a_run_draws_it(): void
    {
        $this->assertSame('art', Cards::artChoice(['kind' => 'challenge', 'map_name' => null], null, self::RUN_SHAPE));
    }

    public function test_a_challenge_with_no_shape_keeps_the_plate(): void
    {
        $this->assertSame('plate', Cards::artChoice(['kind' => 'challenge', 'map_name' => null], null, null));
    }

    public function test_a_blueprint_whose_shape_rebuilt_to_a_layout_draws_it(): void
    {
        $this->assertSame('art', Cards::artChoice(['kind' => 'blueprint', 'map_name' => null], null, self::BLUEPRINT_SHAPE));
    }

    public function test_a_blueprint_with_no_shape_keeps_the_plate(): void
    {
        $this->assertSame('plate', Cards::artChoice(['kind' => 'blueprint', 'map_name' => null], null, null));
    }

    public function test_a_galaxy_or_run_shape_on_a_row_that_is_not_a_challenge_is_not_drawn_as_art(): void
    {
        $this->assertSame('plate', Cards::artChoice(['kind' => 'scenario', 'map_name' => null], null, self::GALAXY_SHAPE));
    }

    public function test_a_blueprint_shape_on_a_row_that_is_not_a_blueprint_is_not_drawn_as_art(): void
    {
        $this->assertSame('plate', Cards::artChoice(['kind' => 'scenario', 'map_name' => null], null, self::BLUEPRINT_SHAPE));
    }

    // cardShapes: itemHasCardShape

    public function test_only_a_challenge_the_hub_can_draw_or_a_blueprint_has_a_shape_to_fetch(): void
    {
        $this->assertTrue(Cards::hasShape(['kind' => 'challenge', 'mode' => 'conquest']));
        $this->assertTrue(Cards::hasShape(['kind' => 'challenge', 'mode' => 'warpath']));
        $this->assertTrue(Cards::hasShape(['kind' => 'blueprint', 'mode' => null]));

        $this->assertFalse(Cards::hasShape(['kind' => 'challenge', 'mode' => 'siege']));
        $this->assertFalse(Cards::hasShape(['kind' => 'challenge', 'mode' => null]));
        $this->assertFalse(Cards::hasShape(['kind' => 'scenario', 'mode' => null]));
        $this->assertFalse(Cards::hasShape(['kind' => 'preset', 'mode' => null]));
        $this->assertFalse(Cards::hasShape(['kind' => 'setup-pack', 'mode' => null]));
    }

    // cardShapes: fetching

    private const CONQUEST = ['seed' => 12345, 'game' => ['shortname' => 'ba'], 'nodeCount' => 24, 'factionCount' => 2, 'layout' => 'spiral'];

    private const WARPATH = ['seed' => 4242, 'game' => ['shortname' => 'ba'], 'factionId' => 'arm', 'side' => 'Arm', 'length' => 'long', 'difficulty' => 3, 'ascension' => 0];

    private function blueprintParts(): array
    {
        return [
            'name' => 'SF Double Cold Fusion',
            'ordered' => true,
            'buildings' => [
                ['def' => 'armsolar', 'offset' => ['x' => 0, 'z' => 0], 'facing' => 0],
                ['def' => 'armmex', 'offset' => ['x' => 96, 'z' => 0], 'facing' => 1],
            ],
            'footprints' => ['armsolar' => ['x' => 5, 'z' => 5], 'armmex' => ['x' => 3, 'z' => 3]],
        ];
    }

    public function test_a_whole_page_costs_one_query_naming_only_the_rows_worth_asking_about(): void
    {
        $this->galleryItem(['id' => $this->id('a'), 'kind' => 'challenge', 'container' => ['payload' => ['settings' => self::CONQUEST]]]);
        $this->galleryItem(['id' => $this->id('b'), 'kind' => 'challenge', 'container' => ['payload' => ['settings' => self::WARPATH]]]);
        $this->galleryItem(['id' => $this->id('c'), 'kind' => 'blueprint', 'container' => ['payload' => $this->blueprintParts()]]);
        $this->galleryItem(['id' => $this->id('d'), 'kind' => 'scenario']);
        DB::enableQueryLog();

        $shapes = Cards::shapes([
            ['id' => $this->id('a'), 'kind' => 'challenge', 'mode' => 'conquest', 'game_key' => null],
            ['id' => $this->id('b'), 'kind' => 'challenge', 'mode' => 'warpath', 'game_key' => null],
            ['id' => $this->id('c'), 'kind' => 'blueprint', 'mode' => null, 'game_key' => null],
            ['id' => $this->id('d'), 'kind' => 'scenario', 'mode' => null, 'game_key' => null],
            ['id' => $this->id('e'), 'kind' => 'setup-pack', 'mode' => null, 'game_key' => null],
        ]);

        $this->assertCount(1, $this->queriesOn('item'));
        $this->assertSame([$this->id('a'), $this->id('b'), $this->id('c')], array_keys($shapes));
        $this->assertSame('conquest', $shapes[$this->id('a')]['mode']);
        $this->assertSame(self::CONQUEST, $shapes[$this->id('a')]['parts']['settings']);
        $this->assertSame('warpath', $shapes[$this->id('b')]['mode']);
        $this->assertSame('blueprint', $shapes[$this->id('c')]['kind']);
        $this->assertArrayNotHasKey($this->id('d'), $shapes);
    }

    public function test_a_page_with_nothing_to_draw_makes_no_shape_query_at_all(): void
    {
        DB::enableQueryLog();

        $shapes = Cards::shapes([
            ['id' => 'a', 'kind' => 'scenario', 'mode' => null, 'game_key' => null],
            ['id' => 'b', 'kind' => 'preset', 'mode' => null, 'game_key' => null],
        ]);

        $this->assertSame([], DB::getQueryLog());
        $this->assertSame([], $shapes);
    }

    public function test_a_shape_row_the_query_answered_nothing_for_is_absent(): void
    {
        $shapes = Cards::shapes([['id' => $this->id('a'), 'kind' => 'challenge', 'mode' => 'conquest', 'game_key' => null]]);

        $this->assertSame([], $shapes);
    }

    public function test_a_blueprint_card_carries_the_roles_of_its_own_buildings_read_once_per_game(): void
    {
        $this->galleryItem(['id' => $this->id('c'), 'kind' => 'blueprint', 'container' => ['payload' => $this->blueprintParts()]]);
        $this->galleryItem(['id' => $this->id('f'), 'kind' => 'blueprint', 'container' => ['payload' => $this->blueprintParts()]]);
        $this->insertGame('ba');
        $this->insertUnits('ba', [
            ['unit_name' => 'ArmSolar', 'stats' => ['energyUpkeep' => -20]],
            ['unit_name' => 'armmex'],
            ['unit_name' => 'armllt', 'stats' => ['weapons' => [['range' => 430]]]],
        ]);
        DB::enableQueryLog();

        $shapes = Cards::shapes([
            ['id' => $this->id('c'), 'kind' => 'blueprint', 'mode' => null, 'game_key' => 'ba'],
            ['id' => $this->id('f'), 'kind' => 'blueprint', 'mode' => null, 'game_key' => 'ba'],
        ]);

        // One read of the game's units. Two cards cost no more.
        $this->assertCount(1, $this->queriesOn('game_unit'));
        // Only this layout's defs. The turret is in the game but not the layout.
        $this->assertSame(['armsolar' => 'energy'], $shapes[$this->id('c')]['roles']);
        $this->assertSame(['armsolar' => 'energy'], $shapes[$this->id('f')]['roles']);
    }

    public function test_a_blueprint_with_no_game_is_drawn_without_roles_and_asks_the_catalog_nothing(): void
    {
        $this->galleryItem(['id' => $this->id('c'), 'kind' => 'blueprint', 'container' => ['payload' => $this->blueprintParts()]]);
        DB::enableQueryLog();

        $shapes = Cards::shapes([['id' => $this->id('c'), 'kind' => 'blueprint', 'mode' => null, 'game_key' => null]]);

        $this->assertSame([], $this->queriesOn('game_unit'));
        $this->assertSame([], $shapes[$this->id('c')]['roles']);
    }

    // cardCounts

    public function test_a_whole_counts_page_costs_one_query_naming_only_the_mod_project_rows(): void
    {
        $this->galleryItem(['id' => $this->id('a'), 'kind' => 'mod-project', 'container' => ['payload' => ['edits' => [
            'overrides' => ['armsolar' => ['maxdamage' => 1]], 'disabled' => ['armmex'],
            'clones' => ['armpw2' => new \stdClass, 'armham2' => new \stdClass, 'armck2' => new \stdClass],
        ]]]]);
        $this->galleryItem(['id' => $this->id('b'), 'kind' => 'blueprint']);
        DB::enableQueryLog();

        $counts = Cards::counts([
            ['id' => $this->id('a'), 'kind' => 'mod-project'],
            ['id' => $this->id('b'), 'kind' => 'blueprint'],
            ['id' => $this->id('c'), 'kind' => 'preset'],
        ]);

        $this->assertCount(1, $this->queriesOn('item'));
        $this->assertSame(['unitsTouched' => 1, 'fields' => 1, 'clones' => 3, 'menuOps' => 0, 'disabled' => 1], $counts[$this->id('a')]);
        $this->assertArrayNotHasKey($this->id('b'), $counts);
    }

    public function test_a_page_with_no_mod_project_on_it_makes_no_query_at_all(): void
    {
        DB::enableQueryLog();

        $counts = Cards::counts([['id' => 'a', 'kind' => 'blueprint'], ['id' => 'b', 'kind' => 'preset']]);

        $this->assertSame([], DB::getQueryLog());
        $this->assertSame([], $counts);
    }

    public function test_a_counts_row_the_query_answered_nothing_for_is_absent(): void
    {
        $counts = Cards::counts([['id' => $this->id('a'), 'kind' => 'mod-project']]);

        $this->assertSame([], $counts);
    }

    public function test_the_clone_count_is_the_distinct_trimmed_lower_case_keys_that_name_an_object(): void
    {
        $this->galleryItem(['id' => $this->id('a'), 'kind' => 'mod-project', 'container' => ['payload' => ['edits' => [
            'clones' => ['ArmPW2' => new \stdClass, ' armpw2 ' => new \stdClass, 'armham2' => new \stdClass, 'armck2' => 5, '  ' => new \stdClass],
        ]]]]);

        $counts = Cards::counts([['id' => $this->id('a'), 'kind' => 'mod-project']]);

        $this->assertSame(2, $counts[$this->id('a')]['clones']);
    }

    public function test_a_row_with_no_clones_reads_as_no_clones(): void
    {
        $this->galleryItem(['id' => $this->id('a'), 'kind' => 'mod-project']);

        $counts = Cards::counts([['id' => $this->id('a'), 'kind' => 'mod-project']]);

        $this->assertSame(0, $counts[$this->id('a')]['clones']);
    }

    // cardPictures

    public function test_only_a_scenario_or_a_preset_that_names_a_map_is_looked_up_at_all(): void
    {
        DB::enableQueryLog();

        $pictures = Cards::mapPictures([
            ['kind' => 'setup-pack', 'map_name' => 'Comet Catcher'],
            ['kind' => 'blueprint', 'map_name' => null],
            ['kind' => 'scenario', 'map_name' => null],
        ]);

        $this->assertSame([], $pictures);
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_a_picture_the_hub_holds_resolves_for_the_scenarios_map(): void
    {
        $this->galleryMapPicture('Comet Catcher');

        $pictures = Cards::mapPictures([['kind' => 'scenario', 'map_name' => 'Comet Catcher']]);

        $this->assertSame('static', $pictures['Comet Catcher']['from']);
    }

    public function test_a_map_the_hub_holds_nothing_for_still_gets_an_entry_the_placeholder(): void
    {
        $pictures = Cards::mapPictures([['kind' => 'preset', 'map_name' => 'Unknown Map']]);

        $this->assertSame('placeholder', $pictures['Unknown Map']['from']);
    }

    public function test_two_rows_naming_the_same_map_cost_one_lookup_not_two(): void
    {
        $this->galleryMapPicture('Comet Catcher');
        DB::enableQueryLog();

        $pictures = Cards::mapPictures([
            ['kind' => 'scenario', 'map_name' => 'Comet Catcher'],
            ['kind' => 'preset', 'map_name' => 'Comet Catcher'],
        ]);

        $this->assertCount(1, $pictures);
        // One for approved pictures and one for those in the queue.
        $this->assertCount(2, $this->queriesOn('asset'));
    }

    // unit pictures on project and module cards (#769)

    /** A mod project that changes the named units. @param list<string> $units */
    private function project(string $id, array $units, string $kind = 'mod-project'): void
    {
        $this->galleryItem(['id' => $this->id($id), 'kind' => $kind, 'game_key' => 'ba', 'container' => ['payload' => ['edits' => [
            'overrides' => array_fill_keys($units, ['x' => 1]),
        ]]]]);
    }

    public function test_a_project_card_gets_pictures_of_up_to_four_units_it_changes_in_one_lookup_for_the_page(): void
    {
        $this->project('a', ['armsolar', 'armmex', 'armllt', 'armck', 'armpw', 'armham']);
        $this->galleryItem(['id' => $this->id('b'), 'kind' => 'mod-project', 'game_key' => 'ba', 'container' => ['payload' => ['edits' => ['disabled' => ['armmex']]]]]);
        foreach (['armsolar', 'armmex', 'armllt', 'armck', 'armpw', 'armham'] as $unit) {
            $this->galleryBuildpic('ba', $unit);
        }
        DB::enableQueryLog();

        $units = Cards::unitPictures([
            ['id' => $this->id('a'), 'kind' => 'mod-project', 'game_key' => 'ba'],
            ['id' => $this->id('b'), 'kind' => 'mod-project', 'game_key' => 'ba'],
            ['id' => $this->id('c'), 'kind' => 'preset', 'game_key' => 'ba'],
        ]);

        $this->assertCount(4, $units[$this->id('a')]);
        $this->assertSame('static', $units[$this->id('a')][0]['from']);
        $this->assertCount(1, $units[$this->id('b')]);
        $this->assertStringContainsString('armmex', $units[$this->id('b')][0]['url']);
        $this->assertArrayNotHasKey($this->id('c'), $units);
        $this->assertCount(1, $this->queriesOn('item'));
        // One for approved pictures and one for those in the queue, however many cards.
        $this->assertCount(2, $this->queriesOn('asset'));
    }

    public function test_a_project_whose_only_pictured_unit_comes_late_in_a_long_list_still_gets_it(): void
    {
        $names = [];
        for ($i = 0; $i < 30; $i++) {
            $names[] = 'unit'.str_pad((string) $i, 2, '0', STR_PAD_LEFT);
        }
        $this->project('a', $names);
        $this->galleryBuildpic('ba', 'unit29');

        $units = Cards::unitPictures([['id' => $this->id('a'), 'kind' => 'mod-project', 'game_key' => 'ba']]);

        $this->assertCount(1, $units[$this->id('a')]);
        $this->assertStringContainsString('unit29', $units[$this->id('a')][0]['url']);
    }

    public function test_a_module_card_gets_pictures_of_the_units_its_pieces_were_taken_from(): void
    {
        $this->galleryItem(['id' => $this->id('m'), 'kind' => 'module', 'game_key' => 'ba', 'container' => ['payload' => ['pieces' => [
            ['id' => 'root', 'name' => 'base'],
            ['id' => 'p1', 'lifted' => ['unit' => 'armpw']],
            ['id' => 'p2', 'lifted' => ['unit' => 'ARMPW']],
            ['id' => 'p3', 'lifted' => ['unit' => 'armham']],
        ]]]]);
        $this->galleryBuildpic('ba', 'armpw');
        $this->galleryBuildpic('ba', 'armham');

        $units = Cards::unitPictures([['id' => $this->id('m'), 'kind' => 'module', 'game_key' => 'ba']]);

        $this->assertCount(2, $units[$this->id('m')]);
        $this->assertStringContainsString('armpw', $units[$this->id('m')][0]['url']);
        $this->assertStringContainsString('armham', $units[$this->id('m')][1]['url']);
    }

    public function test_a_card_whose_units_have_no_pictures_has_no_entry_and_keeps_its_plate(): void
    {
        $this->galleryItem(['id' => $this->id('a'), 'kind' => 'mod-project', 'game_key' => 'ba', 'container' => ['payload' => ['edits' => ['disabled' => ['armmex']]]]]);

        $units = Cards::unitPictures([['id' => $this->id('a'), 'kind' => 'mod-project', 'game_key' => 'ba']]);

        $this->assertSame([], $units);
        $this->assertSame('plate', Cards::artChoice(['kind' => 'mod-project', 'map_name' => null], null, null, $units[$this->id('a')] ?? null));
    }

    public function test_a_card_with_no_game_looks_nothing_up(): void
    {
        DB::enableQueryLog();

        $units = Cards::unitPictures([['id' => 'a', 'kind' => 'mod-project', 'game_key' => null]]);

        $this->assertSame([], DB::getQueryLog());
        $this->assertSame([], $units);
    }

    public function test_pictured_units_choose_the_units_art_only_for_projects_and_modules(): void
    {
        $pictures = [self::PICTURE];

        $this->assertSame('units', Cards::artChoice(['kind' => 'mod-project', 'map_name' => null], null, null, $pictures));
        $this->assertSame('units', Cards::artChoice(['kind' => 'module', 'map_name' => null], null, null, $pictures));
        $this->assertSame('plate', Cards::artChoice(['kind' => 'blueprint', 'map_name' => null], null, null, $pictures));
    }

    public function test_a_failed_read_leaves_the_plate(): void
    {
        $units = $this->withBrokenDatabase(fn () => Cards::unitPictures([['id' => 'a', 'kind' => 'module', 'game_key' => 'ba']]));

        $this->assertSame([], $units);
    }

    // projectCountLine (no Next test, covered here for the PHP helper)

    public function test_the_project_count_line_leaves_out_what_nothing_changed(): void
    {
        $this->assertSame('1 unit · 3 fields', Cards::projectCountLine(['unitsTouched' => 1, 'fields' => 3, 'clones' => 0, 'menuOps' => 0, 'disabled' => 0]));
        $this->assertSame('', Cards::projectCountLine([]));
    }

    public function test_a_card_read_that_failed_marks_the_answer_as_not_to_keep(): void
    {
        $reads = [
            'pictures' => fn () => Cards::unitPictures([['id' => 'a', 'kind' => 'module', 'game_key' => 'ba']]),
            'shapes' => fn () => Cards::shapes([['id' => 'a', 'kind' => 'blueprint', 'mode' => null]]),
            'counts' => fn () => Cards::counts([['id' => 'a', 'kind' => 'mod-project']]),
        ];
        foreach ($reads as $name => $read) {
            $this->withBrokenDatabase(fn () => HubCache::remember('cards:'.$name, [], 60, $read));
            $this->assertSame('again', HubCache::remember('cards:'.$name, [], 60, fn () => 'again'), $name);
        }
    }
}
