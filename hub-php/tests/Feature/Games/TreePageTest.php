<?php

namespace Tests\Feature\Games;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\TestCase;

/** The build tree page, over the game catalogue in the database. */
class TreePageTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameCatalogue;

    /**
     * A game with two sides. `cmd` is the start unit. It builds a factory and a
     * wall. The factory builds a tank and a second factory, and the second
     * factory builds the tank too, so the tank is shared by two builders.
     *
     * @var list<array<string, mixed>>
     */
    private const UNITS = [
        ['unit_name' => 'cmd', 'full_name' => 'Commander', 'faction_key' => 'a', 'build_options' => ['fac', 'wall', 'fac2'], 'stats' => null],
        ['unit_name' => 'fac', 'full_name' => 'Factory', 'faction_key' => 'a', 'build_options' => ['tank', 'fac2'], 'stats' => null],
        ['unit_name' => 'fac2', 'full_name' => 'Second factory', 'faction_key' => 'a', 'build_options' => ['tank'], 'stats' => null],
        ['unit_name' => 'tank', 'full_name' => 'Tank', 'faction_key' => 'a', 'build_options' => [], 'stats' => ['weapons' => [['name' => 'gun']]]],
        ['unit_name' => 'wall', 'full_name' => 'Wall', 'faction_key' => 'a', 'build_options' => [], 'stats' => null],
        ['unit_name' => 'bcmd', 'full_name' => 'Other commander', 'faction_key' => 'b', 'build_options' => [], 'stats' => null],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
        $at = Carbon::parse('2026-02-01T00:00:00Z')->utc()->format('Y-m-d H:i:s.u');
        DB::table('game')->insert($this->gameRow(self::GAME, 'tg', ['display_name' => 'Test Game', 'start_units' => '["cmd","bcmd"]']));
        DB::table('game_version')->insert([
            ['id' => 1, 'game_id' => self::GAME, 'version' => 'v2', 'first_seen_at' => $at, 'last_seen_at' => $at, 'reported_in_full' => true],
        ]);
        DB::table('game_faction')->insert([
            ['id' => 1, 'game_id' => self::GAME, 'key' => 'a', 'name' => 'Alpha', 'logo_path' => null, 'logo_hash' => null],
            ['id' => 2, 'game_id' => self::GAME, 'key' => 'b', 'name' => 'Beta', 'logo_path' => null, 'logo_hash' => null],
        ]);
        foreach (self::UNITS as $i => $unit) {
            $stats = json_encode($unit['stats'] ?? new \stdClass);
            DB::table('game_unit')->insert($this->unitRow($i + 1, self::GAME, $unit['unit_name'], [
                'full_name' => $unit['full_name'], 'faction_key' => $unit['faction_key'], 'build_options' => json_encode($unit['build_options']), 'stats' => $stats,
            ]));
            DB::table('game_unit_revision')->insert($this->revisionRow($i + 1, $i + 1, 'v1', [
                'full_name' => $unit['full_name'].' (v1)', 'faction_key' => $unit['faction_key'], 'build_options' => json_encode($unit['build_options']), 'stats' => $stats,
            ]));
        }
    }

    public function test_it_draws_the_first_faction_from_its_start_unit(): void
    {
        $html = $this->get('/games/tg/tree')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Test Game build tree', $html);
        $this->assertStringContainsString('aria-label="Commander"', $html);
        $this->assertStringContainsString('5 units', $html);
        $this->assertStringNotContainsString('Other commander', $html);
        $this->assertStringContainsString('Facts as of the latest reports.', $html);
        $this->assertStringContainsString('href="/games/tg/units/tank"', $html);
    }

    public function test_it_says_what_the_borders_mean(): void
    {
        $this->get('/games/tg/tree')->assertOk()
            ->assertSeeInOrder(['Builds other units', 'Armed, builds nothing', 'Neither'])
            ->assertSee('<a href="/games/tg/units" class', false);
    }

    public function test_the_faction_toggles_link_to_the_tree_with_the_faction_chosen(): void
    {
        $html = $this->get('/games/tg/tree')->getContent();

        $this->assertStringContainsString('href="/games/tg/tree?faction=b"', $html);
        $this->assertStringContainsString('aria-current="true"', $html);
    }

    public function test_a_unit_two_builders_make_opens_under_the_first_only(): void
    {
        $html = $this->get('/games/tg/tree')->getContent();

        // The commander claims fac and fac2 together. fac2 opens under the
        // commander and is a plain link under fac.
        $this->assertSame(3, substr_count($html, '<details'));
        $this->assertSame(1, preg_match_all('#href="/games/tg/units/fac2" class="[^"]*text-neutral-300#', $html));
        $this->assertSame(1, preg_match_all('#href="/games/tg/units/fac2" class="[^"]*text-neutral-400#', $html));
    }

    public function test_a_faction_in_the_query_scopes_the_walk(): void
    {
        $html = $this->get('/games/tg/tree?faction=b')->assertOk()->getContent();

        $this->assertStringContainsString('aria-label="Other commander"', $html);
        $this->assertStringNotContainsString('href="/games/tg/units/tank"', $html);
    }

    public function test_an_unknown_faction_draws_the_empty_message(): void
    {
        $this->get('/games/tg/tree?faction=nope')->assertOk()->assertSee('reported this game', false);
    }

    public function test_a_release_in_the_query_reads_its_revisions_and_is_named(): void
    {
        $html = $this->get('/games/tg/tree?v=v1&faction=a')->assertOk()->getContent();

        $this->assertStringContainsString('Facts as of release v1.', $html);
        $this->assertStringContainsString('Commander (v1)', $html);
    }

    public function test_the_toggle_links_keep_the_release(): void
    {
        $html = $this->get('/games/tg/tree?v=v1')->getContent();

        $this->assertStringContainsString('href="/games/tg/tree?v=v1&amp;faction=b"', $html);
    }

    public function test_a_query_without_the_filter_keys_changes_nothing(): void
    {
        $this->get('/games/tg/tree?utm=x&v')->assertOk();
        $plain = $this->get('/games/tg/tree?utm=x')->getContent();

        $this->assertStringContainsString('Facts as of the latest reports.', $plain);
    }

    public function test_a_repeated_key_reads_its_first_value(): void
    {
        $html = $this->get('/games/tg/tree?faction=b&faction=a')->getContent();

        $this->assertStringContainsString('aria-label="Other commander"', $html);
    }

    public function test_an_unknown_game_is_a_404(): void
    {
        $this->get('/games/nope/tree')->assertNotFound();
    }
}
