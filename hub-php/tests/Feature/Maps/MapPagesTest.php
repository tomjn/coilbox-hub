<?php

namespace Tests\Feature\Maps;

use App\Domain\Maps\Listing;
use App\Support\HubCache;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SearchesCommittedRows;
use Tests\Concerns\SeedsMapRows;
use Tests\TestCase;

/** `/maps` and `/map/{slug}` read from the database. Ports the page cases of `lib/maps/page.test.ts`. */
class MapPagesTest extends TestCase
{
    use RefreshDatabase;
    use SearchesCommittedRows;
    use SeedsMapRows;

    private const COMET = 'Comet Catcher Remake 1.8';

    private const COMET_ID = 'aaaaaaaa-0000-0000-0000-000000000001';

    /** The map the page tests read, with the facts its page shows. @param array<string, mixed> $over */
    private function holdComet(array $over = []): void
    {
        $this->seedMap(self::COMET_ID, self::COMET, 'comet', $over + [
            'display_name' => 'Comet Catcher Remake', 'description' => 'A remake', 'archive_filename' => 'comet.sd7',
            'width_elmos' => 6144, 'height_elmos' => 10240, 'world_height_min' => -120.5, 'world_height_max' => 890,
            'min_wind' => 5, 'max_wind' => 25, 'tidal_strength' => 18, 'void_water' => true, 'curated_tags' => '["water map"]',
        ]);
        $this->seedCredits(self::COMET_ID, [['Beherith', 'beherith']]);
        DB::table('map_point')->insert(['map_id' => self::COMET_ID, 'kind' => 'start', 'ordinal' => 0, 'x' => 512.0, 'z' => 512.0]);
        $this->seedMapMirrorHost();
    }

    public function test_owner_and_mirror_sources_are_labelled_with_their_host(): void
    {
        $this->holdComet();
        DB::table('map_download_source')->insert(['map_id' => self::COMET_ID, 'kind' => 'url', 'value' => 'https://owner.test/comet.sd7', 'filename' => 'comet.sd7', 'sort_order' => 0]);
        $this->seedMapArchive(self::COMET, ['https://mirror-a.test', 'https://mirror-b.test']);

        $this->get('/map/comet')
            ->assertOk()
            ->assertSee('Download comet.sd7 from mirror-a.test', false)
            ->assertSee('Download comet.sd7 from mirror-b.test', false)
            ->assertSee('Download comet.sd7 from owner.test', false);
    }

    public function test_a_slug_nothing_is_stored_under_is_not_found(): void
    {
        $this->get('/map/nothing')->assertNotFound();
    }

    public function test_a_map_that_is_not_listed_is_not_found(): void
    {
        $this->holdComet(['listed' => false]);
        $this->get('/map/comet')->assertNotFound();

        DB::table('map')->where('map_name', self::COMET)->update(['listed' => true]);
        Cache::flush();
        $this->get('/map/comet')->assertOk();

        // A licence row that denies the map does not take it down.
        $this->seedMapLicence(self::COMET, 'denied', 'denied');
        Cache::flush();
        $this->get('/map/comet')->assertOk();

        Cache::flush();
        $this->failQueriesOn('map');
        $this->get('/map/comet')->assertServerError();
    }

    public function test_a_failed_map_read_is_an_error_and_is_not_cached(): void
    {
        $this->holdComet();
        config(['app.debug' => false]);
        $this->failQueriesOn('map');
        $this->get('/map/comet')->assertServerError()->assertSee('Something went wrong')->assertSee('Try again');

        $this->failQueriesOn(null);
        $this->get('/map/comet')->assertOk();
    }

    public function test_a_failed_facts_read_is_an_error_and_is_not_cached(): void
    {
        $this->holdComet();
        $this->failQueriesOn('map_point');
        $this->get('/map/comet')->assertServerError();

        $this->failQueriesOn(null);
        $this->get('/map/comet')->assertOk();
    }

    public function test_a_page_without_its_mirror_links_is_not_cached(): void
    {
        $this->holdComet();
        $this->failQueriesOn('map_mirror_host');
        $this->get('/map/comet')->assertOk()->assertDontSee('Look for it on hakora');

        $this->failQueriesOn(null);
        $this->get('/map/comet')->assertOk()->assertSee('Look for it on hakora');
    }

