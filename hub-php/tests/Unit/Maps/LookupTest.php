<?php

namespace Tests\Unit\Maps;

use App\Data\Data;
use App\Domain\Maps\Have;
use App\Domain\Maps\Lookup;
use App\Domain\Maps\Packs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsMapRows;
use Tests\TestCase;

/** Ported from `lib/maps/lookup.test.ts`, `lib/maps/have.test.ts` and `lib/maps/packs.test.ts`. */
class LookupTest extends TestCase
{
    use RefreshDatabase;
    use SeedsMapRows;

    private const COMET = 'Comet Catcher Remake 1.8';

    private const TAKEN_DOWN = 'Taken Down 1.0';

    /** A name with a comma and quotes in it, which a filter must not split. */
    private const AWKWARD = 'A, "B" 2.0';

    private int $mapCount = 0;

    /** A map with a made up id and a slug worked out from its name. */
    private function map(string $name, array $over = []): void
    {
        $this->seedMap(sprintf('aaaaaaaa-0000-4000-8000-%012d', ++$this->mapCount), $name, 'map-'.$this->mapCount, $over);
    }

    /** @return list<string> the queries since the log was started that read one table */
    private function queriesOn(string $table): array
    {
        return array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql) => preg_match('/from [`"]'.$table.'[`"]/', $sql) === 1));
    }

    public function test_a_map_the_hub_holds_comes_back_keyed_on_its_name(): void
    {
        $this->seedMapLicence();
        $this->map(self::COMET, ['slug' => 'comet']);

        $facts = Lookup::facts(Data::admin(), [self::COMET, 'Never 1.0']);

        $this->assertSame([self::COMET], array_keys($facts));
        $this->assertSame('comet', $facts[self::COMET]['slug']);
        // An empty appearance object stays an object on the way back out.
        $this->assertSame('{}', json_encode($facts[self::COMET]['appearance']));
    }

    public function test_a_map_taken_down_is_withheld_and_one_still_rendered_keeps_its_facts(): void
    {
        $this->seedMapLicence();
        $this->seedMapLicence(self::TAKEN_DOWN, 'denied', 'denied');
        $this->seedMapLicence('Rendered 1.0', 'denied', 'allowed');
        foreach ([self::COMET, self::TAKEN_DOWN, 'Rendered 1.0'] as $name) {
            $this->map($name);
        }

        $this->assertSame([self::COMET, 'Rendered 1.0'], array_keys(Lookup::facts(Data::admin(), [self::COMET, self::TAKEN_DOWN, 'Rendered 1.0'])));
    }

    public function test_with_no_licence_row_at_all_nothing_is_published(): void
    {
        $this->map(self::COMET);

        $this->assertSame([], Lookup::facts(Data::admin(), [self::COMET]));
        $this->assertSame([], Lookup::publishedNames(Data::admin(), [self::COMET]));
    }

    public function test_a_read_that_fails_says_so(): void
    {
        $this->seedMapLicence();
        $this->map(self::COMET);

        $this->failQueriesOn('map');
        $this->assertNull(Lookup::facts(Data::admin(), [self::COMET]));

        $this->failQueriesOn('asset_licence');
        $this->assertNull(Lookup::facts(Data::admin(), [self::COMET]));
        $this->assertNull(Lookup::publishedNames(Data::admin(), [self::COMET]));
    }

    public function test_the_licences_are_one_query_per_hundred_names(): void
    {
        $this->seedMapLicence();
        $names = array_map(fn (int $i) => 'Map '.$i, range(0, 249));
        DB::enableQueryLog();

        Lookup::facts(Data::admin(), $names);

        $this->assertCount(3, $this->queriesOn('asset_licence'));
    }

    public function test_the_sitemap_names_leave_out_a_map_taken_down(): void
    {
        $this->seedMapLicence();
        $this->seedMapLicence(self::TAKEN_DOWN, 'denied', 'denied');

        $this->assertSame([self::COMET], Lookup::publishedNames(Data::admin(), [self::COMET, self::TAKEN_DOWN]));
    }

    public function test_the_listing_rule(): void
    {
        $this->seedMapLicence();
        $this->seedMapLicence(self::TAKEN_DOWN, 'denied', 'denied');
        $this->assertSame(['kind' => 'except', 'names' => [self::TAKEN_DOWN]], Lookup::listingRule(Data::admin()));

        DB::table('asset_licence')->delete();
        $this->seedMapLicence();
        $this->seedMapLicence(self::COMET, 'denied', 'allowed');
        $this->assertSame(['kind' => 'except', 'names' => []], Lookup::listingRule(Data::admin()));

        DB::table('asset_licence')->delete();
        $this->seedMapLicence(null, 'denied', 'denied');
        $this->seedMapLicence(self::COMET, 'allowed', 'denied');
        $this->seedMapLicence(self::TAKEN_DOWN, 'denied', 'denied');
        $this->assertSame(['kind' => 'only', 'names' => [self::COMET]], Lookup::listingRule(Data::admin()));

        DB::table('asset_licence')->delete();
        $this->assertSame(['kind' => 'only', 'names' => []], Lookup::listingRule(Data::admin()));
    }

    public function test_a_licence_read_cut_short_or_failed_is_not_a_rule(): void
    {
        // More rows than one read answers, so the rule would miss some takedowns.
        $this->seedMapLicence();
        $now = '2026-10-01 10:00:00.000000';
        $rows = [];
        for ($i = 0; $i < 1000; $i++) {
            $rows[] = ['id' => sprintf('dddddddd-0000-4000-8000-%012d', $i), 'map_name' => 'Map '.$i, 'checked_at' => $now, 'checked_by' => 'test',
                'redistribute_extracted' => 'denied', 'redistribute_rendered' => 'denied', 'created_at' => $now, 'updated_at' => $now];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('asset_licence')->insert(array_map(fn (array $row) => $row + ['all_maps' => null, 'game' => null], $chunk));
        }
        $this->assertNull(Lookup::listingRule(Data::admin()));

        DB::table('asset_licence')->where('map_name', '!=', 'Map 0')->whereNotNull('map_name')->delete();
        $this->assertNotNull(Lookup::listingRule(Data::admin()));
        $this->failQueriesOn('asset_licence');
        $this->assertNull(Lookup::listingRule(Data::admin()));
    }

    /** @return list<string> the names of the maps the rule lists */
    private function listedBy(array $rule): array
    {
        return array_column(Lookup::applyListingRule(Data::anon()->from('map_listing')->select('map_name'), $rule)->order('map_name')->get(), 'map_name');
    }

    public function test_the_listing_rule_keeps_only_the_maps_it_lists_whatever_their_names_hold(): void
    {
        foreach ([self::TAKEN_DOWN, self::AWKWARD, self::COMET] as $name) {
            $this->map($name);
        }

        $this->assertSame([self::COMET], $this->listedBy(['kind' => 'except', 'names' => [self::TAKEN_DOWN, self::AWKWARD]]));
        $this->assertSame([self::AWKWARD, self::COMET, self::TAKEN_DOWN], $this->listedBy(['kind' => 'except', 'names' => []]));
        $this->assertSame([self::COMET], $this->listedBy(['kind' => 'only', 'names' => [self::COMET]]));
        $this->assertSame([self::AWKWARD], $this->listedBy(['kind' => 'only', 'names' => [self::AWKWARD]]));
        $this->assertSame([], $this->listedBy(['kind' => 'only', 'names' => []]));
    }

    public function test_rule_lists_map(): void
    {
        $this->assertTrue(Lookup::ruleListsMap(['kind' => 'except', 'names' => [self::TAKEN_DOWN]], self::COMET));
        $this->assertFalse(Lookup::ruleListsMap(['kind' => 'except', 'names' => [self::TAKEN_DOWN]], self::TAKEN_DOWN));
        $this->assertTrue(Lookup::ruleListsMap(['kind' => 'only', 'names' => [self::COMET]], self::COMET));
        $this->assertFalse(Lookup::ruleListsMap(['kind' => 'only', 'names' => [self::COMET]], self::TAKEN_DOWN));
    }

    public function test_a_name_filter_is_an_equality_on_the_quoted_name(): void
    {
        $this->assertSame('map_name.eq."Comet Catcher Remake 1.8"', Have::nameFilter(self::COMET));
        $this->assertSame('map_name.eq."a,b.c(d):e\"f\\\\g"', Have::nameFilter('a,b.c(d):e"f\\g'));
        $names = array_map(fn (int $i) => 'A Long Enough Map Name To Be Realistic '.$i, range(0, 99));
        $this->assertLessThan(8000, strlen(rawurlencode(implode(',', array_map(Have::nameFilter(...), $names)))));
    }

    public function test_have_reads_the_two_columns_that_decide_a_status(): void
    {
        $this->map(self::COMET, ['source_hash' => 'src-a', 'catalog_version' => 3]);
        $this->assertSame([self::COMET => ['sourceHash' => 'src-a', 'catalogVersion' => 3]], Have::fetch(Data::admin(), [self::COMET, 'Other']));

        $this->failQueriesOn('map');
        $this->assertNull(Have::fetch(Data::admin(), [self::COMET]));
    }

    private function pack(string $id, string $title, ?string $featuredAt = null, ?string $blurb = null): void
    {
        DB::table('map_pack')->insert(['id' => $id, 'title' => $title, 'blurb' => $blurb, 'featured_at' => $featuredAt, 'created_at' => '2026-01-01 00:00:00.000000']);
    }

    private function packLicences(): void
    {
        $this->seedMapLicence();
        $this->seedMapLicence('Gone 1', 'denied', 'denied');
    }

    public function test_packs_come_back_featured_first_then_by_title_each_with_its_maps(): void
    {
        $this->packLicences();
        $this->pack('bbbbbbbb-0000-4000-8000-000000000001', 'Beta');
        $this->pack('bbbbbbbb-0000-4000-8000-000000000002', 'Old', '2026-01-01 00:00:00.000000');
        $this->pack('bbbbbbbb-0000-4000-8000-000000000003', 'Alpha');
        $this->pack('bbbbbbbb-0000-4000-8000-000000000004', 'New', '2026-09-01 00:00:00.000000', 'x');
        $this->map('Isis 1.3', ['slug' => 'isis-1-3', 'archive_filename' => 'isis_1.3.sd7']);
        DB::table('map_pack_map')->insert([
            ['pack_id' => 'bbbbbbbb-0000-4000-8000-000000000004', 'map_name' => 'Isis 1.3', 'position' => 0],
            ['pack_id' => 'bbbbbbbb-0000-4000-8000-000000000004', 'map_name' => 'Gone 1', 'position' => 1],
        ]);

        $result = Packs::fetch(Data::anon(), Data::admin());

        $this->assertNull($result['error']);
        $this->assertSame(['New', 'Old', 'Alpha', 'Beta'], array_column($result['packs'], 'title'));
        $this->assertSame([
            ['mapName' => 'Isis 1.3', 'slug' => 'isis-1-3', 'displayName' => null, 'archiveFilename' => 'isis_1.3.sd7', 'takenDown' => false],
            ['mapName' => 'Gone 1', 'slug' => null, 'displayName' => null, 'archiveFilename' => null, 'takenDown' => true],
        ], $result['packs'][0]['maps']);
        $this->assertSame([], $result['packs'][1]['maps']);
    }

    public function test_a_failed_pack_read_is_an_error_not_an_empty_list(): void
    {
        $this->packLicences();
        $this->pack('bbbbbbbb-0000-4000-8000-000000000003', 'Alpha');

        $this->failQueriesOn('map_pack_map');
        $result = Packs::fetch(Data::anon(), Data::admin());
        $this->assertNotNull($result['error']);
        $this->assertSame([], $result['packs']);

        $this->failQueriesOn('asset_licence');
        $result = Packs::fetch(Data::anon(), Data::admin());
        $this->assertNotNull($result['error']);
        $this->assertSame([], $result['packs']);
    }
}
