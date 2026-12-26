<?php

namespace Tests\Feature\Widgets;

use App\Domain\Widgets\Widgets;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Moderation\ModerationTestCase;

/** Widget listings (#710): the page, the gallery and its game filter, and `GET /api/v1/widgets/{id}`. */
class WidgetListingTest extends ModerationTestCase
{
    use RefreshDatabase;

    private const WIDGET = 'cccccccc-0000-4000-8000-00000000000c';

    private const REMOVED = 'cccccccc-0000-4000-8000-00000000000d';

    private const BAR = 'aaaaaaaa-1111-4000-8000-000000000001';

    private const ZK = 'aaaaaaaa-1111-4000-8000-000000000002';

    private const SOURCE = 'https://gist.githubusercontent.com/someone/abc/raw/unit_stats.lua';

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
        $this->widget(self::WIDGET, ['title' => 'Unit stats panel', 'licence' => 'GPL-2.0-or-later'], [self::BAR]);
        $this->widget(self::REMOVED, ['title' => 'Gone widget', 'state' => 'removed'], [self::BAR]);
    }

    /**
     * @param  array<string, mixed>  $over
     * @param  list<string>  $games
     */
    private function widget(string $id, array $over = [], array $games = []): void
    {
        DB::table('widget')->insert($over + [
            'id' => $id, 'source_url' => self::SOURCE, 'title' => 'A widget', 'description' => 'Shows unit stats on hover',
            'author' => 'Someone', 'state' => 'listed', 'sha256' => str_repeat('ab', 32), 'size' => 12345,
            'fetched_at' => '2026-11-20 08:00:00.000000',
            'created_at' => '2026-11-19 10:00:00.000000', 'updated_at' => '2026-11-20 08:00:00.000000',
        ]);
        foreach ($games as $game) {
            DB::table('widget_game')->insert(['widget_id' => $id, 'game_id' => $game]);
        }
    }

    public function test_the_page_shows_the_listing_with_its_source_and_an_import_link(): void
    {

        $this->get('/widget/'.self::WIDGET)->assertOk()
            ->assertSee('Unit stats panel')
            ->assertSee('Shows unit stats on hover')
            ->assertSee('Someone')
            ->assertSee('Beyond All Reason')
            ->assertSee('GPL-2.0-or-later')
            ->assertSee('12,345 bytes')
            ->assertSee(str_repeat('ab', 32))
            ->assertSee('href="'.self::SOURCE.'"', false)
            ->assertSee('coilbox://import?url='.rawurlencode('https://hub.test/api/v1/widgets/'.self::WIDGET), false)
            ->assertDontSee('has not been able to read');
    }

    public function test_the_page_says_since_when_the_source_could_not_be_reached(): void
    {
        DB::table('widget')->where('id', self::WIDGET)->update(['fetch_error' => 'HTTP 404', 'fetch_error_at' => '2026-11-25 09:30:00.000000']);

        $this->get('/widget/'.self::WIDGET)->assertOk()
            ->assertSee('Unit stats panel')
            ->assertSee('The hub has not been able to read the widget file since')
            ->assertSee('datetime="2026-11-25T09:30:00Z"', false);
    }

    public function test_an_error_older_than_the_last_good_fetch_is_not_shown(): void
    {
        DB::table('widget')->where('id', self::WIDGET)->update(['fetch_error' => 'HTTP 500', 'fetch_error_at' => '2026-11-18 09:30:00.000000']);

        $this->get('/widget/'.self::WIDGET)->assertOk()->assertDontSee('has not been able to read');
    }

    public function test_a_missing_or_removed_listing_has_no_page(): void
    {

        $this->get('/widget/'.self::REMOVED)->assertNotFound();
        $this->get('/widget/not-a-widget')->assertNotFound();
    }

    public function test_the_gallery_lists_widgets_and_its_game_filter_applies_to_them(): void
    {
        $this->widget('cccccccc-0000-4000-8000-00000000000e', ['title' => 'Zero-K helper', 'created_at' => '2026-11-21 10:00:00.000000'], [self::ZK]);

        $this->get('/gallery')->assertOk()->assertSee('Unit stats panel')->assertSee('Zero-K helper')->assertDontSee('Gone widget')
            ->assertSee('href="/gallery?game=byar"', false)->assertSee('href="/gallery?kind=widget"', false);
        $this->get('/gallery?game=byar')->assertOk()->assertSee('Unit stats panel')->assertDontSee('Zero-K helper');
        $this->get('/gallery?game=zk')->assertOk()->assertSee('Zero-K helper')->assertDontSee('Unit stats panel');
        $this->get('/gallery?kind=widget&game=byar')->assertOk()->assertSee('Unit stats panel')->assertDontSee('Nothing matches that yet.');
    }

    public function test_a_game_filter_keeps_widgets_made_for_no_particular_game(): void
    {
        $this->widget('cccccccc-0000-4000-8000-00000000000e', ['title' => 'Zero-K helper', 'created_at' => '2026-11-21 10:00:00.000000'], [self::ZK]);
        $this->widget('cccccccc-0000-4000-8000-00000000000f', ['title' => 'Any game clock', 'created_at' => '2026-11-22 10:00:00.000000']);

        $this->get('/gallery?game=byar')->assertOk()->assertSee('Unit stats panel')->assertSee('Any game clock')->assertDontSee('Zero-K helper');
        $this->get('/gallery?kind=widget&game=zk')->assertOk()->assertSee('Zero-K helper')->assertSee('Any game clock')->assertDontSee('Unit stats panel');
    }

    public function test_the_page_names_a_declared_game_as_made_for_and_shows_nothing_for_no_game(): void
    {
        $this->get('/widget/'.self::WIDGET)->assertOk()->assertSee('Made for')->assertSee('Beyond All Reason');

        DB::table('widget_game')->delete();
        $this->get('/widget/'.self::WIDGET)->assertOk()->assertDontSee('Made for')->assertDontSee('Beyond All Reason');
        $this->getJson('/api/v1/widgets/'.self::WIDGET)->assertOk()->assertJsonPath('games', []);
    }

    public function test_a_hidden_game_is_left_off_until_it_is_shown_again(): void
    {
        $this->widget('cccccccc-0000-4000-8000-00000000000e', ['title' => 'Two game helper', 'source_url' => self::SOURCE.'2'], [self::BAR, self::ZK]);
        $shown = function (bool $bar) {
            $see = $bar ? 'assertSee' : 'assertDontSee';
            $this->get('/widget/'.self::WIDGET)->assertOk()->{$see}('Beyond All Reason');
            $this->get('/gallery?kind=widget')->assertOk()->assertSee('Unit stats panel')->{$see}('Beyond All Reason');
            $this->getJson('/api/v1/widgets/'.self::WIDGET)->assertOk()->assertJsonPath('games', $bar ? ['byar'] : []);
            $rows = collect($this->getJson('/api/v1/items?kind=widget')->assertOk()->json('items'))->keyBy('title');
            $this->assertSame($bar ? 'byar' : null, $rows['Unit stats panel']['game_key']);
            // With one of its two games hidden, a widget is made for the other alone.
            $this->assertSame($bar ? null : 'zk', $rows['Two game helper']['game_key']);
            $this->assertSame($bar ? ['Beyond All Reason'] : [], array_column(Widgets::find(self::WIDGET)['games'], 'name'));
            $this->assertSame($bar, in_array('byar', Widgets::gameKeys(), true));
        };

        DB::table('game')->where('id', self::BAR)->update(['hidden_at' => '2026-11-21 10:00:00.000000']);
        $shown(false);
        // A widget whose only game is hidden is not one made for no particular game.
        $this->get('/gallery?game=zk')->assertOk()->assertDontSee('Unit stats panel')->assertSee('Two game helper');
        $this->get('/gallery?game=byar')->assertOk()->assertDontSee('Unit stats panel')->assertDontSee('Two game helper');

        DB::table('game')->where('id', self::BAR)->update(['hidden_at' => null]);
        $shown(true);
        $this->get('/gallery?game=byar')->assertOk()->assertSee('Unit stats panel')->assertSee('Two game helper');
    }

    public function test_filters_widgets_do_not_carry_leave_them_out(): void
    {

        $this->get('/gallery?kind=preset')->assertOk()->assertDontSee('Unit stats panel');
        $this->get('/gallery?tag=eco')->assertOk()->assertDontSee('Unit stats panel');
        $this->get('/gallery?q=stats')->assertOk()->assertSee('Unit stats panel');
        $this->get('/gallery?q=nothing+like+it')->assertOk()->assertDontSee('Unit stats panel');
        $this->get('/gallery?author=Someone')->assertOk()->assertSee('Unit stats panel');
    }

    public function test_the_api_answers_a_listing_without_sign_in(): void
    {
        $this->getJson('/api/v1/widgets/'.self::WIDGET)->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertExactJson([
                'id' => self::WIDGET,
                'source_url' => self::SOURCE,
                'title' => 'Unit stats panel',
                'description' => 'Shows unit stats on hover',
                'author' => 'Someone',
                'licence' => 'GPL-2.0-or-later',
                'games' => ['byar'],
                'sha256' => str_repeat('ab', 32),
                'size' => 12345,
                'fetched_at' => '2026-11-20T08:00:00Z',
            ]);
    }

    public function test_the_api_answers_404_for_a_missing_or_removed_listing(): void
    {
        $this->getJson('/api/v1/widgets/'.self::REMOVED)->assertNotFound()->assertJsonPath('error', 'Widget not found.');
        $this->getJson('/api/v1/widgets/cccccccc-0000-4000-8000-0000000000ff')->assertNotFound();
    }
}