    public function test_a_page_without_its_picture_is_not_cached(): void
    {
        $this->holdComet();
        $this->seedMapPicture(self::COMET);
        $this->failQueriesOn('asset');
        $this->get('/map/comet')->assertOk()->assertDontSee('maps/comet.webp', false);

        $this->failQueriesOn(null);
        $this->get('/map/comet')->assertOk()->assertSee('maps/comet.webp', false);
    }

    public function test_an_unknown_slug_is_cached_as_not_found(): void
    {
        $this->get('/map/comet')->assertNotFound();

        $this->holdComet();
        $this->get('/map/comet')->assertNotFound();
    }

    public function test_a_map_that_is_not_listed_has_no_card_on_any_listing(): void
    {
        $this->seedRow('star', 'Star Map', '2026-01-01 00:00:00.000000');
        $this->seedRow('gone-featured', 'Gone Featured', '2026-02-01 00:00:00.000000');
        $this->seedRow('gone-new', 'Gone New');
        $this->seedMapArchive('Gone New', ['https://one.example'], 'gone.sd7');
        DB::table('map')->whereIn('slug', ['gone-featured', 'gone-new'])->update(['listed' => false]);

        foreach (['/maps', '/maps?sort=name', '/maps?sort=popular-month', '/maps?featured=1'] as $url) {
            $this->get($url)->assertOk()->assertSee('href="/map/star"', false)->assertDontSee('/map/gone-', false);
        }
        $this->get('/maps?sort=uploaded')->assertOk()->assertDontSee('/map/gone-', false);
        $this->get('/maps')->assertSee('Page 1 of 1, 1 map')->assertDontSee('Newest uploads');
    }

    public function test_a_map_page_shows_the_facts_the_catalog_holds(): void
    {
        $this->holdComet();

        $response = $this->get('/map/comet');

        $response->assertOk()
            ->assertSee('<title>Comet Catcher Remake - Coilbox Hub</title>', false)
            ->assertSee('<meta name="description" content="12 x 20, 1 player - A remake">', false)
            ->assertSee('<h1 class="break-words text-3xl font-semibold tracking-tight text-balance">Comet Catcher Remake</h1>', false)
            ->assertSee('5 to 25')
            ->assertSee('href="/maps?author=beherith"', false)
            ->assertSee('href="/maps?tag=water%20map"', false)
            ->assertSee('Look for it on hakora')
            ->assertSee('http://hakora.xyz/comet.sd7', false)
            ->assertSee('<dt class="text-sm uppercase tracking-wide text-neutral-400">Water</dt>', false)
            ->assertSee('name="map_id" value="aaaaaaaa-0000-0000-0000-000000000001"', false)
            // No minimap held, so the drawing at the catalog's shape, and no 3D view.
            ->assertSee('viewBox="0 0', false)
            ->assertDontSee('data-map-preview=', false)
            ->assertDontSee('Played on this map');
    }

    public function test_the_listing_shows_a_card_per_map_and_a_pager(): void
    {
        $this->seedMap(self::COMET_ID, self::COMET, 'comet', ['height_elmos' => 10240, 'featured_at' => '2026-01-01 00:00:00.000000']);
        $this->seedStarts(self::COMET_ID, 8);
        $this->seedCredits(self::COMET_ID, [['Beherith', 'beherith']]);

        $this->get('/maps?sort=players&size=medium')->assertOk()
            ->assertSee('<option value="players" selected>Players most first</option>', false)
            ->assertSee('href="/map/comet"', false)
            ->assertSee('8 players')
            ->assertSee('Featured')
            // The card is the title and one line of size and starts. Authors and tags are on the map page.
            ->assertSee('title="Comet Catcher Remake 1.8"', false)
            ->assertSee('12 x 20 &middot; 8 players</p>', false)
            ->assertDontSee('href="/maps?author=beherith', false)
            ->assertDontSee('>medium</a>', false)
            ->assertSee('Page 1 of 1, 1 map')
            ->assertSee('>Clear</a>', false)
            ->assertDontSee('href="/map/comet/mirror"', false);
    }

