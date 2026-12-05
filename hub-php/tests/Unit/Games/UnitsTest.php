<?php

namespace Tests\Unit\Games;

use App\Data\Client;
use App\Data\Data;
use App\Data\Rest;
use App\Domain\Assets\Asset;
use App\Domain\Games\Changes;
use App\Domain\Games\Units;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGameUnitFacts;
use Tests\TestCase;

/**
 * Ported from `lib/games/units.test.ts`. The TS tests used a hand written fake
 * client. These run the real reads against the units, revisions and pictures in
 * the database, so a filter, an embed or a page size that is wrong fails here as
 * it would on the hub.
 */
class UnitsTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameUnitFacts;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = Data::anon();
    }

    /**
     * Puts `$rows` in the units of `$shortname`, adding the game when it is not there.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function hold(array $rows, string $shortname = 'BA', array $game = []): void
    {
        if (DB::table('game')->where('shortname', $shortname)->doesntExist()) {
            $this->insertGame($shortname, $game);
        }
        $this->insertUnits($shortname, $rows);
    }

    private function grid(array $rows, array $filters = [], array $exclude = [], array $factions = []): array
    {
        $this->hold($rows);
        $this->insertFactions('BA', $factions);

        return Units::loadUnitGrid($this->client, 'BA', Units::parseUnitGridFilters($filters), $exclude);
    }

    private const ROWS = [
        ['unit_name' => 'armcom', 'full_name' => 'Commander', 'faction_key' => 'arm', 'removed_at' => null],
        ['unit_name' => 'armsolar', 'full_name' => 'Solar Collector', 'faction_key' => 'arm', 'removed_at' => null],
        ['unit_name' => 'armbrawl', 'full_name' => 'Brawler', 'faction_key' => 'arm', 'removed_at' => '2026-01-01'],
    ];

    public function test_a_page_too_large_to_be_a_real_page_falls_back_to_the_first(): void
    {
        $last = intdiv(9007199254740991, Units::UNIT_PAGE_SIZE);

        $this->assertSame($last, Units::parseUnitGridFilters(['page' => (string) $last])['page']);
        $this->assertSame(1, Units::parseUnitGridFilters(['page' => (string) ($last + 1)])['page']);
        $this->assertSame(1, Units::parseUnitGridFilters(['page' => '99999999999999999999'])['page']);
    }

    public function test_the_page_reads_the_way_javascript_reads_a_number(): void
    {
        $this->assertSame(3, Units::parseUnitGridFilters(['page' => ' 3 '])['page']);
        $this->assertSame(100, Units::parseUnitGridFilters(['page' => '1e2'])['page']);
        $this->assertSame(16, Units::parseUnitGridFilters(['page' => '0x10'])['page']);
        $this->assertSame(1, Units::parseUnitGridFilters(['page' => '2.5'])['page']);
        $this->assertSame(1, Units::parseUnitGridFilters(['page' => 'abc'])['page']);
        $this->assertSame(1, Units::parseUnitGridFilters(['page' => '1'])['page']);
        $this->assertSame(1, Units::parseUnitGridFilters([])['page']);
    }

    public function test_the_filters_parse_trimmed_and_null_when_nothing_is_chosen(): void
    {
        $this->assertNull(Units::parseUnitGridFilters([])['faction']);
        $this->assertNull(Units::parseUnitGridFilters(['faction' => ''])['faction']);
        $this->assertSame('core', Units::parseUnitGridFilters(['faction' => ['core']])['faction']);
        $this->assertSame('core', Units::parseUnitGridFilters(['faction' => ' core '])['faction']);
        $this->assertSame('commander', Units::parseUnitGridFilters(['q' => ' commander '])['q']);
        $this->assertNull(Units::parseUnitGridFilters(['q' => '  '])['q']);
        $this->assertTrue(Units::parseUnitGridFilters(['retired' => '1'])['retired']);
        $this->assertFalse(Units::parseUnitGridFilters(['retired' => 'yes'])['retired']);
    }

    public function test_the_grid_hides_retired_units_without_being_refused_for_it(): void
    {
        $grid = $this->grid(self::ROWS);

        $this->assertNull($grid['error']);
        $this->assertSame(['armcom', 'armsolar'], array_column($grid['units'], 'unit_name'));
        $this->assertSame(2, $grid['count']);
    }

    public function test_the_grid_lists_only_the_game_it_filters_on(): void
    {
        $this->insertGame('ZK');
        $this->insertUnits('ZK', [['unit_name' => 'zkcom', 'full_name' => 'Zero Commander']]);

        $grid = $this->grid(self::ROWS);

        $this->assertSame(['armcom', 'armsolar'], array_column($grid['units'], 'unit_name'));
        $this->assertSame(['unit_name', 'full_name', 'faction_key', 'removed_at', 'game'], array_keys($grid['units'][0]));
        $this->assertSame(['shortname' => 'BA'], $grid['units'][0]['game']);
    }

    public function test_asking_for_retired_units_shows_the_one_that_was_removed(): void
    {
        $grid = $this->grid(self::ROWS, ['retired' => '1']);

        $this->assertNull($grid['error']);
        $this->assertSame(['armbrawl', 'armcom', 'armsolar'], array_column($grid['units'], 'unit_name'));
    }

    public function test_a_faction_filter_narrows_the_grid_to_that_side(): void
    {
        $rows = [
            ...self::ROWS,
            ['unit_name' => 'corcom', 'full_name' => 'Commander', 'faction_key' => 'core', 'removed_at' => null],
            ['unit_name' => 'corsolar', 'full_name' => 'Solar Collector', 'faction_key' => 'core', 'removed_at' => null],
        ];
        $grid = $this->grid($rows, ['faction' => 'core']);

        $this->assertNull($grid['error']);
        $this->assertSame(['corcom', 'corsolar'], array_column($grid['units'], 'unit_name'));
    }

    public function test_a_search_matches_either_name(): void
    {
        $grid = $this->grid([
            ...self::ROWS,
            ['unit_name' => 'commandtower', 'full_name' => 'Tower'],
        ], ['q' => 'commander']);

        // armcom matches on its full name and commandtower does not match at all.
        $this->assertSame(['armcom'], array_column($grid['units'], 'unit_name'));

        // The def name counts too.
        $this->insertUnits('BA', [['unit_name' => 'commanderbot', 'full_name' => 'Bot']]);
        $byDef = Units::loadUnitGrid($this->client, 'BA', Units::parseUnitGridFilters(['q' => 'commander']));
        $this->assertSame(['armcom', 'commanderbot'], array_column($byDef['units'], 'unit_name'));
    }

    public function test_a_game_without_sides_lists_unassigned_units_despite_exclusions(): void
    {
        $rows = array_map(fn ($row) => [...$row, 'faction_key' => null], self::ROWS);
        $grid = $this->grid($rows, [], array_column($rows, 'unit_name'));

        $this->assertNull($grid['error']);
        $this->assertSame(['armcom', 'armsolar'], array_column($grid['units'], 'unit_name'));
        $this->assertSame(count($grid['units']), $grid['count']);
    }

    public function test_a_game_without_sides_can_still_show_retired_units(): void
    {
        $rows = array_map(fn ($row) => [...$row, 'faction_key' => null], self::ROWS);
        $grid = $this->grid($rows, ['retired' => '1'], array_column($rows, 'unit_name'));

        $this->assertNull($grid['error']);
        $this->assertSame(['armbrawl', 'armcom', 'armsolar'], array_column($grid['units'], 'unit_name'));
        $this->assertSame(count($rows), $grid['count']);
    }

    public function test_a_random_option_alone_does_not_count_as_a_playable_side(): void
    {
        $grid = $this->grid(self::ROWS, [], ['armcom', 'armsolar'], [['key' => 'random', 'name' => 'Random']]);

        $this->assertNull($grid['error']);
        $this->assertSame(['armcom', 'armsolar'], array_column($grid['units'], 'unit_name'));
        $this->assertSame(count($grid['units']), $grid['count']);
    }

    public function test_a_game_with_a_side_still_excludes_units_before_counting(): void
    {
        $grid = $this->grid(self::ROWS, [], ['armsolar'], [['key' => 'arm', 'name' => 'Arm']]);

        $this->assertNull($grid['error']);
        $this->assertSame(['armcom'], array_column($grid['units'], 'unit_name'));
        $this->assertSame(count($grid['units']), $grid['count']);
    }

    public function test_a_page_is_forty_eight_units_and_the_count_is_the_whole_game(): void
    {
        $rows = array_map(fn ($i) => ['unit_name' => sprintf('unit%03d', $i), 'full_name' => null, 'faction_key' => null, 'removed_at' => null], range(1, 60));
        $grid = $this->grid($rows, ['page' => '2']);

        $this->assertSame(60, $grid['count']);
        $this->assertCount(12, $grid['units']);
        $this->assertSame('unit049', $grid['units'][0]['unit_name']);
    }

    public function test_a_page_past_the_end_is_an_empty_page_with_the_real_count(): void
    {
        $grid = $this->grid(self::ROWS, ['page' => '5']);

        $this->assertNull($grid['error']);
        $this->assertSame([], $grid['units']);
        $this->assertSame(2, $grid['count']);
    }

    public function test_a_failed_grid_read_reports_the_error(): void
    {
        $grid = $this->withBrokenDatabase(fn () => Units::loadUnitGrid($this->client, 'BA', Units::parseUnitGridFilters([])));

        $this->assertSame([], $grid['units']);
        $this->assertSame(0, $grid['count']);
        $this->assertNotNull($grid['error']);
    }

    private const CATALOG = [
        ['unit_name' => 'armcom', 'build_options' => ['armsolar'], 'removed_at' => null],
        ['unit_name' => 'armsolar', 'build_options' => [], 'removed_at' => null],
        ['unit_name' => 'armfark', 'build_options' => [], 'removed_at' => null],
        ['unit_name' => 'oldref', 'build_options' => [], 'removed_at' => '2026-01-01'],
    ];

    private function catalog(array $rows, array $startUnits, string $shortname = 'BA'): void
    {
        $this->hold($rows, $shortname, ['start_units' => $startUnits]);
    }

    public function test_a_unit_nobody_builds_and_no_start_unit_heads_is_a_ghost(): void
    {
        $this->catalog(self::CATALOG, ['armcom']);

        // armfark is alive but unreachable and unbuilt. oldref does not count, since it retired already.
        $this->assertSame(['armfark'], Units::unbuildableUnits($this->client, 'BA'));
    }

    public function test_a_start_unit_never_hides_however_lonely_it_is(): void
    {
        $this->catalog(self::CATALOG, ['armcom', 'ARMFARK']);

        $this->assertSame([], Units::unbuildableUnits($this->client, 'BA'));
    }

    public function test_a_game_reporting_no_build_options_at_all_hides_nothing(): void
    {
        // THIS had 39 units and not one build option, and this rule called 37 of them ghosts.
        $this->catalog([
            ['unit_name' => 'carrier', 'build_options' => [], 'removed_at' => null],
            ['unit_name' => 'dagger', 'build_options' => [], 'removed_at' => null],
            ['unit_name' => 'sword', 'build_options' => [], 'removed_at' => null],
        ], ['carrier'], 'THIS');

        $this->assertSame([], Units::unbuildableUnits($this->client, 'THIS'));
    }

    public function test_a_failed_catalog_read_hides_nothing(): void
    {
        $this->catalog(self::CATALOG, ['armcom']);

        $this->assertSame([], $this->withBrokenDatabase(fn () => Units::unbuildableUnits($this->client, 'BA')));
    }

    public function test_a_game_with_retired_units_keeps_the_toggle(): void
    {
        $this->hold([
            ...self::ROWS,
            ['unit_name' => 'a', 'removed_at' => '2026-01-01'],
            ['unit_name' => 'b', 'removed_at' => '2026-01-01'],
            ['unit_name' => 'c', 'removed_at' => '2026-01-01'],
        ], 'SF');

        $this->assertTrue(Units::hasRetiredUnits($this->client, 'SF'));
    }

    public function test_a_game_that_has_never_retired_a_unit_loses_the_toggle(): void
    {
        $this->hold([self::ROWS[0], self::ROWS[1]], 'THIS');

        $this->assertFalse(Units::hasRetiredUnits($this->client, 'THIS'));
    }

    public function test_a_failed_count_leaves_the_toggle_where_it_is(): void
    {
        $this->assertTrue($this->withBrokenDatabase(fn () => Units::hasRetiredUnits($this->client, 'BA')));
    }

    private const MORPHING = [
        ['unit_name' => 'ArmCom1', 'morph_targets' => [['into' => 'armcom2']], 'removed_at' => null],
        ['unit_name' => 'armcom2', 'morph_targets' => [['into' => 'armcom3']], 'removed_at' => null],
        ['unit_name' => 'armcom3', 'morph_targets' => [], 'removed_at' => null],
        ['unit_name' => 'armsolar', 'morph_targets' => [], 'removed_at' => null],
    ];

    public function test_every_level_but_the_base_is_kept_off_the_grid(): void
    {
        $this->hold(self::MORPHING);

        // The stored spelling, because the exclusion is a `unit_name` filter that matches exactly.
        $this->assertSame(['armcom2', 'armcom3'], Units::morphedAwayUnits($this->client, 'BA'));
    }

    public function test_a_unit_that_turns_into_nothing_is_not_hidden_by_this(): void
    {
        $this->hold(self::MORPHING);

        $this->assertNotContains('armsolar', Units::morphedAwayUnits($this->client, 'BA'));
    }

    public function test_a_retired_level_does_not_head_the_group_the_grid_shows(): void
    {
        $this->hold([
            ['unit_name' => 'armcom1', 'morph_targets' => [['into' => 'armcom2']], 'removed_at' => '2026-01-01'],
            ['unit_name' => 'armcom2', 'morph_targets' => [['into' => 'armcom3']], 'removed_at' => null],
            ['unit_name' => 'armcom3', 'morph_targets' => [], 'removed_at' => null],
        ]);

        $this->assertSame(['armcom3'], Units::morphedAwayUnits($this->client, 'BA'));
    }

    public function test_a_chain_split_across_the_row_cap_is_still_one_chain(): void
    {
        // Fillers sort before the chain, so its base is the last row of the first
        // response and its next level is the first row of the second.
        $filler = array_map(fn ($i) => ['unit_name' => sprintf('aaa%04d', $i), 'morph_targets' => [], 'removed_at' => null], range(1, Rest::MAX_ROWS - 1));
        $this->hold([
            ['unit_name' => 'armcom1', 'morph_targets' => [['into' => 'armcom2']], 'removed_at' => null],
            ['unit_name' => 'armcom2', 'morph_targets' => [], 'removed_at' => null],
            ...$filler,
        ]);

        $this->assertSame(['armcom2'], Units::morphedAwayUnits($this->client, 'BA'));
    }

    public function test_a_failed_morph_read_hides_nothing(): void
    {
        $this->assertSame([], $this->withBrokenDatabase(fn () => Units::morphedAwayUnits($this->client, 'BA')));
    }

    private const REVISIONS = [
        ['version' => '2.0', 'full_name' => 'Commander', 'faction_key' => 'arm', 'build_options' => ['armsolar'], 'stats' => ['health' => 3000]],
        ['version' => '1.0', 'full_name' => 'Commander Mk I', 'faction_key' => 'arm', 'build_options' => [], 'stats' => ['health' => 2200]],
    ];

    private function revisioned(): void
    {
        $this->hold([[
            'unit_name' => 'armcom',
            'full_name' => 'Commander',
            'faction_key' => 'arm',
            'build_options' => ['armsolar'],
            'stats' => ['health' => 3000],
            'snippet' => null,
            'source_version' => '2.0',
            'removed_at' => null,
            'morph_targets' => [],
            'game_unit_revision' => self::REVISIONS,
        ]]);
        $this->insertReleases('BA', [
            ['version' => '1.0', 'last_seen_at' => '2026-01-01'],
            ['version' => '2.0', 'last_seen_at' => '2026-06-01'],
        ]);
        $this->insertFactions('BA', [['key' => 'arm', 'name' => 'Arm']]);
    }

    /** A unit's page, with the lists it shares with its game read straight from the database. */
    private function page(string $unit, ?string $version = null): ?array
    {
        return Units::loadUnitPage(
            $this->client,
            'BA',
            $unit,
            $version,
            Units::unitCatalog($this->client, 'BA'),
            fn (string $release) => Units::releaseCatalog($this->client, 'BA', $release),
            Units::gameFactions($this->client, 'BA'),
            array_map(fn (array $release) => $release['version'], Changes::loadGameReleases($this->client, 'BA') ?? []),
        );
    }

    public function test_asking_for_an_older_release_shows_what_that_release_said(): void
    {
        $this->revisioned();

        $page = $this->page('armcom', '1.0');

        $this->assertSame('1.0', $page['shown_version']);
        $this->assertSame('Commander Mk I', $page['full_name']);
        $this->assertSame(['health' => 2200], $page['stats']);
        $this->assertSame([], $page['build_options']);
    }

    public function test_a_release_the_hub_holds_no_revision_for_falls_back_to_current_facts(): void
    {
        $this->revisioned();

        $page = $this->page('armcom', '0.9');

        // An ordinary answer for a unit a later patch added, and the page says so rather than 404ing.
        $this->assertNull($page['shown_version']);
        $this->assertSame('Commander', $page['full_name']);
    }

    public function test_no_release_asked_for_is_current_facts(): void
    {
        $this->revisioned();

        $page = $this->page('armcom');

        $this->assertNull($page['shown_version']);
        $this->assertSame(['health' => 3000], $page['stats']);
        $this->assertSame('Arm', $page['faction_name']);
        $this->assertSame(['2.0', '1.0'], $page['versions']);
        $this->assertSame([['name' => 'armsolar', 'label' => 'armsolar']], $page['builds']);
        $this->assertSame([], $page['built_by']);
        $this->assertSame([], $page['stages']);
    }

    public function test_a_unit_the_game_does_not_hold_has_no_page(): void
    {
        $this->revisioned();

        $this->assertNull($this->page('nothere'));
    }

    public function test_a_failed_page_read_has_no_page(): void
    {
        $this->revisioned();

        $this->assertNull($this->withBrokenDatabase(fn () => $this->page('armcom')));
    }

    private const COMMANDER = [
        ['unit_name' => 'armcom1', 'full_name' => 'Commander', 'build_options' => ['armsolar'], 'stats' => ['health' => 3000, 'buildpower' => 100], 'morph_targets' => [['into' => 'armcom2', 'metal' => 600, 'time' => 30]], 'removed_at' => null],
        ['unit_name' => 'armcom2', 'full_name' => 'Commander, level 2', 'build_options' => ['armsolar', 'armvp'], 'stats' => ['health' => 4500, 'buildpower' => 100], 'morph_targets' => [['into' => 'armcom3', 'metal' => 1800]], 'removed_at' => null],
        ['unit_name' => 'armcom3', 'full_name' => 'Commander, level 3', 'build_options' => ['armsolar', 'armvp', 'armfus'], 'stats' => ['health' => 6000, 'buildpower' => 200], 'morph_targets' => [], 'removed_at' => null],
        ['unit_name' => 'armsolar', 'full_name' => 'Solar Collector', 'build_options' => [], 'stats' => [], 'morph_targets' => [], 'removed_at' => null],
        ['unit_name' => 'armvp', 'full_name' => 'Vehicle Plant', 'build_options' => [], 'stats' => [], 'morph_targets' => [], 'removed_at' => null],
        ['unit_name' => 'armfus', 'full_name' => 'Fusion Plant', 'build_options' => [], 'stats' => [], 'morph_targets' => [], 'removed_at' => null],
    ];

    private function stages(string $unit, ?array $rows = null, ?string $version = null): array
    {
        $this->hold($rows ?? self::COMMANDER);

        return Units::loadUnitStages(
            $this->client,
            'BA',
            $unit,
            $version,
            Units::unitCatalog($this->client, 'BA'),
            $version !== null ? Units::releaseCatalog($this->client, 'BA', $version) : null,
        );
    }

    public function test_a_levels_page_lists_every_stage_in_order_and_marks_the_one_being_shown(): void
    {
        $stages = $this->stages('armcom2')['stages'];

        $this->assertSame(['armcom1', 'armcom2', 'armcom3'], array_column($stages, 'unit_name'));
        $this->assertSame([false, true, false], array_column($stages, 'current'));
        $this->assertSame(['Commander', 'Commander, level 2', 'Commander, level 3'], array_column($stages, 'label'));
    }

    public function test_a_stage_says_what_it_unlocks_not_everything_it_can_build(): void
    {
        $stages = $this->stages('armcom1')['stages'];
        $unlocks = array_combine(
            array_column($stages, 'unit_name'),
            array_map(fn ($stage) => array_column($stage['unlocks'], 'name'), $stages),
        );

        // The base has no level before it, so it unlocks nothing.
        $this->assertSame([], $unlocks['armcom1']);
        $this->assertSame(['armvp'], $unlocks['armcom2']);
        $this->assertSame(['armfus'], $unlocks['armcom3']);
    }

    public function test_an_unlocked_unit_is_named_as_the_catalog_names_it(): void
    {
        $stages = $this->stages('armcom1')['stages'];

        $this->assertSame([['name' => 'armvp', 'label' => 'Vehicle Plant']], $stages[1]['unlocks']);
    }

    public function test_how_you_get_to_a_stage_rides_along_in_the_games_own_words(): void
    {
        $stages = $this->stages('armcom1')['stages'];

        $this->assertNull($stages[0]['from']);
        $this->assertSame([], $stages[0]['conditions']);
        $this->assertSame('armcom1', $stages[1]['from']);
        $this->assertSame(['metal' => 600, 'time' => 30], $stages[1]['conditions']);
        $this->assertSame(['metal' => 1800], $stages[2]['conditions']);
    }

    public function test_the_stats_run_across_the_stages_with_the_rows_that_move_marked(): void
    {
        $rows = [];
        foreach ($this->stages('armcom1')['stage_stats'] as $row) {
            $rows[$row['key']] = $row;
        }

        $this->assertSame(['3,000', '4,500', '6,000'], $rows['health']['values']);
        $this->assertTrue($rows['health']['changed']);
        $this->assertSame('Health', $rows['health']['label']);
        // Build power is the same at levels one and two and different at three, so the row still moves.
        $this->assertSame(['100', '100', '200'], $rows['buildpower']['values']);
        $this->assertTrue($rows['buildpower']['changed']);
    }

    public function test_a_stat_that_holds_still_across_every_stage_is_not_marked_as_moving(): void
    {
        $flat = self::COMMANDER;
        foreach ([0, 1, 2] as $i) {
            $flat[$i]['stats'] = ['health' => 3000];
        }

        $row = $this->stages('armcom1', $flat)['stage_stats'][0];

        $this->assertSame('health', $row['key']);
        $this->assertFalse($row['changed']);
    }

    public function test_a_stat_that_is_a_list_of_records_is_left_for_the_stages_own_page(): void
    {
        $weapons = self::COMMANDER;
        $weapons[0]['stats'] = ['health' => 1, 'weapons' => [['range' => 300]]];

        $keys = array_column($this->stages('armcom1', $weapons)['stage_stats'], 'key');

        $this->assertContains('health', $keys);
        $this->assertNotContains('weapons', $keys);
    }

    public function test_a_unit_that_turns_into_nothing_gets_no_strip_at_all(): void
    {
        $this->assertSame(['stages' => [], 'stage_stats' => []], $this->stages('armsolar'));
    }

    public function test_a_release_groups_and_reads_stages_from_its_own_revisions(): void
    {
        $rows = array_map(fn ($row) => [...$row, 'game_unit_revision' => [[
            'version' => '2.0',
            'full_name' => $row['full_name'].' v2',
            'build_options' => $row['build_options'],
            'stats' => $row['stats'],
            'morph_targets' => $row['morph_targets'],
        ]]], self::COMMANDER);
        // The release has no record of level three.
        $rows[2]['game_unit_revision'] = [];

        $stages = $this->stages('armcom1', $rows, '2.0')['stages'];

        // Level three has no record in the release, so its label falls back to the def key.
        $this->assertSame(['armcom1', 'armcom2', 'armcom3'], array_column($stages, 'unit_name'));
        $this->assertSame(['Commander v2', 'Commander, level 2 v2', 'armcom3'], array_column($stages, 'label'));
        $this->assertSame([true, true, false], array_column($stages, 'found'));
    }

    private const BUILDERS = [
        [
            'unit_name' => 'armlab', 'full_name' => 'Kbot Lab', 'removed_at' => null, 'build_options' => ['armck', 'armpw'],
            'game_unit_revision' => [
                ['version' => '1.0', 'full_name' => 'Kbot Factory', 'build_options' => ['armck']],
                ['version' => '2.0', 'full_name' => 'Kbot Lab', 'build_options' => ['armck', 'armpw']],
            ],
        ],
        [
            'unit_name' => 'armcom', 'full_name' => 'Commander', 'removed_at' => null, 'build_options' => ['armlab', 'armsolar'],
            'game_unit_revision' => [['version' => '2.0', 'full_name' => 'Commander', 'build_options' => ['armlab']]],
        ],
        [
            'unit_name' => 'armshed', 'full_name' => 'Kbot Shed', 'removed_at' => '2026-01-01', 'build_options' => ['armck'],
            'game_unit_revision' => [['version' => '1.0', 'full_name' => 'Kbot Shed', 'build_options' => ['armck']]],
        ],
    ];

    public function test_a_units_builders_are_the_units_holding_it_as_a_build_option(): void
    {
        $this->hold(self::BUILDERS);

        $this->assertSame([['name' => 'armcom', 'label' => 'Commander']], Units::unitBuilders('armlab', Units::unitCatalog($this->client, 'BA')));
    }

    public function test_a_retired_builder_is_not_a_live_path_to_a_unit(): void
    {
        $this->hold(self::BUILDERS);

        // armshed builds armck too, but it retired, so only the lab counts.
        $this->assertSame([['name' => 'armlab', 'label' => 'Kbot Lab']], Units::unitBuilders('armck', Units::unitCatalog($this->client, 'BA')));
    }

    public function test_a_release_answers_with_that_releases_builders_under_that_releases_names(): void
    {
        $this->hold(self::BUILDERS);

        // In 1.0 the lab was called a factory and did not build armpw yet, and it had not retired, so the shed still counts.
        $this->assertSame(
            [['name' => 'armlab', 'label' => 'Kbot Factory'], ['name' => 'armshed', 'label' => 'Kbot Shed']],
            Units::unitBuilders('armck', Units::releaseCatalog($this->client, 'BA', '1.0')),
        );
        $this->assertSame([], Units::unitBuilders('armpw', Units::releaseCatalog($this->client, 'BA', '1.0')));
    }

    public function test_a_builder_read_that_fails_answers_with_nothing_rather_than_taking_the_page_down(): void
    {
        $this->hold(self::BUILDERS);

        $this->assertSame([], $this->withBrokenDatabase(fn () => Units::unitBuilders('armlab', Units::unitCatalog($this->client, 'BA'))));
    }

    public function test_the_random_side_hides_from_every_faction_list(): void
    {
        $this->insertGame('BA');
        $this->insertFactions('BA', [
            ['key' => 'arm', 'name' => 'Arm'],
            ['key' => 'random', 'name' => 'Trolls'],
            ['key' => 'core', 'name' => 'Random'],
        ]);

        $this->assertSame([['key' => 'arm', 'name' => 'Arm']], Units::gameFactions($this->client, 'BA'));
    }

    public function test_a_failed_faction_read_is_no_factions(): void
    {
        $this->assertSame([], $this->withBrokenDatabase(fn () => Units::gameFactions($this->client, 'BA')));
    }

    public function test_unit_name_labels_are_keyed_lower_cased_and_fall_back_to_the_name(): void
    {
        $this->hold([
            ['unit_name' => 'ArmCom', 'full_name' => 'Commander'],
            ['unit_name' => 'armmex', 'full_name' => null],
        ]);

        $this->assertSame([
            'armcom' => ['name' => 'ArmCom', 'label' => 'Commander'],
            'armmex' => ['name' => 'armmex', 'label' => 'armmex'],
        ], Units::unitNameLabels($this->client, 'BA'));
    }

    public function test_a_failed_unit_name_read_is_null_rather_than_no_units(): void
    {
        $this->assertNull($this->withBrokenDatabase(fn () => Units::unitNameLabels($this->client, 'BA')));
    }

    public function test_unit_roles_key_each_unit_lower_cased_and_leave_out_the_ones_with_no_role(): void
    {
        $this->hold([
            ['unit_name' => 'ArmCK', 'build_options' => ['armsolar']],
            ['unit_name' => 'armllt', 'stats' => ['weapons' => [['range' => 430]]]],
            ['unit_name' => 'armwin', 'stats' => ['windGenerator' => 25]],
            ['unit_name' => 'armmex'],
        ]);

        $this->assertEquals(['armck' => 'builder', 'armllt' => 'weapon', 'armwin' => 'energy'], Units::unitRoles($this->client, 'BA'));
    }

    public function test_a_failed_unit_roles_read_is_null_rather_than_no_roles(): void
    {
        $this->assertNull($this->withBrokenDatabase(fn () => Units::unitRoles($this->client, 'BA')));
    }

    public function test_the_roles_rule_orders_builder_then_weapon_then_energy(): void
    {
        $this->hold([
            ['unit_name' => 'a', 'stats' => ['builder' => true, 'weapons' => [['range' => 1]]]],
            ['unit_name' => 'b', 'stats' => ['weapons' => [['range' => 1]], 'energyMake' => 20]],
            ['unit_name' => 'c', 'stats' => ['energyUpkeep' => -5]],
            ['unit_name' => 'd', 'stats' => ['energyUpkeep' => 5]],
            ['unit_name' => 'e', 'stats' => ['tidalGenerator' => 1.5]],
        ]);

        $this->assertEquals(
            ['a' => 'builder', 'b' => 'weapon', 'c' => 'energy', 'e' => 'energy'],
            Units::unitRoles($this->client, 'BA'),
        );
    }

    public function test_a_comparison_reads_both_releases_and_marks_what_changed(): void
    {
        $this->hold([[
            'unit_name' => 'armcom',
            'game_unit_revision' => [
                ['version' => '1.0', 'full_name' => 'Commander Mk I', 'faction_key' => 'arm', 'build_options' => [], 'stats' => ['health' => 2200]],
                ['version' => '2.0', 'full_name' => 'Commander', 'faction_key' => 'arm', 'build_options' => ['armsolar'], 'stats' => ['health' => 3000, 'buildpower' => 100]],
            ],
        ]]);

        $comparison = Units::loadUnitComparison($this->client, 'BA', 'armcom', '1.0', '2.0');

        $this->assertSame('armcom', $comparison['unit_name']);
        $this->assertTrue($comparison['left']['found']);
        $this->assertSame('Commander Mk I', $comparison['left']['full_name']);
        $this->assertSame(['armsolar'], $comparison['right']['build_options']);
        $this->assertSame(
            [['health', '2,200', '3,000', true], ['buildpower', '-', '100', true]],
            array_map(fn ($row) => [$row['key'], $row['left'], $row['right'], $row['changed']], $comparison['rows']),
        );
    }

    public function test_a_release_without_a_revision_reads_as_not_recorded(): void
    {
        $this->hold([['unit_name' => 'armcom']]);

        $comparison = Units::loadUnitComparison($this->client, 'BA', 'armcom', '1.0', '2.0');

        $this->assertSame(
            ['version' => '1.0', 'found' => false, 'full_name' => null, 'faction_key' => null, 'build_options' => [], 'stats' => []],
            $comparison['left'],
        );
        $this->assertSame([], $comparison['rows']);
    }

    public function test_a_comparison_of_a_unit_the_game_does_not_hold_is_null(): void
    {
        $this->insertGame('BA');

        $this->assertNull(Units::loadUnitComparison($this->client, 'BA', 'nothere', '1.0', '2.0'));
    }

    public function test_a_units_renders_cover_every_angle_the_vocabulary_names(): void
    {
        $this->insertUnitPicture('BA', 'armcom', 'render:top');
        $this->insertUnitPicture('BA', 'armcom', 'render:side');

        $renders = Units::unitRenders($this->client, 'BA', 'armcom');

        $this->assertSame(Asset::unitRenderAngles(), array_column($renders, 'angle'));
    }

    public function test_every_angle_resolves_in_one_read_rather_than_one_each(): void
    {
        DB::enableQueryLog();

        Units::unitRenders($this->client, 'BA', 'armcom');

        $reads = array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'from "asset"') || str_contains($query['query'], 'from `asset`'));
        // One for approved pictures and one for those in the queue, however many angles there are.
        $this->assertCount(2, $reads);
    }

    public function test_an_angle_the_hub_holds_is_served_and_one_it_does_not_is_a_placeholder(): void
    {
        $this->insertUnitPicture('BA', 'armcom', 'render:top');
        $this->insertUnitPicture('BA', 'armcom', 'render:side');

        $by = [];
        foreach (Units::unitRenders($this->client, 'BA', 'armcom') as $entry) {
            $by[$entry['angle']] = $entry['asset'];
        }

        $this->assertSame('static', $by['side']['from']);
        $this->assertSame('placeholder', $by['front']['from']);
    }

    public function test_buildpics_are_keyed_by_unit_name_and_a_missing_one_is_a_placeholder(): void
    {
        $this->insertUnitPicture('BA', 'armcom', 'buildpic');

        $pictures = Units::unitBuildpics($this->client, 'BA', [['unit_name' => 'armcom'], ['unit_name' => 'armsolar']]);

        $this->assertSame(['armcom', 'armsolar'], array_keys($pictures));
        $this->assertSame('static', $pictures['armcom']['from']);
        $this->assertSame('placeholder', $pictures['armsolar']['from']);
        $this->assertSame('static', Units::unitBuildpic($this->client, 'BA', 'armcom')['from']);
    }
}
