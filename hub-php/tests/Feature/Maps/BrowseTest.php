<?php

namespace Tests\Feature\Maps;

use App\Data\Data;
use App\Data\MapViews;
use App\Data\Query;
use App\Domain\Maps\Browse;
use App\Domain\Maps\Listing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsMapRows;
use Tests\TestCase;

/**
 * `/maps` reads `map` in SQL since #987. Each filter and plain sort must keep
 * the maps and the order the old `map_browse` view gave, which is still read
 * here through {@see MapViews} as the reference.
 */
class BrowseTest extends TestCase
{
    use RefreshDatabase;
    use SeedsMapRows;

    private const ALPHA = 'aaaaaaaa-0000-4000-8000-000000000001';

    private const DELTA = 'aaaaaaaa-0000-4000-8000-000000000004';

    /** Maps on each side of every rule a filter reads. */
    private function holdCatalog(): void
    {
        $maps = [
            [self::ALPHA, 'Alpha 1.0', ['description' => 'Rocky islands', 'water_coverage' => 0.5, 'created_at' => '2026-10-05 10:00:00.000000'], 2],
            ['aaaaaaaa-0000-4000-8000-000000000002', 'bravo', ['width_elmos' => 20000, 'featured_at' => '2026-11-01 10:00:00.000000', 'min_wind' => 10, 'max_wind' => 40, 'curated_tags' => '["Classic"]'], 8],
            // Void water is never a water map by its facts, but the curators can still say so.
            ['aaaaaaaa-0000-4000-8000-000000000003', 'Charlie Lake', ['void_water' => true, 'water_coverage' => 0.9, 'curated_tags' => '["1V1","water map"]', 'created_at' => '2026-10-03 10:00:00.000000'], 4],
            // Tidal, and exactly the water coverage that is not a water map.
            [self::DELTA, 'Delta', ['world_height_min' => -5, 'tidal_strength' => 30, 'min_wind' => 5, 'max_wind' => 25, 'water_coverage' => 0.2, 'width_elmos' => 10240], 6],
            // Above ground, so not tidal. The longest edge that is still small.
            ['aaaaaaaa-0000-4000-8000-000000000005', 'Echo Ridge', ['world_height_min' => 10, 'tidal_strength' => 30, 'min_wind' => 5, 'max_wind' => 25, 'water_coverage' => 0.2000001, 'width_elmos' => 6144, 'height_elmos' => 2048], 0],
            // Wind that only reaches the line is not windy, and the tide must beat the wind.
            ['aaaaaaaa-0000-4000-8000-000000000007', 'Golf', ['min_wind' => 20, 'max_wind' => 20, 'world_height_min' => -1, 'tidal_strength' => 19, 'created_at' => '2026-10-09 10:00:00.000000', 'width_elmos' => 10241], 3],
            ['aaaaaaaa-0000-4000-8000-000000000008', '1944 Hotel', ['min_wind' => 0, 'max_wind' => 40.5, 'world_height_min' => -1, 'tidal_strength' => 21], 16],
        ];
        foreach ($maps as [$id, $name, $over, $starts]) {
            $this->seedMap($id, $name, strtolower(str_replace(' ', '-', $name)), $over);
            $this->seedStarts($id, $starts);
        }
        // Not listed, so never shown whatever it matches.
        $this->seedMap('aaaaaaaa-0000-4000-8000-000000000006', 'Foxtrot', 'foxtrot', ['listed' => false, 'water_coverage' => 0.5, 'featured_at' => '2026-11-02 10:00:00.000000']);

        $this->seedCredits(self::ALPHA, [['Beherith', 'beherith'], ['Someone', 'someone'], ['[BAR]Beherith', 'beherith']]);
        $this->seedCredits(self::DELTA, [['Old Name', 'old-name']]);
        DB::table('author_alias')->insert(['from_key' => 'old-name', 'to_key' => 'beherith', 'set_at' => '2026-10-01 10:00:00.000000']);
        DB::table('author_name')->insert(['key' => 'someone', 'name' => 'Marsh Wiggle', 'set_at' => '2026-10-01 10:00:00.000000']);

        $this->archive('Alpha 1.0', [], 'alpha.sd7', '2026-11-03 10:00:00.000000');
        $this->archive('Delta', ['https://one.example'], 'delta-1.sd7', '2026-11-01 10:00:00.000000');
        $this->archive('Delta', ['https://one.example'], 'delta-2.sd7', '2026-11-05 10:00:00.000000');
        $removed = $this->archive('Golf', [], 'golf.sd7', '2026-11-09 10:00:00.000000');
        DB::table('archive')->where('id', $removed)->update(['state' => 'removed']);
    }