    public function test_a_map_a_mirror_holds_gets_a_download_button(): void
    {
        $this->seedMap(self::COMET_ID, self::COMET, 'comet', ['height_elmos' => 10240]);
        $this->seedStarts(self::COMET_ID, 8);
        $this->seedMapArchive(self::COMET, ['https://one.example', 'https://two.example']);

        $this->get('/maps?size=medium')->assertOk()
            // Through the counter, which picks a mirror at random.
            ->assertSee('href="/map/comet/mirror" rel="nofollow noreferrer"', false)
            ->assertDontSee('one.example', false)
            ->assertSee('Download<span class="sr-only"> Comet Catcher Remake 1.8</span>', false);
    }

    public function test_the_filter_bar(): void
    {
        $html = $this->get('/maps?play=1v1&tag=tidal')->assertOk()
            ->assertSee('<input type="hidden" name="play" value="1v1">', false)
            ->assertSee('<input type="hidden" name="tag" value="tidal">', false)
            ->assertSee('data-submit-on-change', false)
            ->assertSee('<details', false)
            ->assertDontSee('<details open', false)
            ->getContent();

        // The pager also uses aria-current, so each chip anchor is matched whole.
        foreach (['1v1', 'Tidal'] as $label) {
            $this->assertMatchesRegularExpression('#<a href="[^"]*"[^>]*aria-current="true"[^>]*>'.$label.'</a>#', $html);
        }
        $this->assertDoesNotMatchRegularExpression('#<a [^>]*aria-current="true"[^>]*>Team</a>#', $html);
        $this->assertMatchesRegularExpression('#<a [^>]*>Team</a>#', $html);

        $this->get('/maps?author=x')->assertOk()->assertSee('<details open', false);
    }

    public function test_the_search_box_takes_its_own_row_on_phones(): void
    {
        $this->get('/maps')->assertOk()->assertSee('w-full min-w-0 sm:w-auto sm:min-w-48 sm:max-w-sm sm:flex-1', false);
    }

    public function test_the_form_wraps_below_the_chips_when_the_search_would_be_too_narrow(): void
    {
        $this->get('/maps?author=x')->assertOk()
            ->assertSee('flex flex-wrap items-baseline gap-2', false)
            ->assertSee('w-full min-w-0 flex-wrap items-center gap-2 sm:w-auto sm:min-w-auto sm:flex-auto', false)
            ->assertSee('[contain:inline-size]', false);
    }

    public function test_the_listing_grid_has_two_columns_on_phones(): void
    {
        $this->seedRow('plain', 'Plain Map');

        $this->get('/maps?sort=size')->assertOk()
            ->assertSee('grid-cols-[repeat(auto-fill,minmax(min(200px,calc(50%_-_8px)),1fr))]', false);
    }

    public function test_extra_non_chip_tags_survive_a_search(): void
    {
        $this->get('/maps?tag=foo&tag=bar')->assertOk()
            ->assertSee('<input type="hidden" name="tag" value="bar">', false)
            ->assertDontSee('<input type="hidden" name="tag" value="foo">', false)
            ->assertSee('id="maps-tag" type="text" class="', false)
            ->assertSee('name="tag" value="foo"', false);
    }

    public function test_the_sort_has_an_apply_button_without_scripting(): void
    {
        $this->get('/maps')->assertOk()->assertSeeHtml('<noscript><button type="submit"');
    }

    public function test_section_rows_hide_overflow_with_css(): void
    {
        $this->holdSections(true);

        $this->get('/maps')->assertOk()->assertSee('class="map-row', false);
        $this->get('/maps')->assertSee('grid-cols-[repeat(auto-fill,minmax(min(200px,calc(50%_-_8px)),1fr))]', false);
        $this->assertMatchesRegularExpression('#<div class="map-row[^"]*">\s*<ul[ >]#', $this->get('/maps')->getContent());
    }

    public function test_a_map_page_shows_its_download_count(): void
    {
        $this->holdComet();
        DB::table('download_day')->insert([
            ['kind' => 'map', 'target_id' => 'aaaaaaaa-0000-0000-0000-000000000001', 'day' => now()->toDateString(), 'count' => 87],
            ['kind' => 'map', 'target_id' => 'aaaaaaaa-0000-0000-0000-000000000001', 'day' => now()->subDays(40)->toDateString(), 'count' => 1117],
        ]);

        $this->get('/map/comet')->assertOk()
            ->assertSee('>Downloads</dt>', false)
            ->assertSee('1,204, 87 in the last 30 days');
    }

