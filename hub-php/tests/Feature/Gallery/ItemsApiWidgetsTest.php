<?php

namespace Tests\Feature\Gallery;

use App\Domain\Container\Container;
use App\Domain\Gallery\GalleryQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Moderation\ModerationTestCase;

/** Widgets in the desktop app's `/api/v1/items`, only for a client that asks for them. */
class ItemsApiWidgetsTest extends ModerationTestCase
{
    use RefreshDatabase;

    private const BAR = 'aaaaaaaa-1111-4000-8000-000000000001';

    private const ZK = 'aaaaaaaa-1111-4000-8000-000000000002';

    private const AUTHOR = 'aaaaaaaa-0000-4000-8000-00000000000a';

    private int $made = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.games_store' => 'mariadb',
            'hub.maps_store' => 'mariadb',
            'hub.pictures_store' => 'mariadb',
            'hub.mirrors_store' => 'mariadb',
            'hub.items_store' => 'mariadb',
            'app.url' => 'https://hub.test',
        ]);
        foreach ([self::BAR => ['byar', 'Beyond All Reason'], self::ZK => ['zk', 'Zero-K']] as $id => [$shortname, $name]) {
            DB::table('game')->insert([
                'id' => $id, 'shortname' => $shortname, 'display_name' => $name, 'links' => '[]', 'conquest_factions' => '[]',
                'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000',
            ]);
        }
        DB::table('profile')->insert(['user_id' => self::AUTHOR, 'display_name' => 'Owner', 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000']);
        $this->supabase();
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

    /**
     * @param  list<string>  $games
     * @param  array<string, mixed>  $over
     */
    private function widget(string $title, string $createdAt, array $games = [], array $over = []): string
    {
        $this->made++;
        $id = sprintf('cccccccc-0000-4000-8000-%012d', $this->made);
        DB::table('widget')->insert($over + [
            'id' => $id, 'source_url' => 'https://example.test/'.$this->made.'.lua', 'title' => $title, 'description' => 'A widget',
            'author' => 'Someone', 'state' => 'listed', 'sha256' => str_repeat('ab', 32), 'size' => 100,
            'fetched_at' => $createdAt, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        foreach ($games as $game) {
            DB::table('widget_game')->insert(['widget_id' => $id, 'game_id' => $game]);
        }

        return $id;
    }

    /** @return list<string> */
    private function titles(string $uri): array
    {
        return array_column($this->getJson($uri)->assertOk()->json('items'), 'title');
    }

    public function test_a_client_that_does_not_ask_gets_items_only_as_before(): void
    {
        $this->item('A preset', '2026-11-01 10:00:00.000000');
        $this->widget('A widget', '2026-11-05 10:00:00.000000');

        $response = $this->getJson('/api/v1/items')->assertOk();

        $this->assertSame(['A preset'], array_column($response->json('items'), 'title'));
        $response->assertJsonPath('total', 1);
    }

    public function test_widgets_1_mixes_widgets_in_by_date_and_counts_them_in_the_total(): void
    {
        $this->item('Older item', '2026-11-01 10:00:00.000000');
        $this->widget('Newer widget', '2026-11-05 10:00:00.000000');
        $this->item('Newest item', '2026-11-09 10:00:00.000000');

        $response = $this->getJson('/api/v1/items?widgets=1')->assertOk();

        $this->assertSame(['Newest item', 'Newer widget', 'Older item'], array_column($response->json('items'), 'title'));
        $response->assertJsonPath('total', 3);
        $response->assertJsonPath('format', 'coilbox-hub-items');
        $response->assertJsonPath('version', 1);
    }

    public function test_a_widget_row_has_the_item_summary_fields_plus_its_picture_and_listing(): void
    {
        $id = $this->widget('Pictured widget', '2026-11-06 10:00:00.000000', [self::BAR], [
            'image_path' => 'widgets/card.png', 'image_hash' => str_repeat('cd', 32), 'image_staged_tier' => 'bucket',
        ]);

        $this->getJson('/api/v1/items?widgets=1')->assertOk()->assertJsonPath('items.0', [
            'id' => $id,
            'kind' => 'widget',
            'mode' => null,
            'title' => 'Pictured widget',
            'description' => 'A widget',
            'game_name' => 'Beyond All Reason',
            'game_key' => 'byar',
            'map_name' => null,
            'tags' => [],
            'author_name' => 'Someone',
            'author_id' => null,
            'created_at' => '2026-11-06T10:00:00Z',
            'featured_at' => null,
            'image_url' => 'https://hub.test/assets/widgets/'.$id.'/'.str_repeat('cd', 32),
            'widget_url' => 'https://hub.test/api/v1/widgets/'.$id,
        ]);
    }

    public function test_a_widget_for_several_games_or_none_names_no_game(): void
    {
        $this->widget('Two games', '2026-11-06 10:00:00.000000', [self::BAR, self::ZK]);
        $this->widget('Any game', '2026-11-05 10:00:00.000000');

        $items = $this->getJson('/api/v1/items?widgets=1')->assertOk()->json('items');

        $this->assertSame([null, null], array_column($items, 'game_key'));
        $this->assertSame([null, null], array_column($items, 'image_url'));
    }

    public function test_kind_widget_lists_only_widgets_and_asks_for_them_by_itself(): void
    {
        $this->item('A preset', '2026-11-01 10:00:00.000000');
        $this->widget('A widget', '2026-11-05 10:00:00.000000');

        $this->assertSame(['A widget'], $this->titles('/api/v1/items?kind=widget'));
        $this->assertSame(['A widget', 'A preset'], $this->titles('/api/v1/items?kind=preset&kind=widget'));
        $this->assertSame(['A preset'], $this->titles('/api/v1/items?kind=preset&widgets=1'));
    }

    public function test_the_game_filter_keeps_widgets_for_that_game_and_for_any_game(): void
    {
        $this->widget('BAR widget', '2026-11-03 10:00:00.000000', [self::BAR]);
        $this->widget('ZK widget', '2026-11-04 10:00:00.000000', [self::ZK]);
        $this->widget('Any game widget', '2026-11-05 10:00:00.000000');

        $this->assertSame(['Any game widget', 'BAR widget'], $this->titles('/api/v1/items?widgets=1&game=byar'));
    }

    public function test_a_new_widget_pushes_the_last_item_of_page_one_onto_page_two(): void
    {
        for ($i = 1; $i <= GalleryQuery::PAGE_SIZE; $i++) {
            $this->item('Item '.$i, sprintf('2026-10-%02d 10:00:00.000000', 31 - $i));
        }
        $this->widget('New widget', '2026-11-20 10:00:00.000000');

        $first = $this->titles('/api/v1/items?widgets=1');
        $this->assertCount(GalleryQuery::PAGE_SIZE, $first);
        $this->assertSame('New widget', $first[0]);
        $this->assertSame(['Item 24'], $this->titles('/api/v1/items?widgets=1&page=2'));
    }

    public function test_widgets_takes_only_1(): void
    {
        $this->getJson('/api/v1/items?widgets=yes')->assertStatus(400)
            ->assertExactJson(['error' => 'Unknown widgets: yes. Send widgets=1 to list widgets.']);
        $this->getJson('/api/v1/items?widgets=1&widgets=1')->assertStatus(400);
    }
}
