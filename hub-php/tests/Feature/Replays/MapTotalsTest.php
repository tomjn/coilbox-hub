<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\MapTotals;
use App\Domain\Replays\ReplayAnalyses;
use App\Domain\Replays\ReplayListing;
use App\Domain\Replays\StartAreas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Concerns\ChecksReplays;
use Tests\Concerns\SeedsRecordedFactions;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * The totals on each map's page (#669), from the real SplinterFaction replay on
 * Tumult and its analysis, both put through the real checks. A second match on
 * the map is the first's rows under another game id, listed the real way.
 */
class MapTotalsTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;
    use SeedsRecordedFactions;

    private const SECOND = 'ffffffffffffffffffffffffffffffff';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'https://hub.test',
            'hub.mirrors.secret_key' => self::fixtureKeys()['hub_secret_key'], 'hub.mirrors.next_secret_key' => '',
        ]);
        $this->replayMirror();
        Queue::fake();
        $this->catalogue();
    }

    /** The catalogue's Tumult, 7168 elmos square, with a minimap and a licence to show it. */
    private function catalogue(): void
    {
        $now = '2026-10-01 10:00:00.000000';
        DB::table('map')->insert([
            'id' => 'aaaaaaaa-0000-4000-8000-000000000001', 'map_name' => 'Tumult', 'slug' => 'tumult', 'display_name' => 'Tumult',
            'width_elmos' => 7168, 'height_elmos' => 7168, 'world_height_min' => 0.0, 'world_height_max' => 100.0,
            'appearance' => '{}', 'curated_tags' => '[]', 'source_hash' => 'h', 'source_archive' => 'tumult',
            'catalog_version' => 1, 'facts_digest' => 'd', 'seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('asset_licence')->insert([
            'id' => 'bbbbbbbb-0000-4000-8000-000000000001', 'all_maps' => true, 'checked_at' => $now, 'checked_by' => 'test',
            'redistribute_extracted' => 'allowed', 'redistribute_rendered' => 'allowed', 'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function listed(): void
    {
        $this->uploaded(self::SF, 'sf-tumult', self::summary('sf-tumult'), 'Player');
        $this->check(self::SF);
        $this->assertSame('listed', DB::table('replay')->where('game_id', self::SF)->value('state'));
    }

    /** Another match on the map: the same starts, nobody won, 100 seconds long. */
    private function second(): void
    {
        $replay = (array) DB::table('replay')->where('game_id', self::SF)->first();
        DB::table('replay')->insert(['game_id' => self::SECOND, 'state' => 'checking', 'sha256' => str_repeat('e', 64), 'duration' => 100, 'winners' => '[]'] + $replay);
        foreach (DB::table('replay_team')->where('game_id', self::SF)->get() as $team) {
            DB::table('replay_team')->insert(['game_id' => self::SECOND, 'won' => false] + (array) $team);
        }
        $this->assertTrue(ReplayListing::publish(self::SECOND));
    }

    /**
     * Another match on the map with its own players: [faction, ally team, won, kind].
     *
     * @param  list<array{0: ?string, 1: int, 2: bool, 3?: string}>  $seats
     * @param  array<string, mixed>  $replay
     */
    private function match(string $gameId, array $seats, array $replay = []): void
    {
        $first = (array) DB::table('replay')->where('game_id', self::SF)->first();
        $winners = array_values(array_unique(array_column(array_filter($seats, fn ($s) => $s[2]), 1)));
        DB::table('replay')->insert($replay + ['game_id' => $gameId, 'state' => 'checking', 'sha256' => hash('sha256', $gameId), 'winners' => json_encode($winners)] + $first);
        foreach ($seats as $number => $seat) {
            DB::table('replay_player')->insert(['game_id' => $gameId, 'kind' => $seat[3] ?? 'player', 'number' => $number, 'name' => 'P'.$number,
                'team' => $number, 'ally_team' => $seat[1], 'faction' => $seat[0], 'won' => $seat[2]]);
        }
        $this->assertTrue(ReplayListing::publish($gameId));
    }

    private function page(): array
    {
        return MapTotals::page('tumult', 'Tumult', ['width_elmos' => 7168, 'height_elmos' => 7168], []);
    }

    private function analyse(): string
    {
        $events = file_get_contents(base_path('tests/Fixtures/replays/sf-tumult.events.jsonl'));
        $id = DB::table('replay_analysis_submission')->insertGetId([
            'game_id' => self::SF, 'user_id' => self::USER, 'logger_version' => 6, 'sha256' => hash('sha256', $events),
            'size' => strlen($events), 'events' => $events, 'state' => 'checking', 'sent_at' => '2026-11-26 10:00:00.000000',
        ]);

        return ReplayAnalyses::check($id);
    }

    /** @return array<string, array{replays: int, sum: int}> */
    private function totals(): array
    {
        $out = [];
        foreach (DB::table('replay_map_total')->where('map', 'Tumult')->get() as $row) {
            $out[$row->layer] = ['replays' => (int) $row->replays, 'sum' => array_sum(array_column(json_decode($row->cells, true), 1))];
        }
        ksort($out);

        return $out;
    }

    private function snapshot(): array
    {
        return DB::table('replay_map_total')->orderBy('map')->orderBy('layer')->get(['map', 'layer', 'replays', 'cells'])->map(fn ($r) => (array) $r)->all();
    }

    private function orders(): int
    {
        return array_sum(array_column(json_decode(DB::table('replay')->where('game_id', self::SF)->value('order_heat'), true)['cells'], 1));
    }

    public function test_a_replay_that_passes_its_check_is_added(): void
    {
        $this->listed();

        $share = DB::table('replay_map_share')->where('game_id', self::SF)->first();
        $this->assertSame('Tumult', $share->map);
        $this->assertSame((int) DB::table('replay')->value('duration'), (int) $share->duration);
        $this->assertCount(DB::table('replay_team')->whereNotNull('start_x')->count(), json_decode($share->starts, true));
        $this->assertGreaterThan(0, $this->orders());
        $this->assertSame(['orders' => ['replays' => 1, 'sum' => $this->orders()]], $this->totals());
    }

    public function test_adding_and_removing_replays_keeps_the_totals_right(): void
    {
        $this->listed();
        $one = $this->snapshot();
        $orders = $this->orders();

        $this->second();
        $this->assertSame(['orders' => ['replays' => 2, 'sum' => 2 * $orders]], $this->totals());

        $this->assertTrue(ReplayListing::remove(self::SECOND, 'rights'));
        $this->assertSame($one, $this->snapshot());
        $this->assertSame([self::SF], DB::table('replay_map_share')->pluck('game_id')->all());

        $this->assertTrue(ReplayListing::remove(self::SF, 'rights'));
        $this->assertSame([], $this->snapshot());
        $this->assertSame(0, DB::table('replay_map_share')->count());
    }

    public function test_counting_a_replay_again_adds_nothing(): void
    {
        $this->listed();
        $once = $this->snapshot();

        MapTotals::refresh(self::SF);
        MapTotals::refresh(self::SF);

        $this->assertSame($once, $this->snapshot());
    }

    public function test_an_analysis_adds_deaths_and_damage_and_a_newer_one_swaps_them(): void
    {
        $this->listed();
        $this->second();
        $this->assertSame('kept', $this->analyse());

        $expected = [
            'damage' => ['replays' => 1, 'sum' => 9038 + 158 + 158],
            'deaths' => ['replays' => 1, 'sum' => 7],
            'orders' => ['replays' => 2, 'sum' => 2 * $this->orders()],
        ];
        $this->assertSame($expected, $this->totals());

        // A run from a newer logger replaces the kept one, with the same match's figures.
        DB::table('replay_analysis')->update(['logger_version' => 5]);
        $this->assertSame('kept', $this->analyse());
        $this->assertSame($expected, $this->totals());

        // Working the facts out again counts them once too.
        ReplayAnalyses::writeFacts(self::SF);
        $this->assertSame($expected, $this->totals());

        ReplayListing::remove(self::SF, 'rights');
        $this->assertSame(['orders' => ['replays' => 1, 'sum' => $this->orders()]], $this->totals());
    }

    public function test_changed_facts_swap_the_replays_share(): void
    {
        $this->listed();
        $this->second();
        $heat = json_decode(DB::table('replay')->where('game_id', self::SF)->value('order_heat'), true);
        DB::table('replay')->where('game_id', self::SF)->update(['order_heat' => json_encode(['cells' => [[5, 3]]] + $heat)]);

        MapTotals::refresh(self::SF);

        $other = array_sum(array_column(json_decode(DB::table('replay')->where('game_id', self::SECOND)->value('order_heat'), true)['cells'], 1));
        $this->assertSame(['orders' => ['replays' => 2, 'sum' => $other + 3]], $this->totals());
    }

    public function test_the_command_counts_replays_listed_before_the_totals_and_drops_removed_ones(): void
    {
        $this->listed();
        $counted = $this->snapshot();
        DB::table('replay_map_share')->delete();
        DB::table('replay_map_total')->delete();

        $this->artisan('replays:map-totals --dry-run')->expectsOutput(self::SF)->expectsOutput('Would count 1 replay.')->assertOk();
        $this->assertSame([], $this->snapshot());

        $this->artisan('replays:map-totals')->expectsOutput('Counted 1 replay.')->assertOk();
        $this->assertSame($counted, $this->snapshot());
        $this->artisan('replays:map-totals')->expectsOutput('Counted 0 replays.')->assertOk();

        // A replay that stopped being listed without being taken out.
        DB::table('replay')->update(['state' => 'removed']);
        $this->artisan('replays:map-totals')->expectsOutput('Counted 1 replay.')->assertOk();
        $this->assertSame([], $this->snapshot());
    }

    public function test_the_map_page_shows_the_figures_with_the_replays_behind_each(): void
    {
        $this->listed();
        $this->second();
        $this->analyse();
        // The fixture's player made no faction pick.
        DB::table('replay_player')->where('game_id', self::SF)->where('kind', 'player')->update(['faction' => 'Fed']);
        MapTotals::refresh(self::SF);

        $this->get('/map/tumult')->assertOk()
            ->assertSee('From 2 replays.')
            ->assertSee('Figures last worked out')
            ->assertSee('Where it is played')
            ->assertSee('Start areas (2 replays)')
            ->assertSee('Order density (2 replays)')
            ->assertSee('Deaths (1 replay)')
            ->assertSee('Damage dealt (1 replay)')
            ->assertSee('/map/tumult/heat.png?v=', false)
            ->assertSee('from 2 replays')
            ->assertSee('Won 1 of 1, and 1 with no result')
            ->assertSee('Won 0 of 1, and 1 with no result')
            // Two replays for two areas: open, with the shared count said once instead of a From column.
            ->assertSee('2 start areas.')
            ->assertDontSee('>From</th>', false)
            ->assertDontSee('This match set no start boxes.');
        $this->assertMatchesRegularExpression('#<h3[^>]*>Start areas</h3>\s*<details class="group[^"]*"\s+open\s*>#', $this->get('/map/tumult')->getContent());
        // The milestone times after them have no catalogue game here, so only they say No data.
        $this->assertStringNotContainsString('No data', strstr($this->get('/map/tumult')->getContent(), 'When milestones are reached', true));
        $this->get('/map/tumult?heat=deaths')->assertOk()
            ->assertSee('/map/tumult/heat.png?layer=deaths&amp;v=', false)
            ->assertSee('Where units died')
            ->assertSee('of one spot, from 1 analysed of 2 replays');

        foreach (['', '?layer=deaths', '?layer=damage'] as $query) {
            $this->get('/map/tumult/heat.png'.$query)->assertOk()->assertHeader('Content-Type', 'image/png');
        }
        $this->get('/map/tumult/heat.png?layer=none')->assertNotFound();
    }

    public function test_a_map_with_no_replays_shows_none_of_it(): void
    {
        $this->get('/map/tumult')->assertOk()
            ->assertDontSee('Replays</h2>', false)
            ->assertDontSee('Where it is played')
            ->assertDontSee('Start areas')
            ->assertDontSee('Team sizes')
            ->assertDontSee('Win rate by faction')
            ->assertDontSee('heat.png', false);
        $this->get('/map/tumult/heat.png')->assertNotFound();

        $this->listed();
        ReplayListing::remove(self::SF, 'rights');

        $this->get('/map/tumult')->assertOk()->assertDontSee('Where it is played')->assertDontSee('heat.png', false);
        $this->get('/map/tumult/heat.png')->assertNotFound();
    }

    public function test_a_section_with_no_replays_behind_it_says_no_data(): void
    {
        $this->listed();

        // Nothing analysed, so nothing says where units died or what was damaged.
        $this->get('/map/tumult')->assertOk()->assertSeeInOrder(['Where it is played', 'Deaths and damage dealt', 'No data', 'Start areas']);

        DB::table('replay_map_share')->update(['starts' => '[]']);
        $this->get('/map/tumult')->assertOk()->assertSeeInOrder(['Start areas', 'No data']);
    }

    public function test_each_start_area_says_its_replays_unless_every_replay_had_it(): void
    {
        $this->listed();
        $this->second();
        // Two areas, each started in by one replay of the two.
        DB::table('replay_map_share')->where('game_id', self::SF)->update(['starts' => '[[1000,1000,true]]']);
        DB::table('replay_map_share')->where('game_id', self::SECOND)->update(['starts' => '[[6000,6000,false]]']);

        $this->get('/map/tumult')->assertOk()->assertSee('>From</th>', false)->assertSeeInOrder(['Start areas', '1 replay', '1 replay', 'From 2 replays.']);
    }

    public function test_the_figures_say_when_they_were_last_worked_out(): void
    {
        $this->travelTo('2026-11-20 10:00:00');
        $this->listed();
        $this->travelTo('2026-11-22 10:00:00');
        $this->second();
        $worked = fn () => MapTotals::page('tumult', 'Tumult', ['width_elmos' => 7168, 'height_elmos' => 7168], [])['worked_out_at'];
        $this->assertStringStartsWith('2026-11-22 10:00:00', $worked());

        $this->travelTo('2026-11-25 10:00:00');
        ReplayListing::remove(self::SECOND, 'rights');
        $this->assertStringStartsWith('2026-11-25 10:00:00', $worked());
    }

    /** Two against two. */
    private const PAIRS = [['Fed', 0, true], ['Fed', 0, true], ['Loz', 1, false], ['Loz', 1, false]];

    public function test_team_sizes_are_listed_with_the_most_common_first(): void
    {
        // The fixture is one player against one AI.
        $this->listed();
        $this->match(str_repeat('a', 32), self::PAIRS);
        $this->match(str_repeat('b', 32), self::PAIRS);

        $this->assertSame([['size' => '2 v 2', 'replays' => 2], ['size' => '1 v 1', 'replays' => 1]], $this->page()['sizes']);
        $this->get('/map/tumult')->assertOk()
            ->assertSeeInOrder(['Team sizes', 'Mostly 2 v 2: 67% of 3 replays', '>2 v 2</th>', '>1 v 1</th>', 'From 3 replays.'], false);

        ReplayListing::remove(str_repeat('b', 32), 'rights');
        // Level, so neither is named the most common.
        $this->get('/map/tumult')->assertOk()->assertSee('2 v 2')->assertDontSee('Mostly')->assertDontSee('Most often');
    }

    public function test_a_size_ahead_of_the_rest_with_half_or_less_is_the_most_frequent(): void
    {
        $this->listed();
        $this->match(str_repeat('a', 32), [['Fed', 0, true], ['Loz', 1, false]]);
        $this->match(str_repeat('b', 32), self::PAIRS);
        $this->match(str_repeat('c', 32), [['Fed', 0, true], ['Loz', 1, false], ['Loz', 2, false]]);

        $this->get('/map/tumult')->assertOk()->assertSee('Most often 1 v 1: 50% of 4 replays')->assertSee('1 v 1 v 1');
    }

    public function test_each_share_keeps_how_many_sides_played_and_the_largest(): void
    {
        $this->listed();
        $this->match(str_repeat('a', 32), [['Fed', 0, true], ['Fed', 0, true], ['Loz', 1, false]]);
        $this->match(str_repeat('b', 32), [['Fed', 0, true], ['Loz', 1, false], ['Loz', 2, false, 'ai']]);
        $this->match(str_repeat('c', 32), [['Fed', 0, false, 'spectator']]);

        $kept = DB::table('replay_map_share')->get()
            ->mapWithKeys(fn ($s) => [$s->game_id => array_map(fn ($n) => $n === null ? null : (int) $n, [$s->sides, $s->largest_side])])->all();
        $this->assertEquals(
            [self::SF => [2, 1], str_repeat('a', 32) => [2, 2], str_repeat('b', 32) => [3, 1], str_repeat('c', 32) => [null, null]],
            $kept,
        );
    }

    public function test_win_rate_by_faction_counts_the_players_on_this_map(): void
    {
        $this->listed();
        $this->match(str_repeat('a', 32), [['Fed', 0, true], ['Loz', 1, false]]);
        $this->match(str_repeat('b', 32), [['Fed', 0, false], ['Loz', 1, false], [null, 1, false]]);
        $this->match(str_repeat('c', 32), [['Fed', 0, true], ['Loz', 1, false]], ['map' => 'Elsewhere']);

        $game = DB::table('replay')->where('game_id', self::SF)->value('game');
        $this->assertSame([[
            'game' => $game, 'from' => 3,
            'rows' => [
                ['name' => 'Fed', 'decided' => 1, 'won' => 1, 'undecided' => 1, 'replays' => 2],
                ['name' => 'Loz', 'decided' => 1, 'won' => 0, 'undecided' => 1, 'replays' => 2],
            ],
            // The first replay's player made no pick, nor did one in the second match.
            'unknown' => ['players' => 2, 'replays' => 2],
        ]], $this->page()['factions']);
        $this->get('/map/tumult')->assertOk()
            ->assertSeeInOrder(['Win rate by faction', 'Fed', '100% (1 of 1)', 'Loz', '0% (0 of 1)', 'From 3 replays.', '2 players in 2 replays had no known faction and are left out.'])
            ->assertSee('Factions count human players only.');
    }

    public function test_a_start_unit_counts_under_its_faction_and_an_unknown_value_still_shows(): void
    {
        $this->listed();
        $game = DB::table('replay')->where('game_id', self::SF)->value('game');
        $this->seedRecordedFactions($game);
        $this->match(str_repeat('a', 32), [['legcom', 0, true], ['Legion', 1, false]]);
        $this->match(str_repeat('b', 32), [['legcom', 0, true], ['Fed', 1, false]]);
        // Both spellings of Legion in one match, and a value nothing places.
        $this->match(str_repeat('c', 32), [['Legion', 0, true], ['legcom', 0, true], ['Fed', 1, false], ['mystery', 1, false]]);

        $rows = array_column($this->page()['factions'][0]['rows'], null, 'name');
        $this->assertEqualsCanonicalizing(['Legion', 'Fed', 'mystery'], array_keys($rows));
        // [decided, won, undecided, replays]: Legion's five players are in three replays, not four.
        $this->assertSame([5, 4, 0, 3], [$rows['Legion']['decided'], $rows['Legion']['won'], $rows['Legion']['undecided'], $rows['Legion']['replays']]);
        $this->assertSame([2, 0, 0, 2], [$rows['Fed']['decided'], $rows['Fed']['won'], $rows['Fed']['undecided'], $rows['Fed']['replays']]);
        $this->assertSame([1, 0, 0, 1], [$rows['mystery']['decided'], $rows['mystery']['won'], $rows['mystery']['undecided'], $rows['mystery']['replays']]);
        $this->get('/map/tumult')->assertOk()->assertSee('Legion')->assertSee('mystery')->assertDontSee('legcom');
    }

    public function test_the_factions_are_read_once_for_a_map_played_in_two_games(): void
    {
        $this->listed();
        $game = DB::table('replay')->where('game_id', self::SF)->value('game');
        $this->seedRecordedFactions($game);
        $this->match(str_repeat('a', 32), [['legcom', 0, true], ['Legion', 1, false]]);
        $this->match(str_repeat('b', 32), [['legcom', 0, true], ['Legion', 1, false]], ['game' => 'Other Game']);

        $this->assertSame(1, $this->factionReads(fn () => $this->page()));
    }

    public function test_a_map_played_in_two_games_shows_each_games_factions_apart(): void
    {
        $this->listed();
        $game = DB::table('replay')->where('game_id', self::SF)->value('game');
        $this->match(str_repeat('a', 32), [['Fed', 0, true], ['Loz', 1, false]], ['game' => 'Other Game']);
        $this->match(str_repeat('b', 32), [['Fed', 0, false], ['Loz', 1, true]], ['game' => 'Other Game']);

        $this->assertSame(['Other Game', $game], array_column($this->page()['factions'], 'game'));
        $this->get('/map/tumult')->assertOk()->assertSeeInOrder([
            'Win rate by faction in Other Game', '50% (1 of 2)', 'Win rate by faction in '.e($game), 'No data',
        ], false);
    }

    public function test_the_command_counts_shares_kept_before_team_sizes_and_factions(): void
    {
        $this->listed();
        $counted = (array) DB::table('replay_map_share')->first(['game', 'sides', 'largest_side', 'figures']);
        $totals = $this->snapshot();
        DB::table('replay_map_share')->update(['game' => null, 'sides' => null, 'largest_side' => null, 'figures' => null]);
        $this->get('/map/tumult')->assertOk()->assertSeeInOrder(['Team sizes', 'No data', 'Win rate by faction', 'No data']);

        $this->artisan('replays:map-totals')->expectsOutput('Counted 1 replay.')->assertOk();
        $this->assertSame($counted, (array) DB::table('replay_map_share')->first(['game', 'sides', 'largest_side', 'figures']));
        $this->assertSame($totals, $this->snapshot());
        $this->artisan('replays:map-totals')->expectsOutput('Counted 0 replays.')->assertOk();
    }

    public function test_starts_are_counted_at_declared_positions_and_otherwise_by_group(): void
    {
        $start = fn (string $game, float $x, float $z, ?bool $won) => ['game_id' => $game, 'x' => $x, 'z' => $z, 'won' => $won];
        $declared = [['x' => 1000, 'z' => 1000], ['x' => 3000, 'z' => 1000]];

        $areas = StartAreas::of([
            $start('a', 1100, 1000, true), $start('b', 900, 950, false), $start('c', 1000, 1000, null),
            // Outside both positions' reach of 1000 elmos, and within 1/32 of the map's side of each other.
            $start('a', 5000, 5000, false), $start('a', 5100, 5000, true),
            $start('b', 7000, 7000, true),
        ], $declared, 8192, 8192);

        $this->assertSame([
            ['number' => 1, 'declared' => true, 'x' => 1000.0, 'z' => 1000.0, 'taken' => 3, 'known' => 2, 'won' => 1, 'replays' => 3],
            ['number' => 3, 'declared' => false, 'x' => 5050.0, 'z' => 5000.0, 'taken' => 2, 'known' => 2, 'won' => 1, 'replays' => 1],
            ['number' => 4, 'declared' => false, 'x' => 7000.0, 'z' => 7000.0, 'taken' => 1, 'known' => 1, 'won' => 1, 'replays' => 1],
        ], $areas);
    }

    public function test_a_list_in_the_map_address_is_treated_as_missing(): void
    {
        $this->listed();
        $this->analyse();

        foreach (['heat', 'ms_area', 'ms_size', 'ms_faction', 'ms_for', 'ms_alone'] as $name) {
            $this->get('/map/tumult?'.$name.'[]=a')->assertOk();
            $this->get('/map/tumult?'.$name.'[0][]=a')->assertOk();
        }
        $this->get('/map/tumult/heat.png?layer[]=a')->assertOk()->assertHeader('Content-Type', 'image/png');
    }
}