    public function test_a_map_with_no_downloads_or_an_unreadable_count_shows_no_downloads_line(): void
    {
        $this->holdComet();
        $this->get('/map/comet')->assertOk()->assertDontSee('Downloads</dt>', false);

        Cache::flush();
        DB::table('download_day')->insert(['kind' => 'map', 'target_id' => self::COMET_ID, 'day' => now()->toDateString(), 'count' => 5]);
        $this->failQueriesOn('download_day');
        $this->get('/map/comet')->assertOk()->assertSee('Comet Catcher Remake')->assertDontSee('Downloads</dt>', false);
    }

    public function test_the_popular_sorts_are_kept_and_order_by_downloads_then_name(): void
    {
        foreach (['popular-month', 'popular-6-months'] as $sort) {
            $filters = Listing::parseFilters(['sort' => $sort]);
            $this->assertSame($sort, $filters['sort']);
            // The sort hides nothing, so the page still counts as unfiltered.
            $this->assertFalse(Listing::isFiltered($filters));
        }
        // The six month sort is the default, so with nothing else chosen it is the landing page.
        $this->assertFalse(Listing::isLanding(Listing::parseFilters(['sort' => 'popular-month'])));
        $this->assertTrue(Listing::isLanding(Listing::parseFilters([])));
        $this->assertTrue(Listing::isLanding(Listing::parseFilters(['sort' => 'popular-6-months'])));
        $this->assertFalse(Listing::isLanding(Listing::parseFilters(['sort' => 'name'])));

        $rows = [];
        foreach (['alpha', 'bravo', 'charlie', 'delta'] as $slug) {
            $rows[$slug] = ['id' => $this->seedRow($slug, ucfirst($slug).' Map')];
        }
        $day = fn (int $ago) => now()->subDays($ago)->toDateString();
        DB::table('download_day')->insert([
            // Charlie and bravo tie this month, so name order puts bravo first.
            ['kind' => 'map', 'target_id' => $rows['charlie']['id'], 'day' => $day(0), 'count' => 5],
            ['kind' => 'map', 'target_id' => $rows['bravo']['id'], 'day' => $day(3), 'count' => 5],
            // Delta's downloads are older than a month but inside six.
            ['kind' => 'map', 'target_id' => $rows['delta']['id'], 'day' => $day(60), 'count' => 9],
            // A game download never lifts a map.
            ['kind' => 'game', 'target_id' => $rows['alpha']['id'], 'day' => $day(0), 'count' => 50],
        ]);

        $order = function (?string $sort): array {
            $html = $this->get($sort === null ? '/maps' : '/maps?sort='.$sort)->assertOk()->assertSee('4 maps')->getContent();
            // The default sort opens the landing page, whose featured and newest rows come before the results.
            $at = strpos($html, 'aria-labelledby="maps-results"');
            $this->assertNotFalse($at);
            $results = substr($html, $at);
            preg_match_all('#href="/map/(alpha|bravo|charlie|delta)"#', $results, $m);

            return array_values(array_unique($m[1]));
        };
        $this->assertSame(['bravo', 'charlie', 'alpha', 'delta'], $order('popular-month'));
        $this->assertSame(['delta', 'bravo', 'charlie', 'alpha'], $order('popular-6-months'));
        // No sort is the six month order.
        $this->assertSame(['delta', 'bravo', 'charlie', 'alpha'], $order(null));

        // With the counts unreadable, the default falls back to name order instead of an error.
        Cache::flush();
        $this->failQueriesOn('download_day');
        $this->assertSame(['alpha', 'bravo', 'charlie', 'delta'], $order(null));
    }

    public function test_the_sort_control_labels_the_popular_sorts(): void
    {
        $this->get('/maps?sort=popular-month')->assertOk()
            ->assertSee('Popular this month')
            ->assertSee('Popular, last 6 months');
    }

    /**
     * Maps named after their slugs.
     *
     * @param  list<string>  $slugs
     */
    private function holdNamed(array $slugs): void
    {
        foreach ($slugs as $slug) {
            $this->seedRow($slug, ucfirst($slug).' Map');
        }
    }

