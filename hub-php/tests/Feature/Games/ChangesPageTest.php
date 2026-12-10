<?php

namespace Tests\Feature\Games;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\TestCase;

/** The release changes page, over the game catalogue in the database. */
class ChangesPageTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameCatalogue;

    /** Unit name => its id in `game_unit`. */
    private const UNIT_IDS = ['old' => 1, 'same' => 2, 'moved' => 3, 'new' => 4, 'gun' => 5, 'gun2' => 6];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
        $at = fn (string $time) => Carbon::parse($time)->utc()->format('Y-m-d H:i:s.u');
        DB::table('game')->insert($this->gameRow(self::GAME, 'tg', ['display_name' => 'Test Game']));
        DB::table('game_version')->insert([
            ['id' => 1, 'game_id' => self::GAME, 'version' => 'v1', 'first_seen_at' => $at('2026-01-01T00:00:00Z'), 'last_seen_at' => $at('2026-01-01T00:00:00Z'), 'reported_in_full' => true],
            ['id' => 2, 'game_id' => self::GAME, 'version' => 'v2', 'first_seen_at' => $at('2026-01-02T00:00:00Z'), 'last_seen_at' => $at('2026-01-02T00:00:00Z'), 'reported_in_full' => true],
            ['id' => 3, 'game_id' => self::GAME, 'version' => 'v3', 'first_seen_at' => $at('2026-01-03T00:00:00Z'), 'last_seen_at' => $at('2026-01-03T00:00:00Z'), 'reported_in_full' => true],
        ]);
        DB::table('game_faction')->insert([
            ['id' => 1, 'game_id' => self::GAME, 'key' => 'a', 'name' => 'Alpha', 'logo_path' => null, 'logo_hash' => null],
            ['id' => 2, 'game_id' => self::GAME, 'key' => 'b', 'name' => 'Beta', 'logo_path' => null, 'logo_hash' => null],
        ]);
        DB::table('game_unit')->insert(array_map(
            fn (string $name, int $id) => $this->unitRow($id, self::GAME, $name, ['full_name' => ['gun' => 'Gun', 'gun2' => 'Big gun'][$name] ?? null]),
            array_keys(self::UNIT_IDS),
            array_values(self::UNIT_IDS),
        ));
        $this->revision('v1', 'old', 'Old unit', 'a', ['gun']);
        $this->revision('v1', 'same', 'Same unit', 'a', []);
        $this->revision('v1', 'moved', 'Moved unit', 'a', ['gun'], ['hp' => 100]);
        $this->revision('v2', 'same', 'Same unit', 'a', []);
        $this->revision('v2', 'moved', 'Moved unit', 'b', ['gun', 'gun2'], ['hp' => 150]);
        $this->revision('v2', 'new', 'New unit', 'a', []);
    }

    private function revision(string $version, string $unit, string $name, string $faction, array $builds, array $stats = []): void
    {
        DB::table('game_unit_revision')->insert($this->revisionRow(DB::table('game_unit_revision')->count() + 1, self::UNIT_IDS[$unit], $version, [
            'full_name' => $name, 'faction_key' => $faction, 'build_options' => json_encode($builds), 'stats' => json_encode($stats ?: new \stdClass),
        ]));
    }

    /** @param array<string, mixed> $stats */
    private function setStats(string $version, string $unit, array $stats): void
    {
        DB::table('game_unit_revision')->where('version', $version)->where('unit_id', self::UNIT_IDS[$unit])->update(['stats' => json_encode($stats)]);
    }

    public function test_the_newest_two_releases_are_compared_by_default(): void
    {
        $html = $this->get('/games/tg/changes')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Test Game release changes', $html);
        $this->assertStringContainsString('From v2 to v3</h2>', $html);
        $this->assertMatchesRegularExpression('#<option value="v2" selected="">v2</option>#', $html);
        $this->assertMatchesRegularExpression('#<option value="v3" selected="">v3</option>#', $html);
    }

    public function test_it_counts_and_lists_what_changed(): void
    {
        $html = $this->get('/games/tg/changes?from=v1&to=v2')->assertOk()->getContent();

        $this->assertStringContainsString('From v1 to v2</h2>', $html);
        $this->assertMatchesRegularExpression('#<dt[^>]*>Added</dt>\s*<dd[^>]*>\s*<a href="\#changes-added"[^>]*>1</a>#', $html);
        $this->assertMatchesRegularExpression('#<dt[^>]*>Unchanged</dt>\s*<dd[^>]*>\s*1\s*</dd>#', $html);
        $this->assertStringContainsString('Added in <span class="normal-case">v2</span> (1)', $html);
        $this->assertStringContainsString('New unit', $html);
        $this->assertStringContainsString('Removed in <span class="normal-case">v2</span> (1)', $html);
        $this->assertStringContainsString('Old unit', $html);
        $this->assertStringContainsString('Changed (1)', $html);
    }

    public function test_a_changed_unit_shows_its_faction_stats_and_builds(): void
    {
        $html = $this->get('/games/tg/changes?from=v1&to=v2')->getContent();

        $this->assertStringContainsString('Alpha to Beta', $html);
        $this->assertStringContainsString('Can now build', $html);
        $this->assertStringContainsString('href="/games/tg/units/gun2"', $html);
        $this->assertStringContainsString('Big gun', $html);
        $this->assertStringContainsString('href="/games/tg/units/moved/compare?left=v1&amp;right=v2"', $html);
    }

    public function test_a_changed_weapons_list_draws_only_the_records_that_differ(): void
    {
        $beam = ['range' => 300, 'damage' => 75, 'projectile' => 'BeamLaser'];
        $this->setStats('v1', 'moved', ['weapons' => [$beam, ['range' => 500, 'damage' => 20, 'projectile' => 'Cannon']]]);
        $this->setStats('v2', 'moved', ['weapons' => [$beam, ['range' => 550, 'damage' => 25, 'projectile' => 'Cannon']]]);

        $html = $this->get('/games/tg/changes?from=v1&to=v2')->assertOk()->getContent();

        $this->assertStringContainsString('role="region" aria-label="Weapons in v1, Moved unit"', $html);
        $this->assertStringContainsString('role="region" aria-label="Weapons in v2, Moved unit"', $html);
        $this->assertStringNotContainsString('BeamLaser', $html);
        $this->assertStringNotContainsString('[{', $html);
        $this->assertMatchesRegularExpression('#<td[^>]*>500</td>#', $html);
        $this->assertMatchesRegularExpression('#<td[^>]*>550</td>#', $html);
    }

    public function test_a_record_that_was_only_added_leaves_the_other_side_as_none_not_json(): void
    {
        $beam = ['range' => 300, 'damage' => 75, 'projectile' => 'BeamLaser'];
        $this->setStats('v1', 'moved', ['weapons' => [$beam]]);
        $this->setStats('v2', 'moved', ['weapons' => [$beam, ['range' => 500, 'damage' => 20, 'projectile' => 'Cannon']]]);

        $html = $this->get('/games/tg/changes?from=v1&to=v2')->assertOk()->getContent();

        $this->assertStringContainsString('In v1', $html);
        $this->assertStringContainsString('>None</span>', $html);
        $this->assertStringContainsString('role="region" aria-label="Weapons in v2, Moved unit"', $html);
        $this->assertStringNotContainsString('role="region" aria-label="Weapons in v1', $html);
        $this->assertStringNotContainsString('BeamLaser', $html);
        $this->assertStringNotContainsString('[{', $html);
    }

    public function test_a_changed_number_shows_how_far_it_moved(): void
    {
        $html = $this->get('/games/tg/changes?from=v1&to=v2')->getContent();

        $this->assertStringContainsString('100 to 150', $html);
        $this->assertMatchesRegularExpression('#100 to 150<span[^>]*>\+50</span>#', $html);
    }

    public function test_an_entry_cached_before_raw_values_were_kept_still_renders(): void
    {
        $unit = [
            'unit_name' => 'moved', 'full_name' => 'Moved unit', 'faction_key' => 'a',
            'renamed' => null, 'faction' => null,
            'stats' => [['key' => 'hp', 'label' => 'Health', 'from' => '100', 'to' => '150']],
            'builds' => ['gained' => [], 'lost' => []],
        ];

        $html = (string) $this->blade(
            '<x-games.change-unit game="tg" :unit="$unit" from="v1" to="v2" :labels="[]" :faction-names="[]" />',
            ['unit' => $unit],
        );

        $this->assertStringContainsString('100 to 150', $html);
        $this->assertStringNotContainsString('+50', $html);
    }

    public function test_a_name_the_hub_does_not_hold_gets_a_note_and_a_default(): void
    {
        $html = $this->get('/games/tg/changes?from=nope&to=v2')->assertOk()->getContent();

        $this->assertStringContainsString('The hub holds no release called &quot;nope&quot;.', $html);
        $this->assertStringContainsString('From v1 to v2</h2>', $html);
    }

    public function test_a_pair_the_reader_chose_is_kept_with_a_note_when_from_is_newer(): void
    {
        $html = $this->get('/games/tg/changes?from=v3&to=v1')->getContent();

        $this->assertStringContainsString('v3 was reported more recently than v1', $html);
    }

    public function test_the_same_release_twice_asks_for_two(): void
    {
        $this->get('/games/tg/changes?from=v2&to=v2')->assertOk()
            ->assertSee('Both pickers name v2. Choose two different releases to see what changed.');
    }

    public function test_a_release_not_reported_in_full_is_not_listed_as_added(): void
    {
        DB::table('game_version')->where('version', 'v1')->update(['reported_in_full' => false]);

        $html = $this->get('/games/tg/changes?from=v1&to=v2')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<dt[^>]*>Added</dt>\s*<dd[^>]*>\s*<span[^>]*>Not known</span>#', $html);
        $this->assertStringContainsString('Added units are not listed.', $html);
        $this->assertStringNotContainsString('New unit', $html);
    }

    public function test_one_release_has_nothing_to_compare(): void
    {
        DB::table('game_version')->where('version', '<>', 'v1')->delete();

        $this->get('/games/tg/changes')->assertOk()
            ->assertSee('The hub holds one release of this game, v1, so there is nothing to compare it with yet.')
            ->assertDontSee('Show changes');
    }

    public function test_no_releases_says_so(): void
    {
        DB::table('game_version')->delete();

        $this->get('/games/tg/changes')->assertOk()->assertSee('The hub holds no releases of this game yet.');
    }

    public function test_a_query_without_the_filter_keys_changes_nothing(): void
    {
        $this->get('/games/tg/changes?utm=x')->assertOk()->assertSee('From v2 to v3</h2>', false);
    }

    public function test_a_repeated_key_reads_its_first_value(): void
    {
        $this->get('/games/tg/changes?from=v1&from=v2&to=v3')->assertSee('From v1 to v3</h2>', false);
    }

    public function test_an_unknown_game_is_a_404(): void
    {
        $this->get('/games/nope/changes')->assertNotFound();
    }
}