    /** A listed archive with a file and version of its own, so a map can have more than one. @param list<string> $baseUrls */
    private function archive(string $mapName, array $baseUrls, string $filename, string $listedAt): string
    {
        $id = $this->seedMapArchive($mapName, $baseUrls, $filename, $listedAt);
        DB::table('archive')->where('id', $id)->update(['sha256' => hash('sha256', $filename), 'version' => $filename]);

        return $id;
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function filters(): array
    {
        $cases = [
            'nothing' => [],
            'water map' => ['tag' => 'water map'],
            'void map' => ['tag' => 'void map'],
            'windy' => ['tag' => 'windy'],
            'tidal' => ['tag' => 'tidal'],
            'two tags' => ['tag' => ['windy', 'large']],
            'a curated tag' => ['tag' => 'Classic'],
            'a curated tag in other case' => ['tag' => '1v1'],
            'small' => ['size' => 'small'],
            'medium' => ['size' => 'medium'],
            'large' => ['tag' => 'large'],
            'an author' => ['author' => 'Beherith'],
            'an author by another spelling' => ['author' => '[BAR] beherith'],
            'an author merged away' => ['author' => 'Old Name'],
            'an author with no maps' => ['author' => 'Nobody'],
            'an author that folds to nothing' => ['author' => '[BAR]'],
            'players' => ['players' => '4'],
            'many players' => ['players' => '9'],
            'featured' => ['featured' => '1'],
            '1v1' => ['play' => '1v1'],
            'team' => ['play' => 'team'],
            'both play types' => ['play' => ['1v1', 'team']],
            'search the name' => ['q' => 'alpha'],
            'search the description' => ['q' => 'islands'],
            'search an author name' => ['q' => 'wiggle'],
            'search with no match' => ['q' => 'zzz'],
            'search and a filter' => ['q' => 'lake OR islands', 'play' => '1v1'],
            'everything at once' => ['tag' => 'water map', 'play' => ['1v1', 'team'], 'players' => '2'],
        ];
        $out = [];
        foreach ($cases as $name => $params) {
            foreach (['name', 'size', 'players', 'added', 'uploaded'] as $sort) {
                $out[$name.', '.$sort] = [$params + ['sort' => $sort]];
            }
        }

        return $out;
    }

    #[DataProvider('filters')]
    public function test_each_filter_and_sort_keeps_the_views_maps_and_order(array $params): void
    {
        $this->holdCatalog();
        $filters = Listing::parseFilters($params);
        $authorKey = Listing::resolveAuthorKey(Data::anon(), $filters['author']);

        $page = Browse::page($filters, $authorKey, [], Listing::PAGE_SIZE);

        $this->assertSame($this->fromView($filters, $authorKey), array_column($page['maps'], 'map_name'));
        $this->assertSame(count($page['maps']), $page['count']);
    }

    public function test_the_card_holds_what_the_view_gave(): void
    {
        $this->holdCatalog();

        $cards = Browse::page(Listing::parseFilters(['sort' => 'name']), null, [], Listing::PAGE_SIZE)['maps'];
        $view = Data::anon()->from('map_browse')->select('id,map_name,slug,display_name,map_version,width_elmos,height_elmos,start_positions,featured_at,mirror_urls')
            ->eq('listed', true)->order('map_name', true)->get();

        $this->assertSame($view, $cards);
    }

    public function test_a_page_past_the_end_still_counts_the_maps(): void
    {
        $this->holdCatalog();

        $page = Browse::page(Listing::parseFilters(['page' => '2', 'sort' => 'name']), null, [], 3);
        $this->assertSame(['Charlie Lake', 'Delta', 'Echo Ridge'], array_column($page['maps'], 'map_name'));
        $this->assertSame(7, $page['count']);

        $this->assertSame(['maps' => [], 'count' => 7], Browse::page(Listing::parseFilters(['page' => '4', 'sort' => 'name']), null, [], 3));
    }

    public function test_the_rows_above_the_first_page_take_the_newest(): void
    {
        $this->holdCatalog();

        $this->assertSame(['bravo'], array_column(Browse::newest('featured', 12), 'map_name'));
        $this->assertSame(['Delta', 'Alpha 1.0'], array_column(Browse::newest('uploaded', 12), 'map_name'));
        $this->assertSame(['Delta'], array_column(Browse::newest('uploaded', 1), 'map_name'));
    }

    public function test_the_backfill_sets_start_positions_from_the_points_after_a_dry_run(): void
    {
        $this->holdCatalog();
        DB::table('map')->where('id', self::ALPHA)->update(['start_positions' => 0]);
        DB::table('map')->where('id', self::DELTA)->update(['start_positions' => 9]);

        $this->artisan('maps:start-positions', ['--dry-run' => true])
            ->expectsOutput('Alpha 1.0: 0 to 2')
            ->expectsOutput('Delta: 9 to 6')
            ->expectsOutput('Would change 2 maps.')
            ->expectsOutput('Dry run: nothing was written.')
            ->assertExitCode(0);
        $this->assertSame(0, (int) DB::table('map')->where('id', self::ALPHA)->value('start_positions'));

        $this->artisan('maps:start-positions')->expectsOutput('Changed 2 maps.')->assertExitCode(0);
        $this->assertSame([2, 6], [
            (int) DB::table('map')->where('id', self::ALPHA)->value('start_positions'),
            (int) DB::table('map')->where('id', self::DELTA)->value('start_positions'),
        ]);
        $this->artisan('maps:start-positions')->expectsOutput('Changed 0 maps.')->assertExitCode(0);
    }

    public function test_a_page_reads_no_start_points(): void
    {
        $this->holdCatalog();
        DB::flushQueryLog();
        DB::enableQueryLog();

        Browse::page(Listing::parseFilters(['players' => '4', 'play' => '1v1', 'sort' => 'players']), null, [], Listing::PAGE_SIZE);

        $this->assertSame([], array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'map_point')));
        DB::disableQueryLog();
    }

    /**
     * The names the old view kept and their order, as `Listing` asked it
     * before #987.
     *
     * @param  array<string, mixed>  $filters
     * @return list<string>
     */
    private function fromView(array $filters, ?string $authorKey): array
    {
        $query = Data::anon()->from('map_browse')->select('map_name')->eq('listed', true);
        if ($filters['tag']) {
            $query->contains('tags', $filters['tag']);
        }
        if ($filters['size']) {
            $query->contains('tags', [$filters['size']]);
        }
        if ($authorKey !== null) {
            $query->contains('author_keys', [$authorKey]);
        }
        if ($filters['players'] !== null) {
            $query->gte('start_positions', $filters['players']);
        }
        if ($filters['featured']) {
            $query->not('featured_at', 'is', 'null');
        }
        if ($filters['play']) {
            $query->overlaps('play_types', $filters['play']);
        }
        if ($filters['sort'] === 'uploaded') {
            $query->not('uploaded_at', 'is', 'null');
        }
        if ($filters['q']) {
            $query->textSearch('search', $filters['q'], null, 'websearch');
        }

        return array_column(self::viewOrder($query, $filters['sort'])->get(), 'map_name');
    }

    private static function viewOrder(Query $query, string $sort): Query
    {
        [$column, $ascending] = [
            'name' => ['map_name', true], 'size' => ['longer_edge_elmos', false], 'players' => ['start_positions', false],
            'added' => ['created_at', false], 'uploaded' => ['uploaded_at', false],
        ][$sort];
        $query->order($column, $ascending);

        return $column === 'map_name' ? $query : $query->order('map_name', true);
    }
}