    /** A map with a made up id, 10240 elmos long and so medium sized. Gives the id. */
    private function seedRow(string $slug, string $name, ?string $featured = null): string
    {
        static $next = 0;
        $id = sprintf('cccccccc-0000-4000-8000-%012d', ++$next);
        $this->seedMap($id, $name, $slug, ['height_elmos' => 10240, 'featured_at' => $featured]);
        $this->seedStarts($id, 8);

        return $id;
    }

    /**
     * Listed replays on a map, with their sides and the largest side's seats as the map totals keep them.
     */
    private function playedOn(string $slug, int $count, ?int $sides, ?int $largest, int $daysAgo = 1, string $state = 'listed'): void
    {
        static $next = 0;
        for ($i = 0; $i < $count; $i++) {
            $gameId = str_pad(dechex(++$next), 32, '0', STR_PAD_LEFT);
            DB::table('replay')->insert([
                'game_id' => $gameId, 'state' => $state, 'uploader' => str_repeat('u', 36), 'sha256' => str_repeat('a', 64),
                'size' => 1, 'upload_id' => str_repeat('u', 36), 'map' => ucfirst($slug).' Map',
                'started_at' => now('UTC')->subDays($daysAgo)->format('Y-m-d H:i:s'), 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('replay_map_share')->insert([
                'game_id' => $gameId, 'map' => ucfirst($slug).' Map', 'duration' => 60, 'starts' => '[]', 'layers' => '{}',
                'counted_at' => now(), 'sides' => $sides, 'largest_side' => $largest,
            ]);
        }
    }

    /** The slugs in the results grid, in order. @return list<string> */
    private function listed(string $url): array
    {
        $html = $this->get($url)->assertOk()->getContent();
        $at = strpos($html, 'aria-labelledby="maps-results"');
        if ($at === false) {
            return [];
        }
        preg_match_all('#href="/map/([a-z]+)"#', substr($html, $at), $m);

        return array_values(array_unique($m[1]));
    }

    public function test_the_played_sorts_order_by_matches_in_their_window_then_name(): void
    {
        $this->holdNamed(['alpha', 'bravo', 'charlie', 'delta', 'echo']);
        // Bravo and charlie tie this month, so name order puts bravo first.
        $this->playedOn('charlie', 2, 2, 1);
        $this->playedOn('bravo', 2, 2, 8, 29);
        // Delta's matches are older than a month but inside six, echo's older than both.
        $this->playedOn('delta', 3, 2, 1, 60);
        $this->playedOn('echo', 9, 2, 1, 200);
        // A match with no team sizes still counts. A replay that is not listed never does.
        $this->playedOn('delta', 1, null, null);
        $this->playedOn('alpha', 9, 2, 1, 1, 'removed');

        $this->assertSame(['bravo', 'charlie', 'delta', 'alpha', 'echo'], $this->listed('/maps?sort=played-month'));
        $this->assertSame(['delta', 'bravo', 'charlie', 'alpha', 'echo'], $this->listed('/maps?sort=played-6-months'));
        $this->get('/maps?sort=played-month')
            ->assertSee('<option value="played-month" selected>Most matches this month</option>', false)
            ->assertSee('Most matches, last 6 months');
        // The sort hides nothing.
        $this->assertFalse(Listing::isFiltered(Listing::parseFilters(['sort' => 'played-month'])));
        $this->assertFalse(Listing::isLanding(Listing::parseFilters(['sort' => 'played-month'])));
    }

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function teamSizes(): array
    {
        return [
            '1v1' => ['1v1', ['duel']],
            // Two to five seats on the largest side, however many sides.
            'small teams' => ['small', ['five', 'two']],
            'large teams' => ['large', ['six']],
            'free for all' => ['ffa', ['melee']],
        ];
    }

    #[DataProvider('teamSizes')]
    public function test_each_team_size_keeps_the_maps_it_is_played_most_on(string $size, array $expected): void
    {
        $this->holdNamed(['duel', 'five', 'level', 'melee', 'quiet', 'six', 'solo', 'two']);
        // Two 1v1s outnumber the one large team match.
        $this->playedOn('duel', 2, 2, 1);
        $this->playedOn('duel', 1, 2, 8);
        $this->playedOn('five', 1, 2, 5);
        $this->playedOn('six', 1, 2, 6);
        // Team games with more than two sides are team games, and exact sizes add up within a band.
        $this->playedOn('two', 1, 3, 2);
        $this->playedOn('two', 1, 2, 3);
        $this->playedOn('two', 1, 2, 1);
        $this->playedOn('melee', 1, 6, 1);
        // No size ahead of the rest, one side only more often than 1v1, and no replays.
        $this->playedOn('level', 1, 2, 1);
        $this->playedOn('level', 1, 4, 1);
        $this->playedOn('solo', 2, 1, 4);
        $this->playedOn('solo', 1, 2, 1);
        // A match with no team sizes says nothing about them.
        $this->playedOn('duel', 5, null, null);

        $this->assertSame($expected, $this->listed('/maps?played='.$size));
    }

    public function test_the_team_size_filter_keeps_the_chosen_order_and_counts_only_its_maps(): void
    {
        $this->holdNamed(['alpha', 'bravo', 'charlie', 'delta']);
        $this->playedOn('alpha', 1, 2, 1);
        $this->playedOn('charlie', 3, 2, 1);
        $this->playedOn('delta', 2, 2, 8);

        $this->assertSame(['charlie', 'alpha'], $this->listed('/maps?played=1v1&sort=played-month'));
        $this->assertSame(['alpha', 'charlie'], $this->listed('/maps?played=1v1&sort=name'));
        $this->get('/maps?played=1v1')->assertSee('Matching maps')->assertSee('2 maps</span>', false)
            ->assertSee('<details open', false)
            ->assertSee('<option value="1v1" selected>1v1</option>', false)
            ->assertSee('>Clear</a>', false);
        $this->get('/maps?played=ffa')->assertSee('No map matches that.');
    }

    public function test_an_unknown_team_size_is_dropped(): void
    {
        $filters = Listing::parseFilters(['played' => 'huge']);
        $this->assertNull($filters['played']);
        $this->assertFalse(Listing::isFiltered($filters));
        $this->assertSame('/maps?played=small&sort=name', Listing::filterHref(Listing::parseFilters(['played' => 'small']), ['sort' => 'name']));
    }

    public function test_replay_counts_are_read_once_per_listing_and_only_when_asked_for(): void
    {
        $this->holdNamed(['alpha', 'bravo']);
        $this->playedOn('alpha', 1, 2, 1);
        $reads = function (string $url): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url)->assertOk();
            DB::disableQueryLog();

            return count(array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'replay_map_share')));
        };

        $this->assertSame(1, $reads('/maps?played=1v1&sort=played-month'));
        $this->assertSame(0, $reads('/maps?sort=name'));
    }

    public function test_unreadable_replay_counts_say_the_catalog_could_not_be_read(): void
    {
        $this->holdNamed(['alpha']);
        $this->failQueriesOn('replay_map_share');

        $this->get('/maps?sort=played-month')->assertOk()->assertSee('The catalog could not be read just now.');
    }

    public function test_a_replay_listing_is_held_for_the_count_lifetime(): void
    {
        $this->holdNamed(['alpha', 'bravo']);
        $this->playedOn('alpha', 1, 2, 1);
        $this->assertSame(['alpha'], $this->listed('/maps?played=1v1'));

        $this->playedOn('bravo', 1, 2, 1);
        $this->assertSame(['alpha'], $this->listed('/maps?played=1v1'));
        $this->travel(HubCache::DOWNLOAD_COUNTS_FRESH + 1)->seconds();

        // Served once more as it was, then rebuilt after that response.
        $this->assertSame(['alpha'], $this->listed('/maps?played=1v1'));
        $this->assertSame(['alpha', 'bravo'], $this->listed('/maps?played=1v1'));
    }

    public function test_uploaded_sort_with_nothing_uploaded_says_no_match(): void
    {
        $this->get('/maps?sort=uploaded')->assertOk()->assertSee('No map matches that.');
    }

    /** @return array<string, mixed> */
    private static function row(string $slug, string $name, ?string $featured = null): array
    {
        return [
            'id' => 'id-'.$slug, 'map_name' => $name, 'slug' => $slug, 'display_name' => null,
            'width_elmos' => 6144, 'height_elmos' => 10240, 'tags' => ['medium'], 'start_positions' => 8,
            'author_keys' => [], 'author_names' => [], 'featured_at' => $featured,
        ];
    }

    /** A featured map, a plain one, and when `$uploaded` a map with a listed archive. */
    private function holdSections(bool $uploaded): void
    {
        $this->seedRow('star', 'Star Map', '2026-01-01 00:00:00.000000');
        $this->seedRow('plain', 'Plain Map');
        if ($uploaded) {
            $this->seedRow('fresh', 'Fresh Map');
            $this->seedMapArchive('Fresh Map', ['https://one.example'], 'fresh.sd7');
        }
    }

    public function test_the_first_page_shows_the_sections(): void
    {
        $this->holdSections(true);

        $this->get('/maps')->assertOk()
            ->assertSee('Featured')
            ->assertSee('View all featured')
            ->assertSee('href="/maps?featured=1"', false)
            ->assertSee('Newest uploads')
            ->assertSee('View all new uploads')
            ->assertSee('href="/maps?sort=uploaded"', false)
            ->assertSee('href="/map/fresh"', false);
    }

    public function test_sections_only_show_on_the_unfiltered_first_page(): void
    {
        $this->holdSections(true);

        foreach (['/maps?page=2', '/maps?sort=size', '/maps?featured=1'] as $url) {
            $this->get($url)->assertOk()->assertDontSee('View all featured');
        }
    }

    public function test_an_empty_or_failed_section_is_left_out(): void
    {
        $this->holdSections(false);
        $this->get('/maps')->assertOk()->assertDontSee('Newest uploads')->assertSee('View all featured');

        // The cards and the upload dates come from one read, so an unreadable archive table takes the grid with it.
        Cache::flush();
        $this->failQueriesOn('archive');
        $this->get('/maps')->assertOk()->assertDontSee('Newest uploads')->assertDontSee('View all featured')
            ->assertSee('The catalog could not be read just now.');
    }

    public function test_a_failed_section_read_is_not_cached(): void
    {
        $this->holdSections(true);
        $this->failQueriesOn('archive');
        $this->get('/maps')->assertOk()->assertDontSee('Newest uploads');

        $this->failQueriesOn(null);
        $this->get('/maps')->assertOk()->assertSee('Newest uploads')->assertSee('href="/map/fresh"', false);
    }

    public function test_the_results_have_a_heading_with_the_count(): void
    {
        $this->seedRow('comet', 'Comet_Catcher_Remake');

        $this->get('/maps')->assertOk()->assertSee('All maps')->assertSee('1 map</span>', false);
        $this->get('/maps?q=comet')->assertOk()->assertSee('Matching maps');
    }

    public function test_a_card_title_can_break_after_an_underscore(): void
    {
        $this->seedRow('comet', 'Comet_Catcher_Remake');

        $this->get('/maps')->assertOk()->assertSee('Comet_<wbr>Catcher_<wbr>Remake', false);
    }

    public function test_the_filter_bar_sits_above_the_sections(): void
    {
        $this->holdSections(true);

        // Search is in reach on a phone without scrolling past a row of cards.
        $html = $this->get('/maps')->assertOk()->getContent();
        $this->assertLessThan(strpos($html, 'View all featured'), strpos($html, 'type="search"'));
    }

    public function test_only_the_first_two_section_cards_load_eagerly(): void
    {
        $maps = [];
        $pictures = [];
        foreach (range(1, 5) as $n) {
            $maps[] = self::row('m'.$n, 'Map '.$n);
            $pictures['Map '.$n] = ['from' => 'held', 'url' => 'https://img.test/'.$n.'.png'];
        }
        $filters = Listing::parseFilters([]);

        $html = Blade::render('<x-maps.section title="Featured" more-href="/maps?featured=1" more-label="View all" :maps="$maps" :pictures="$pictures" :filters="$filters" />', compact('maps', 'pictures', 'filters'));

        $this->assertSame(5, substr_count($html, '<img'));
        $this->assertSame(3, substr_count($html, 'loading="lazy"'));
        $this->assertDoesNotMatchRegularExpression('#img\.test/[12]\.png"[^>]*loading="lazy"#', $html);
    }

    public function test_an_author_listing_with_an_unreadable_merge_is_not_cached(): void
    {
        $this->holdComet();
        DB::table('author_alias')->insert(['from_key' => 'beh', 'to_key' => 'beherith', 'set_at' => '2026-10-01 10:00:00.000000']);
        // Only the merge lookup fails, once. The listing's own read joins the same table and works.
        $failed = false;
        DB::beforeExecuting(function (string $sql, array $bindings, $connection) use (&$failed) {
            if (! $failed && preg_match('/^select [`"]to_key[`"] from [`"]author_alias[`"]/', $sql) === 1) {
                $failed = true;
                throw new QueryException($connection->getName(), $sql, $bindings, new \Exception('The table is unreadable.'));
            }
        });
        $this->get('/maps?author=beh')->assertOk()->assertDontSee('href="/map/comet"', false);
        $this->assertTrue($failed);

        $this->get('/maps?author=beh')->assertOk()->assertSee('href="/map/comet"', false);
    }

    public function test_a_failed_listing_read_is_not_cached(): void
    {
        $this->seedMap('cccccccc-0000-4000-8000-000000000001', 'Duel Map', 'duel');
        $this->seedStarts('cccccccc-0000-4000-8000-000000000001', 2);
        $this->failQueriesOn('map');
        $this->get('/maps?play=1v1')->assertOk()->assertSee('The catalog could not be read just now.');

        $this->failQueriesOn(null);
        $this->get('/maps?play=1v1')->assertOk()->assertSee('href="/map/duel"', false);
    }

    public function test_a_popular_listing_is_held_for_the_count_lifetime_and_others_for_longer(): void
    {
        $this->seedRow('duel', 'Duel Map');
        foreach (['/maps?sort=popular-month', '/maps?sort=popular-6-months', '/maps?sort=name'] as $url) {
            $this->get($url)->assertOk()->assertSee('href="/map/duel"', false);
        }

        DB::table('map')->where('slug', 'duel')->delete();
        $this->seedRow('rematch', 'Rematch Map');
        $this->travel(HubCache::DOWNLOAD_COUNTS_FRESH + HubCache::DOWNLOAD_COUNTS_STALE + 1)->seconds();

        $this->get('/maps?sort=popular-month')->assertSee('href="/map/rematch"', false);
        $this->get('/maps?sort=popular-6-months')->assertSee('href="/map/rematch"', false);
        $this->get('/maps?sort=name')->assertSee('href="/map/duel"', false);
    }

    public function test_the_listing_says_why_it_is_empty(): void
    {
        $this->get('/maps')->assertOk()->assertSee('The hub holds facts about no maps yet.');
        $this->get('/maps?q=zzz')->assertOk()->assertSee('No map matches that.');

        Cache::flush();
        $this->failQueriesOn('map');
        $this->get('/maps?q=other')->assertOk()->assertSee('The catalog could not be read just now.');
    }

    public function test_a_report_without_a_script_comes_back_to_the_page(): void
    {
        $this->holdComet();
        $this->post('/map/comet/report', ['map_id' => self::COMET_ID, 'kind' => 'nonsense', 'reason' => 'x'])
            ->assertRedirect('/map/comet#map-report')
            ->assertSessionHas('mapReport', ['ok' => false, 'message' => 'Choose what is wrong with the map.']);

        $this->postJson('/map/comet/report', ['map_id' => self::COMET_ID, 'kind' => 'other', 'reason' => 'It crashes'])
            ->assertExactJson(['ok' => true, 'message' => 'Reported. Thank you.']);
        $report = DB::table('report')->first();
        $this->assertSame([self::COMET_ID, 'other', 'It crashes', null], [$report->map_id, $report->kind, $report->reason, $report->reporter_id]);
    }

    public function test_a_search_for_zero_is_a_search(): void
    {
        $this->seedRow('alpha', 'Alpha Map');
        $this->seedRow('bravo', 'Bravo 0');

        $this->assertSame(['bravo'], $this->listed('/maps?q=0'));
    }

    public function test_an_author_named_zero_hides_the_sections(): void
    {
        $this->holdSections(true);

        $this->get('/maps?author=0')->assertOk()->assertDontSee('View all featured')->assertSee('No map matches that.');
    }
}
