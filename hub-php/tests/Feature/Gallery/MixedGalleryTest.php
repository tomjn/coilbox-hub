<?php

namespace Tests\Feature\Gallery;

use App\Domain\Container\Container;
use App\Domain\Gallery\GalleryQuery;
use App\Support\HubCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SearchesCommittedRows;
use Tests\Feature\Moderation\ModerationTestCase;

/** Widgets and items share one grid on `/gallery`, in one order, paged together (#727). */
class MixedGalleryTest extends ModerationTestCase
{
    use RefreshDatabase;
    use SearchesCommittedRows;

    private const BAR = 'aaaaaaaa-1111-4000-8000-000000000001';

    private const ZK = 'aaaaaaaa-1111-4000-8000-000000000002';

    private const AUTHOR = 'aaaaaaaa-0000-4000-8000-00000000000a';

    private int $made = 0;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'https://hub.test',
        ]);
        foreach ([self::BAR => ['byar', 'Beyond All Reason'], self::ZK => ['zk', 'Zero-K']] as $id => [$shortname, $name]) {
            DB::table('game')->insert([
                'id' => $id, 'shortname' => $shortname, 'display_name' => $name, 'links' => '[]', 'conquest_factions' => '[]',
                'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000',
            ]);
        }
        DB::table('profile')->insert(['user_id' => self::AUTHOR, 'display_name' => 'Owner', 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000']);
    }

    /** @param array<string, mixed> $over */
    private function item(string $title, string $createdAt, array $over = []): void
    {
        $this->made++;
        DB::table('item')->insert($over + [
            'id' => sprintf('11111111-1111-4111-8111-%012d', $this->made), 'kind' => 'preset',
            'kind_version' => Container::SUPPORTED_KIND_VERSIONS['preset'], 'title' => $title, 'description' => '',
            'game_name' => 'Beyond All Reason', 'game_key' => 'byar', 'map_name' => null, 'tags' => '[]',
            'container' => json_encode(['format' => 'coilbox', 'container' => 1, 'kind' => 'preset', 'kindVersion' => Container::SUPPORTED_KIND_VERSIONS['preset'], 'payload' => (object) []]),
            'author_id' => self::AUTHOR, 'author_name' => 'Owner',
            'created_at' => $createdAt, 'updated_at' => $createdAt, 'import_count' => 0,
        ]);
    }

    /** @param list<string> $games */
    private function widget(string $title, string $createdAt, array $games = [], array $over = []): void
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
    }

    private function skin(string $title, string $createdAt): void
    {
        $this->made++;
        DB::table('skin')->insert([
            'id' => sprintf('dddddddd-0000-4000-8000-%012d', $this->made), 'source_repo' => 'someone/'.$this->made,
            'source_key' => hash('sha256', 'someone/'.$this->made), 'title' => $title, 'state' => 'listed',
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
    }

    /** The card titles in the order the grid shows them. */
    private function titles(TestResponse $response): array
    {
        preg_match_all('/<h2[^>]*>\s*(?:<a[^>]*>)?\s*([^<]+?)\s*</', (string) $response->getContent(), $m);

        return $m[1];
    }

    /** A full page of items, item 1 the newest, each a day older than the last. */
    private function fullPage(int $count = GalleryQuery::PAGE_SIZE): void
    {
        for ($i = 1; $i <= $count; $i++) {
            $this->item('Item '.$i, sprintf('2026-10-%02d 10:00:00.000000', 31 - $i));
        }
    }

    public function test_a_widget_newer_than_an_item_comes_before_it_in_the_same_grid(): void
    {
        $this->item('Older item', '2026-11-01 10:00:00.000000');
        $this->widget('Newer widget', '2026-11-05 10:00:00.000000');
        $this->item('Newest item', '2026-11-09 10:00:00.000000');

        $response = $this->get('/gallery')->assertOk()->assertDontSee('gallery-widgets');
        $this->assertSame(['Newest item', 'Newer widget', 'Older item'], $this->titles($response));
        $this->assertSame(1, substr_count((string) $response->getContent(), '<ul class="grid'));
    }

    public function test_a_widget_older_than_a_full_first_page_is_on_the_second(): void
    {
        $this->fullPage(GalleryQuery::PAGE_SIZE + 1);
        // Between the last item of page one and the item after it.
        $this->widget('Old widget', '2026-10-06 22:00:00.000000');

        $first = $this->get('/gallery')->assertOk()->assertSee('Page 1 of 2');
        $this->assertCount(GalleryQuery::PAGE_SIZE, $this->titles($first));
        $this->assertNotContains('Old widget', $this->titles($first));

        $second = $this->get('/gallery?page=2')->assertOk();
        $this->assertSame(['Old widget', 'Item 25'], $this->titles($second));
    }

    public function test_a_new_widget_pushes_the_last_item_of_page_one_onto_page_two(): void
    {
        $this->fullPage();
        $this->widget('New widget', '2026-11-20 10:00:00.000000');

        $first = $this->titles($this->get('/gallery')->assertOk());
        $this->assertCount(GalleryQuery::PAGE_SIZE, $first);
        $this->assertSame('New widget', $first[0]);
        $this->assertNotContains('Item 24', $first);

        $this->assertSame(['Item 24'], $this->titles($this->get('/gallery?page=2')->assertOk()));
    }

    public function test_widgets_after_the_last_item_fill_the_later_pages(): void
    {
        $this->item('Only item', '2026-11-20 10:00:00.000000');
        for ($i = 1; $i <= GalleryQuery::PAGE_SIZE + 2; $i++) {
            $this->widget('Widget '.$i, sprintf('2026-10-%02d 10:00:00.000000', 31 - $i));
        }

        $first = $this->titles($this->get('/gallery')->assertOk()->assertSee('Page 1 of 2'));
        $this->assertSame('Only item', $first[0]);
        $this->assertCount(GalleryQuery::PAGE_SIZE, $first);
        $this->assertSame(['Widget 24', 'Widget 25', 'Widget 26'], $this->titles($this->get('/gallery?page=2')->assertOk()));
    }

    public function test_a_featured_item_stays_ahead_of_a_newer_widget(): void
    {
        $this->item('Featured item', '2026-11-01 10:00:00.000000', ['featured_at' => '2026-11-02 10:00:00.000000']);
        $this->widget('Newer widget', '2026-11-05 10:00:00.000000');

        $this->assertSame(['Featured item', 'Newer widget'], $this->titles($this->get('/gallery')->assertOk()));
    }

    public function test_title_order_places_widgets_by_title(): void
    {
        $this->item('Cherry', '2026-11-01 10:00:00.000000');
        $this->item('apple', '2026-11-02 10:00:00.000000');
        $this->widget('banana', '2026-11-03 10:00:00.000000');

        $this->assertSame(['apple', 'banana', 'Cherry'], $this->titles($this->get('/gallery?sort=title')->assertOk()));
    }

    public function test_the_sort_choice_links_keep_filters_and_drop_the_page(): void
    {
        $this->item('Cherry', '2026-11-01 10:00:00.000000');

        $response = $this->get('/gallery?kind=widget&q=cher&page=2')->assertOk();
        $response->assertSee('href="/gallery?kind=widget&amp;q=cher&amp;sort=title"', false);
        $response->assertSee('href="/gallery?kind=widget&amp;q=cher"', false);
        $response->assertSee('aria-current="true"', false);

        $this->get('/gallery?sort=title&kind=widget')->assertOk()
            ->assertSee('name="sort" value="title"', false)
            ->assertSee('href="/gallery?kind=widget"', false)
            ->assertSee('href="/gallery?sort=title"', false);
    }

    public function test_the_home_pages_newest_row_takes_a_new_widget_and_keeps_six_cards(): void
    {
        $this->fullPage(6);
        $this->widget('New widget', '2026-11-20 10:00:00.000000');
        $this->widget('Old widget', '2026-09-01 10:00:00.000000');

        $titles = $this->titles($this->get('/')->assertOk()->assertDontSee('Featured'));
        $this->assertSame(['Newest', 'New widget', 'Item 1', 'Item 2', 'Item 3', 'Item 4', 'Item 5'], $titles);
    }

    public function test_the_kind_filter_with_both_kinds_present(): void
    {
        $this->item('A preset', '2026-11-01 10:00:00.000000');
        $this->widget('A widget card', '2026-11-05 10:00:00.000000');

        $this->assertSame(['A widget card'], $this->titles($this->get('/gallery?kind=widget')->assertOk()));
        $this->assertSame(['A preset'], $this->titles($this->get('/gallery?kind=preset')->assertOk()));
        $this->assertSame(['A widget card', 'A preset'], $this->titles($this->get('/gallery?kind=preset&kind=widget')->assertOk()));
    }

    /** The labels of the chips in the Kind row. */
    private function kindChips(string $url = '/gallery'): array
    {
        $html = (string) $this->get($url)->assertOk()->getContent();
        preg_match('~Kind</span>(.*?)</div>~s', $html, $row);
        preg_match_all('~<a [^>]*>([^<]+)</a>~', $row[1], $m);

        return $m[1];
    }

    public function test_the_kind_row_has_a_chip_only_for_kinds_with_items(): void
    {
        $this->item('A preset', '2026-11-01 10:00:00.000000');
        $this->item('A challenge', '2026-11-02 10:00:00.000000', ['kind' => 'challenge']);
        $this->item('Gone', '2026-11-03 10:00:00.000000', ['kind' => 'scenario', 'deleted_at' => '2026-11-04 10:00:00.000000']);

        $this->assertSame(['Presets', 'Challenges'], $this->kindChips());
    }

    public function test_the_kind_row_is_left_out_when_it_would_have_no_chips(): void
    {
        $this->get('/gallery')->assertOk()->assertDontSee('Kind</span>', false);

        $this->widget('A widget card', '2026-11-03 10:00:00.000000');
        $this->get('/gallery')->assertOk()->assertSee('Kind</span>', false);
    }

    public function test_facets_cached_before_kinds_existed_are_not_served(): void
    {
        HubCache::remember('gallery:facets', [HubCache::ITEMS], HubCache::HOURS, fn () => ['games' => [], 'maps' => []]);
        $this->item('A preset', '2026-11-01 10:00:00.000000');

        $this->assertSame(['Presets'], $this->kindChips());
    }

    public function test_kinds_are_not_cut_off_by_a_thousand_map_names(): void
    {
        $this->item('A preset', '2026-11-01 10:00:00.000000');
        $template = (array) DB::table('item')->first();
        // Worked out by the database from the title and description.
        unset($template['search_text']);
        $rows = [];
        for ($i = 1; $i <= 1001; $i++) {
            $rows[] = array_merge($template, ['id' => sprintf('22222222-2222-4222-8222-%012d', $i), 'map_name' => sprintf('A map %04d', $i)]);
        }
        foreach (array_chunk($rows, 100) as $chunk) {
            DB::table('item')->insert($chunk);
        }

        $this->assertSame(['Presets'], $this->kindChips());
    }

    public function test_the_widgets_chip_shows_only_when_a_widget_is_listed(): void
    {
        $this->item('A preset', '2026-11-01 10:00:00.000000');
        $this->widget('Hidden widget', '2026-11-02 10:00:00.000000', [], ['state' => 'removed']);
        $this->assertSame(['Presets'], $this->kindChips());

        $this->widget('A widget card', '2026-11-03 10:00:00.000000');
        $this->assertSame(['Presets', 'Widgets'], $this->kindChips());
    }

    public function test_a_selected_kind_keeps_its_chip_with_no_items_and_the_url_still_accepts_it(): void
    {
        $this->item('A preset', '2026-11-01 10:00:00.000000');

        $this->assertSame(['Presets', 'Compound parts'], $this->kindChips('/gallery?kind=module'));
        $this->assertSame(['Presets', 'Widgets'], $this->kindChips('/gallery?kind=widget'));
    }

    public function test_the_game_filter_with_both_kinds_present(): void
    {
        $this->item('BAR preset', '2026-11-01 10:00:00.000000');
        $this->item('ZK preset', '2026-11-02 10:00:00.000000', ['game_key' => 'zk', 'game_name' => 'Zero-K']);
        $this->widget('BAR widget', '2026-11-03 10:00:00.000000', [self::BAR]);
        $this->widget('ZK widget', '2026-11-04 10:00:00.000000', [self::ZK]);
        $this->widget('Any game widget', '2026-11-05 10:00:00.000000');

        $this->assertSame(['Any game widget', 'BAR widget', 'BAR preset'], $this->titles($this->get('/gallery?game=byar')->assertOk()));
        $this->assertSame(['Any game widget', 'ZK widget', 'ZK preset'], $this->titles($this->get('/gallery?game=zk')->assertOk()));
    }

    public function test_the_author_filter_with_both_kinds_present(): void
    {
        $this->item('Owner preset', '2026-11-01 10:00:00.000000');
        $this->item('Other preset', '2026-11-02 10:00:00.000000', ['author_name' => 'Other']);
        $this->widget('Owner widget', '2026-11-03 10:00:00.000000', [], ['author' => 'Owner']);
        $this->widget('Someone widget', '2026-11-04 10:00:00.000000');

        $this->assertSame(['Owner widget', 'Owner preset'], $this->titles($this->get('/gallery?author=Owner')->assertOk()));
    }

    public function test_the_search_filter_with_both_kinds_present(): void
    {
        $this->item('Lobster rush', '2026-11-01 10:00:00.000000');
        $this->item('Turtle plan', '2026-11-02 10:00:00.000000');
        $this->widget('Lobster counter', '2026-11-03 10:00:00.000000');
        $this->widget('Clock', '2026-11-04 10:00:00.000000');

        $this->assertSame(['Lobster counter', 'Lobster rush'], $this->titles($this->get('/gallery?q=lobster')->assertOk()));
    }

    public function test_screen_readers_still_hear_that_an_item_is_featured(): void
    {
        $this->item('Featured item', '2026-11-01 10:00:00.000000', ['featured_at' => '2026-11-02 10:00:00.000000']);

        $this->get('/gallery')->assertOk()->assertSee('<span class="sr-only">Featured</span>', false);
    }

    public function test_each_cards_picture_links_where_its_title_does_but_only_for_the_pointer(): void
    {
        $this->item('A preset', '2026-11-01 10:00:00.000000');
        $this->widget('A widget card', '2026-11-05 10:00:00.000000');
        $this->widget('Pictured widget', '2026-11-06 10:00:00.000000', [], [
            'image_path' => 'widgets/card.png', 'image_hash' => str_repeat('cd', 32), 'image_staged_tier' => 'bucket',
        ]);

        $html = (string) $this->get('/gallery')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<a href="/item/11111111-1111-4111-8111-000000000001" class="relative block" tabindex="-1" aria-hidden="true">(?:(?!</a>).)*<(?:img|svg|div)#s', $html);
        $this->assertMatchesRegularExpression('#<a href="/widget/cccccccc-0000-4000-8000-000000000003" class="block" tabindex="-1" aria-hidden="true">(?:(?!</a>).)*<img #s', $html);
        // A widget with no picture gets no empty link.
        $this->assertSame(1, substr_count($html, 'href="/widget/cccccccc-0000-4000-8000-000000000002"'));
    }

    public function test_a_filtered_gallery_says_how_many_things_match(): void
    {
        $this->item('Lobster rush', '2026-11-01 10:00:00.000000');
        $this->widget('Lobster counter', '2026-11-03 10:00:00.000000');
        $this->widget('Clock', '2026-11-04 10:00:00.000000');

        $this->get('/gallery?q=lobster')->assertOk()->assertSee('2 matches');
        $this->get('/gallery')->assertOk()->assertDontSee('matches');
    }

    public function test_a_unit_tweak_project_and_a_widget_with_no_picture_show_their_kind_glyph(): void
    {
        $this->item('No AKs', '2026-11-01 10:00:00.000000', ['kind' => 'mod-project']);
        $this->widget('Plain widget', '2026-11-02 10:00:00.000000');

        $html = (string) $this->get('/gallery')->assertOk()->getContent();

        // The empty art box of each card carries an icon, not nothing.
        $this->assertSame(2, preg_match_all('#justify-center[^"]*bg-neutral-900"[^>]*>\s*<svg #', $html));
    }

    public function test_a_profile_shows_its_cards_under_the_accounts_name_now(): void
    {
        $this->item('Renamed plan', '2026-11-01 10:00:00.000000', ['author_name' => 'Old name']);

        $this->followingRedirects()->get('/profile/'.self::AUTHOR)->assertOk()
            ->assertSee('Renamed plan')
            ->assertSee('>Owner</a>', false)
            ->assertDontSee('Old name');
    }

    public function test_a_gallery_of_one_kind_is_named_after_it_and_its_cards_drop_the_kind_label(): void
    {
        $this->widget('Plain widget', '2026-11-02 10:00:00.000000');

        $this->get('/gallery?kind=widget')->assertOk()
            ->assertSee('<title>Widgets', false)
            ->assertDontSee('absolute right-2 top-2', false);
        $this->get('/gallery')->assertOk()->assertSee('absolute right-2 top-2', false);
    }

    public function test_a_challenge_gallery_names_each_mode_without_a_link_that_cannot_filter_by_it(): void
    {
        $this->item('Galaxy run', '2026-11-01 10:00:00.000000', ['kind' => 'challenge', 'mode' => 'conquest']);

        $this->get('/gallery?kind=challenge')->assertOk()
            ->assertSee('Conquest challenge</span>', false)
            ->assertDontSee('class="absolute right-2 top-2 flex items-center gap-1.5 rounded border border-neutral-700 bg-black/80 px-2 py-1 text-sm text-neutral-200 transition-colors', false);
    }

    public function test_widgets_alone_sort_by_title_without_regard_to_case(): void
    {
        foreach (['delta', 'Echo', 'alpha', 'Charlie'] as $title) {
            $this->widget($title, '2026-11-01 10:00:00.000000');
        }

        $this->assertSame(['alpha', 'Charlie', 'delta', 'Echo'], $this->titles($this->get('/gallery?sort=title')->assertOk()));
    }

    public function test_items_widgets_and_skins_share_one_title_order(): void
    {
        $this->item('apple', '2026-11-01 10:00:00.000000');
        $this->item('Zebra', '2026-11-01 10:00:00.000000');
        $this->widget('Éclair', '2026-11-01 10:00:00.000000');
        $this->widget('banana', '2026-11-01 10:00:00.000000');
        $this->skin('Fig', '2026-11-01 10:00:00.000000');
        $this->item('éclipse', '2026-11-01 10:00:00.000000');

        $this->assertSame(
            ['apple', 'banana', 'Éclair', 'éclipse', 'Fig', 'Zebra'],
            array_map(html_entity_decode(...), $this->titles($this->get('/gallery?sort=title')->assertOk())),
        );
    }

    public function test_a_page_past_the_last_says_so(): void
    {
        $this->item('Only item', '2026-11-01 10:00:00.000000');

        $this->get('/gallery?page=999')->assertOk()
            ->assertSee('That page is past the last item.')
            ->assertSee('Back to the first page')
            ->assertDontSee('Nothing has been published yet.');
    }

    public function test_an_empty_gallery_says_nothing_is_published(): void
    {
        $this->get('/gallery?page=999')->assertOk()->assertSee('Nothing has been published yet.')->assertDontSee('past the last');
    }
}
