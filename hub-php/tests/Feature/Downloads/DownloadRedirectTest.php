<?php

namespace Tests\Feature\Downloads;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\Concerns\SeedsMapRows;
use Tests\TestCase;

/** The counted download links on the map and game pages. */
class DownloadRedirectTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameCatalogue;
    use SeedsMapRows;

    private const COMET = 'Comet Catcher Remake 1.8';

    private const MAP_ID = 'aaaaaaaa-0000-0000-0000-000000000001';

    private const GAME_ID = 'bbbbbbbb-0000-0000-0000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedMapLicence();
        $this->seedMap(self::MAP_ID, self::COMET, 'comet', [
            'display_name' => 'Comet Catcher Remake', 'description' => 'A remake', 'archive_filename' => 'comet.sd7', 'height_elmos' => 10240,
        ]);
        DB::table('map_download_source')->insert([
            ['map_id' => self::MAP_ID, 'kind' => 'url', 'value' => 'https://owner.test/comet.sd7', 'filename' => 'comet.sd7', 'sort_order' => 0],
            ['map_id' => self::MAP_ID, 'kind' => 'github', 'value' => 'owner/comet', 'filename' => null, 'sort_order' => 1],
        ]);
        // The hub mirrors' copies, which the map's facts put before the owner's downloads.
        $this->seedMapArchive(self::COMET, ['https://one.test', 'https://two.test']);

        DB::table('game')->insert($this->gameRow(self::GAME_ID, 'BA', ['display_name' => 'Balanced Annihilation']));
        DB::table('game_download_source')->insert([
            ['id' => 1, 'game_id' => self::GAME_ID, 'kind' => 'rapid', 'value' => 'ba:stable', 'asset' => null, 'filename' => null, 'sort_order' => 0],
            ['id' => 2, 'game_id' => self::GAME_ID, 'kind' => 'url', 'value' => 'https://ba.test/ba.sdz', 'asset' => null, 'filename' => 'ba.sdz', 'sort_order' => 1],
        ]);
    }

    /** @return list<array{0: string, 1: string, 2: int}> kind, target id and count per counted row */
    private function counted(): array
    {
        return DB::table('download_day')->get()->map(fn ($row) => [$row->kind, $row->target_id, (int) $row->count])->all();
    }

    public function test_a_map_download_redirects_to_its_href_and_counts_once(): void
    {
        $this->get('/map/comet/download/2')->assertRedirect('https://owner.test/comet.sd7')->assertStatus(302);
        $this->assertSame([['map', self::MAP_ID, 1]], $this->counted());
        $this->get('/map/comet/download/3')->assertRedirect('https://github.com/owner/comet/releases');
    }

    public function test_a_maps_mirror_copies_come_before_the_downloads_added_by_hand(): void
    {
        $this->get('/map/comet/download/0')->assertRedirect('https://one.test/maps/comet.sd7');
        $this->get('/map/comet/download/1')->assertRedirect('https://two.test/maps/comet.sd7');
    }

    public function test_a_map_mirror_download_goes_to_one_of_its_mirrors_and_counts(): void
    {
        $location = $this->get('/map/comet/mirror')->assertStatus(302)->headers->get('Location');
        $this->assertContains($location, ['https://one.test/maps/comet.sd7', 'https://two.test/maps/comet.sd7']);
        $this->assertSame([['map', self::MAP_ID, 1]], $this->counted());
    }

    public function test_a_map_mirror_download_spreads_across_the_mirrors(): void
    {
        $seen = [];
        for ($i = 0; $i < 50; $i++) {
            $seen[$this->get('/map/comet/mirror')->headers->get('Location')] = true;
        }
        $this->assertCount(2, $seen);
    }

    public function test_a_map_mirror_download_with_no_mirror_copy_goes_to_the_map_page_uncounted(): void
    {
        DB::table('archive_mirror')->delete();
        $this->get('/map/comet/mirror')->assertRedirect('/map/comet');
        $this->assertSame([], $this->counted());
        $this->get('/map/nothing/mirror')->assertNotFound();
    }

    public function test_a_map_download_past_the_end_or_for_an_unknown_map_is_not_found(): void
    {
        $this->get('/map/comet/download/4')->assertNotFound();
        $this->assertSame([], $this->counted());
        $this->get('/map/nothing/download/0')->assertNotFound();
    }

    public function test_the_redirect_happens_when_counting_fails(): void
    {
        $this->failQueriesOn('download_seen');
        $this->get('/map/comet/download/2')->assertRedirect('https://owner.test/comet.sd7');
        $this->assertSame([], $this->counted());
    }

    public function test_the_map_page_links_through_the_counter(): void
    {
        $this->get('/map/comet')->assertOk()
            ->assertSee('/map/comet/download/0', false)
            ->assertSee('nofollow noreferrer', false);
    }

    public function test_a_game_download_redirects_by_index_and_rapid_is_not_found(): void
    {
        $this->get('/games/BA/download/1')->assertRedirect('https://ba.test/ba.sdz');
        $this->assertSame([['game', self::GAME_ID, 1]], $this->counted());
        $this->get('/games/BA/download/0')->assertNotFound();
        $this->get('/games/BA/download/2')->assertNotFound();
        $this->get('/games/nothing/download/0')->assertNotFound();
    }

    public function test_every_download_route_asks_crawlers_not_to_index_or_follow(): void
    {
        foreach (['/map/comet/download/0', '/map/comet/mirror', '/games/BA/download/1'] as $path) {
            $this->get($path)->assertStatus(302)->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        }
        // A missing download says the same.
        $this->get('/map/comet/download/4')->assertNotFound()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    }

    public function test_the_pages_stay_open_to_crawlers(): void
    {
        $this->get('/map/comet')->assertOk()->assertHeaderMissing('X-Robots-Tag');
        $this->get('/games/BA')->assertOk()->assertHeaderMissing('X-Robots-Tag');
    }

    public function test_a_crawlers_download_is_sent_on_but_not_counted(): void
    {
        $googlebot = 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)';
        $this->withHeader('User-Agent', $googlebot)->get('/map/comet/download/2')->assertRedirect('https://owner.test/comet.sd7');
        $this->withHeader('User-Agent', $googlebot)->get('/games/BA/download/1')->assertRedirect('https://ba.test/ba.sdz');
        $this->assertSame([], $this->counted());

        $firefox = 'Mozilla/5.0 (X11; Linux x86_64; rv:133.0) Gecko/20100101 Firefox/133.0';
        $this->withHeader('User-Agent', $firefox)->get('/map/comet/download/0');
        $this->assertSame([['map', self::MAP_ID, 1]], $this->counted());
    }

    public function test_a_crawler_telling_coilbox_of_a_download_is_answered_but_not_counted(): void
    {
        $this->withHeader('User-Agent', 'GPTBot/1.2')->postJson('/api/v1/maps/downloaded', ['name' => self::COMET])->assertNoContent();
        $this->assertSame([], $this->counted());
    }

    public function test_the_game_page_links_through_the_counter(): void
    {
        $this->get('/games/BA')->assertOk()
            ->assertSee('/games/BA/download/1', false)
            ->assertDontSee('/games/BA/download/0', false)
            ->assertSee('nofollow noreferrer', false);
    }
}
