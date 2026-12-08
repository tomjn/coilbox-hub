<?php

namespace Tests\Feature\Gallery;

use App\Domain\Container\Container;
use App\Domain\Gallery\GalleryQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Moderation\ModerationTestCase;

/** Skins in the desktop app's `/api/v1/items`, only for a `kind=skin` (#974). */
class ItemsApiSkinsTest extends ModerationTestCase
{
    use RefreshDatabase;

    private const AUTHOR = 'aaaaaaaa-0000-4000-8000-00000000000a';

    private int $made = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
        DB::table('profile')->insert(['user_id' => self::AUTHOR, 'display_name' => 'Owner', 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000']);
    }

    private function item(string $title, string $createdAt): void
    {
        $this->made++;
        DB::table('item')->insert([
            'id' => sprintf('11111111-1111-4111-8111-%012d', $this->made), 'kind' => 'preset',
            'kind_version' => Container::SUPPORTED_KIND_VERSIONS['preset'], 'title' => $title, 'description' => '',
            'game_name' => 'Beyond All Reason', 'game_key' => 'byar', 'map_name' => null, 'tags' => '[]',
            'container' => json_encode(['format' => 'coilbox', 'container' => 1, 'kind' => 'preset', 'kindVersion' => Container::SUPPORTED_KIND_VERSIONS['preset'], 'payload' => (object) []]),
            'author_id' => self::AUTHOR, 'author_name' => 'Owner',
            'created_at' => $createdAt, 'updated_at' => $createdAt, 'import_count' => 0,
        ]);
    }

    /** @param array<string, mixed> $over */
    private function skin(string $title, string $createdAt, array $over = []): string
    {
        $this->made++;
        $id = sprintf('dddddddd-0000-4000-8000-%012d', $this->made);
        DB::table('skin')->insert($over + [
            'id' => $id, 'source_repo' => 'someone/'.$this->made, 'source_key' => hash('sha256', 'someone/'.$this->made),
            'title' => $title, 'state' => 'listed', 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);

        return $id;
    }

    private function widget(string $title, string $createdAt): void
    {
        $this->made++;
        DB::table('widget')->insert([
            'id' => sprintf('cccccccc-0000-4000-8000-%012d', $this->made), 'source_url' => 'https://example.test/'.$this->made.'.lua',
            'title' => $title, 'author' => 'Someone', 'state' => 'listed', 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
    }

    /** @return list<string> */
    private function titles(string $uri): array
    {
        return array_column($this->getJson($uri)->assertOk()->json('items'), 'title');
    }

    public function test_a_client_that_does_not_ask_for_skins_gets_none(): void
    {
        $this->item('A preset', '2026-11-01 10:00:00.000000');
        $this->widget('A widget', '2026-11-02 10:00:00.000000');
        $this->skin('A skin', '2026-11-05 10:00:00.000000');

        $this->assertSame(['A preset'], $this->titles('/api/v1/items'));
        $this->assertSame(['A widget', 'A preset'], $this->titles('/api/v1/items?widgets=1'));
        $this->assertSame(['A widget'], $this->titles('/api/v1/items?kind=widget'));
    }

    public function test_a_skin_row_has_the_item_summary_fields_and_its_listing(): void
    {
        $id = $this->skin('Core Prime', '2026-11-06 10:00:00.000000');

        $this->getJson('/api/v1/items?kind=skin')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0', [
            'id' => $id,
            'kind' => 'skin',
            'mode' => null,
            'title' => 'Core Prime',
            'description' => '',
            'game_name' => null,
            'game_key' => null,
            'map_name' => null,
            'tags' => [],
            'author_name' => '',
            'author_id' => null,
            'created_at' => '2026-11-06T10:00:00Z',
            'featured_at' => null,
            'image_url' => null,
            'skin_url' => 'https://hub.test/api/v1/skins/'.$id,
        ]);
    }

    public function test_skins_mix_with_items_and_widgets_in_the_gallerys_order(): void
    {
        $this->item('B item', '2026-11-01 10:00:00.000000');
        $this->skin('c skin', '2026-11-02 10:00:00.000000');
        $this->widget('A widget', '2026-11-03 10:00:00.000000');
        $this->skin('D skin', '2026-11-04 10:00:00.000000');

        $all = '/api/v1/items?kind=preset&kind=widget&kind=skin';
        $this->assertSame(['D skin', 'A widget', 'c skin', 'B item'], $this->titles($all));
        $this->assertSame(['A widget', 'B item', 'c skin', 'D skin'], $this->titles($all.'&sort=title'));
        $this->getJson($all)->assertJsonPath('total', 4);
    }

    public function test_the_filters_apply_to_skins(): void
    {
        $this->skin('Red console', '2026-11-02 10:00:00.000000', ['author' => 'alice', 'description' => 'Dark']);
        $this->skin('Blue', '2026-11-03 10:00:00.000000', ['author' => 'bob']);

        $this->assertSame(['Red console'], $this->titles('/api/v1/items?kind=skin&q=DARK'));
        $this->assertSame(['Blue'], $this->titles('/api/v1/items?kind=skin&author=bob'));
        $this->assertSame(['Blue', 'Red console'], $this->titles('/api/v1/items?kind=skin&game=byar'));
        $this->assertSame([], $this->titles('/api/v1/items?kind=skin&tag=x'));
    }

    public function test_skins_past_the_first_page_come_on_the_second(): void
    {
        for ($i = 1; $i <= GalleryQuery::PAGE_SIZE + 1; $i++) {
            $this->skin('Skin '.$i, sprintf('2026-11-01 10:%02d:00.000000', $i));
        }

        $this->assertCount(GalleryQuery::PAGE_SIZE, $this->titles('/api/v1/items?kind=skin'));
        $this->assertSame(['Skin 1'], $this->titles('/api/v1/items?kind=skin&page=2'));
    }

    public function test_the_web_gallery_still_ignores_a_skin_filter(): void
    {
        $this->item('A preset', '2026-11-01 10:00:00.000000');
        $this->skin('A skin', '2026-11-05 10:00:00.000000');

        $this->get('/gallery?kind=skin')->assertOk()->assertSee('A preset')->assertDontSee('A skin');
    }
}
