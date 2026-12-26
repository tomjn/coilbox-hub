<?php

namespace Tests\Feature\Gallery;

use App\Domain\Account\Caller;
use App\Domain\Gallery\Cards;
use App\Domain\Gallery\ItemPage;
use App\Domain\Gallery\ModProject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGalleryRows;
use Tests\TestCase;

/** An item may name far more units, maps or parts than a page can draw (#1110, #1111). */
class ItemPageLimitTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGalleryRows;

    private const LIMIT = ModProject::CHANGELOG_ROW_LIMIT;

    /** @return list<array{def: string}> */
    private function buildings(string $prefix, int $count): array
    {
        return array_map(fn (int $i) => ['def' => sprintf('%s%04d', $prefix, $i)], range(1, $count));
    }

    /** @param array<string, mixed> $payload */
    private function item(string $kind, array $payload): array
    {
        return ['kind' => $kind, 'game_key' => 'BAR', 'map_name' => null, 'container' => ['payload' => $payload]];
    }

    /** @return list<string> */
    private function looked(array $item): array
    {
        return array_column(ItemPage::blueprintUnitIdentities($item), 'unitName');
    }

    public function test_a_blueprint_looks_up_its_most_built_units_first_and_no_more_than_the_limit(): void
    {
        $buildings = [...$this->buildings('u', self::LIMIT), ['def' => 'ZZ'], ['def' => 'zz']];
        $names = $this->looked($this->item('blueprint', ['name' => 'b', 'buildings' => $buildings]));

        $this->assertCount(self::LIMIT, $names);
        $this->assertSame(['zz', 'u0001', 'u0002'], array_slice($names, 0, 3));
        $this->assertSame('u0199', $names[self::LIMIT - 1]);
    }

    public function test_the_limit_is_for_a_whole_pack_and_takes_its_layouts_in_order(): void
    {
        $names = $this->looked($this->item('setup-pack', ['blueprints' => [
            ['name' => 'one', 'buildings' => $this->buildings('a', 150)],
            ['name' => 'two', 'buildings' => $this->buildings('b', 150)],
        ]]));

        $this->assertCount(self::LIMIT, $names);
        $this->assertSame('a0001', $names[0]);
        $this->assertSame('a0150', $names[149]);
        $this->assertSame('b0050', $names[self::LIMIT - 1]);
    }

    public function test_a_blueprint_at_the_limit_looks_up_every_unit(): void
    {
        $names = $this->looked($this->item('blueprint', ['name' => 'b', 'buildings' => $this->buildings('u', self::LIMIT)]));

        $this->assertSame(array_column($this->buildings('u', self::LIMIT), 'def'), $names);
    }

    public function test_a_pack_looks_up_and_draws_only_the_first_maps_and_counts_the_rest(): void
    {
        $maps = array_map(fn (int $i) => sprintf('Map %04d', $i), range(1, self::LIMIT + 1));
        $item = [...$this->item('setup-pack', ['maps' => $maps]), 'game_key' => null];

        $pictures = ItemPage::pictures(Caller::server(), $item);
        $this->assertSame(array_slice($maps, 0, self::LIMIT), array_keys($pictures['packMaps']));

        $id = $this->galleryItem(['kind' => 'setup-pack', 'container' => ['payload' => ['maps' => $maps]]]);
        $this->get('/item/'.$id)->assertOk()
            ->assertSee('with 201 maps')
            ->assertSee('Map 0200')
            ->assertDontSee('alt="Minimap of Map 0201"', false)
            ->assertSee('and 1 more map</p>', false);
    }

    public function test_a_pack_at_the_limit_counts_nothing(): void
    {
        $maps = array_map(fn (int $i) => "Map {$i}", range(1, self::LIMIT));
        $id = $this->galleryItem(['kind' => 'setup-pack', 'container' => ['payload' => ['maps' => $maps]]]);

        $this->get('/item/'.$id)->assertOk()->assertSee('with 200 maps')->assertDontSee('more map');
    }

    public function test_a_card_looks_up_no_more_units_than_the_limit(): void
    {
        $edits = ['disabled' => array_column($this->buildings('u', self::LIMIT + 1), 'def')];
        $id = $this->galleryItem(['kind' => 'mod-project', 'container' => ['payload' => ['edits' => $edits]]]);

        DB::enableQueryLog();
        Cards::unitPictures([['id' => $id, 'kind' => 'mod-project', 'game_key' => 'BAR']]);
        $bound = array_merge(...array_column(DB::getQueryLog(), 'bindings'));

        $this->assertContains('u0200', $bound);
        $this->assertNotContains('u0201', $bound);
    }

    public function test_one_units_changes_past_the_limit_are_counted(): void
    {
        $html = $this->changes(self::LIMIT + 1);

        foreach (['field', 'words', 'menu'] as $list) {
            $this->assertStringContainsString("{$list}0200", $html);
            $this->assertStringNotContainsString("{$list}0201", $html);
        }
        $this->assertStringContainsString('and 1 more field</p>', $html);
        $this->assertStringContainsString('and 1 more name or description</p>', $html);
        $this->assertStringContainsString('and 1 more build menu edit</p>', $html);
        $this->assertStringContainsString('Changes 402 fields on 1 unit', $html);
    }

    public function test_one_units_changes_at_the_limit_are_all_shown(): void
    {
        $html = $this->changes(self::LIMIT);

        $this->assertStringContainsString('field0200', $html);
        $this->assertStringNotContainsString('and 1 more', $html);
        $this->assertDoesNotMatchRegularExpression('/and \d+ more/', $html);
    }

    /** One unit with this many field changes, text edits and build menu edits. */
    private function changes(int $count): string
    {
        $numbers = array_map(fn (int $i) => sprintf('%04d', $i), range(1, $count));
        $payload = json_decode(json_encode(['edits' => [
            'overrides' => ['armcom' => array_combine(array_map(fn ($n) => "field{$n}", $numbers), $numbers)],
            'text' => ['armcom' => array_combine(array_map(fn ($n) => "l{$n}", $numbers), array_map(fn ($n) => ['name' => "words{$n}"], $numbers))],
            'menus' => ['armcom' => array_map(fn ($n) => ['op' => 'add', 'unit' => "menu{$n}"], $numbers)],
        ]]));

        return Blade::render('<x-gallery.project-changes :payload="$payload" />', ['payload' => $payload]);
    }

    public function test_reasons_and_lua_past_the_limit_are_counted(): void
    {
        $html = $this->lobby(self::LIMIT + 1);

        $this->assertStringContainsString('reason 0200', $html);
        $this->assertStringNotContainsString('reason 0201', $html);
        $this->assertStringContainsString('lua 0200', $html);
        $this->assertStringNotContainsString('lua 0201', $html);
        $this->assertSame(2, substr_count($html, 'and 1 more part</p>'));
    }

    public function test_reasons_and_lua_at_the_limit_are_all_printed(): void
    {
        $html = $this->lobby(self::LIMIT);

        $this->assertStringContainsString('reason 0200', $html);
        $this->assertStringContainsString('lua 0200', $html);
        $this->assertStringNotContainsString('more part', $html);
    }

    private function lobby(int $count): string
    {
        $numbers = array_map(fn (int $i) => sprintf('%04d', $i), range(1, $count));

        return Blade::render('<x-gallery.lobby-commands :commands="$commands" />', ['commands' => [
            'kind' => 'project', 'lines' => [], 'notCarried' => [], 'typedValuesNote' => null,
            'withheld' => array_map(fn ($n) => "reason {$n}", $numbers),
            'chunks' => array_map(fn ($n) => ['title' => 't', 'reason' => 'r', 'lua' => "lua {$n}"], $numbers),
        ]]);
    }
}
