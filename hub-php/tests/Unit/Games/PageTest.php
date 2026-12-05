<?php

namespace Tests\Unit\Games;

use App\Data\Data;
use App\Domain\Games\Page;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\SeedsGameUnitFacts;
use Tests\TestCase;

/**
 * Ported from `lib/games/page.test.ts`: what one game's page reads and
 * assembles (#226), from the game's rows in the database. Under test here is
 * the shape the page receives and the two decisions the module makes on its way
 * out: which release counts as current, and what a malformed links blob
 * contributes.
 */
class PageTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameUnitFacts;

    /** Adds BA the way a game with everything on its page is held. */
    private function addGame(array $over = []): void
    {
        $this->insertGame('BA', $over + [
            'display_name' => 'Balanced Annihilation',
            'links' => [
                ['label' => 'Forum', 'url' => 'https://example.test'],
                ['label' => '', 'url' => 'https://example.test/empty'],
                'junk',
            ],
            'conquest_factions' => [
                ['name' => 'Arm', 'color' => '#2f7dff', 'side' => 'ARM'],
                ['color' => '#ff3524'],
                'junk',
            ],
        ]);
        $shortname = $over['shortname'] ?? 'BA';
        $gameId = $this->gameId($shortname);
        // Out of order, so the page's own ordering shows.
        DB::table('game_download_source')->insert([
            ['game_id' => $gameId, 'kind' => 'torrent', 'value' => 'whatever', 'asset' => null, 'filename' => null, 'sort_order' => 2],
            ['game_id' => $gameId, 'kind' => 'rapid', 'value' => 'metalfactions:stable', 'asset' => null, 'filename' => null, 'sort_order' => 1],
            ['game_id' => $gameId, 'kind' => 'github', 'value' => 'springraaar/metal_factions', 'asset' => 'metal_factions', 'filename' => null, 'sort_order' => 0],
        ]);
        $this->insertFactions($shortname, [
            ['key' => 'random', 'name' => 'Random'],
            ['key' => 'cortex', 'name' => 'Cortex', 'logo_path' => 'factions/cortex.webp'],
            ['key' => 'armada', 'name' => 'Armada'],
        ]);
        $this->insertReleases($shortname, [
            ['version' => '1.0.0', 'last_seen_at' => '2026-07-01T00:00:00Z'],
            ['version' => '2.0.0', 'last_seen_at' => '2026-08-21T00:00:00Z'],
        ]);
        // The approved side logo the page draws.
        $this->insertUnitPicture($shortname, 'unused', 'logo', ['unit_name' => null, 'faction_key' => 'cortex', 'path' => 'factions/cortex.webp']);
    }

    public function test_a_page_carries_the_rows_facts_with_the_junk_and_the_random_side_dropped(): void
    {
        $this->addGame();
        $this->insertUnits('BA', [['unit_name' => 'armcom'], ['unit_name' => 'corcom'], ['unit_name' => 'old', 'removed_at' => '2026-01-01']]);
        foreach (['one', 'two'] as $title) {
            DB::table('item')->insert([
                'id' => (string) Str::uuid(), 'kind' => 'preset', 'kind_version' => 1, 'title' => $title,
                'description' => '', 'game_name' => 'Balanced Annihilation', 'game_key' => 'BA', 'map_name' => 'Map', 'tags' => '[]',
                'container' => '{}', 'author_id' => '11111111-1111-1111-1111-111111111111', 'author_name' => 'Owner',
                'created_at' => '2026-11-01 10:00:00.000000', 'updated_at' => '2026-11-01 10:00:00.000000', 'import_count' => 0,
            ]);
        }

        $page = Page::loadGamePage(Data::anon(), 'BA');

        $this->assertNotNull($page);
        $this->assertSame([['label' => 'Forum', 'url' => 'https://example.test']], $page['links']);
        $this->assertSame([['name' => 'Arm', 'color' => '#2f7dff', 'side' => 'ARM']], $page['conquest_factions']);
        $this->assertSame(['Armada', 'Cortex'], array_column($page['factions'], 'name'));
        $this->assertSame('factions/cortex.webp', $page['factions'][1]['logo_path']);
        // In the owner's order, with the kind nothing knows what to do with left out.
        $this->assertSame([
            ['kind' => 'github', 'value' => 'springraaar/metal_factions', 'asset' => 'metal_factions'],
            ['kind' => 'rapid', 'value' => 'metalfactions:stable'],
        ], $page['downloads']);
        $this->assertSame('2.0.0', $page['release']);
        $this->assertSame(2, $page['faction_count']);
        $this->assertSame(2, $page['unit_count']);
        $this->assertSame(2, $page['item_count']);
    }

    public function test_a_shortname_nobody_holds_is_not_found(): void
    {
        $this->assertNull(Page::loadGamePage(Data::anon(), 'XX'));
    }

    public function test_a_failed_read_is_not_found(): void
    {
        $this->addGame();

        $this->assertNull($this->withBrokenDatabase(fn () => Page::loadGamePage(Data::anon(), 'BA')));
    }

    public function test_no_release_reported_yet_means_no_claim_about_freshness(): void
    {
        $this->insertGame('BA');

        $this->assertNull(Page::loadGamePage(Data::anon(), 'BA')['release']);
    }

    public function test_a_game_that_is_not_a_mutator_has_no_base_game_and_no_mutators(): void
    {
        $this->insertGame('BA', ['base_game' => null]);

        $page = Page::loadGamePage(Data::anon(), 'BA');

        $this->assertNull($page['base_game']);
        $this->assertNull($page['base']);
        $this->assertSame([], $page['mutators']);
    }

    public function test_a_base_game_lists_its_mutators_by_the_title_a_reader_sees(): void
    {
        $this->insertGame('BA');
        $this->insertGame('zz-rush', ['base_game' => 'BA', 'display_name' => null]);
        $this->insertGame('ba-wrapper', ['base_game' => 'BA', 'display_name' => 'Wrapper']);
        $this->insertGame('ba-arena', ['base_game' => 'BA', 'display_name' => 'Arena']);
        $this->insertGame('unrelated', ['display_name' => 'Unrelated']);

        $page = Page::loadGamePage(Data::anon(), 'BA');

        $this->assertSame([
            ['shortname' => 'ba-arena', 'title' => 'Arena'],
            ['shortname' => 'ba-wrapper', 'title' => 'Wrapper'],
            ['shortname' => 'zz-rush', 'title' => 'zz-rush'],
        ], $page['mutators']);
    }

    public function test_a_mutator_links_to_its_base_game_when_the_hub_holds_it(): void
    {
        $this->insertGame('BA', ['display_name' => 'Balanced Annihilation']);
        $this->insertGame('BA-Rush', ['base_game' => 'BA']);

        $page = Page::loadGamePage(Data::anon(), 'BA-Rush');

        $this->assertSame('BA', $page['base_game']);
        $this->assertSame(['shortname' => 'BA', 'title' => 'Balanced Annihilation'], $page['base']);
    }

    public function test_a_mutator_whose_base_game_is_not_on_the_hub_keeps_the_name_and_has_no_link_target(): void
    {
        $this->insertGame('BA-Rush', ['base_game' => 'Elsewhere']);

        $page = Page::loadGamePage(Data::anon(), 'BA-Rush');

        $this->assertSame('Elsewhere', $page['base_game']);
        $this->assertNull($page['base']);
    }
}
