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

    private int $mapCount = 0;

    /** A map with a made up id and a slug worked out from its name. */
    private function map(string $name, array $over = []): void
    {
        $this->seedMap(sprintf('aaaaaaaa-0000-4000-8000-%012d', ++$this->mapCount), $name, 'map-'.$this->mapCount, $over);
    }

    public function test_a_map_the_hub_holds_comes_back_keyed_on_its_name(): void
    {
        $this->map(self::COMET, ['slug' => 'comet']);

        $facts = Lookup::facts(Data::admin(), [self::COMET, 'Never 1.0']);

        $this->assertSame([self::COMET], array_keys($facts));
        $this->assertSame('comet', $facts[self::COMET]['slug']);
        // An empty appearance object stays an object on the way back out.
        $this->assertSame('{}', json_encode($facts[self::COMET]['appearance']));
    }

    public function test_a_map_that_is_not_listed_is_withheld_whatever_its_licence_row_says(): void
    {
        $this->seedMapLicence(self::TAKEN_DOWN, 'allowed', 'allowed');
        foreach ([self::COMET, 'Rendered 1.0'] as $name) {
            $this->map($name);
        }
        $this->map(self::TAKEN_DOWN, ['listed' => false]);

        $this->assertSame([self::COMET, 'Rendered 1.0'], array_keys(Lookup::facts(Data::admin(), [self::COMET, self::TAKEN_DOWN, 'Rendered 1.0'])));
    }

    public function test_a_map_is_listed_with_no_licence_row_at_all(): void
    {
        $this->map(self::COMET);

        $this->assertSame([self::COMET], array_keys(Lookup::facts(Data::admin(), [self::COMET])));
    }

    public function test_by_slug_answers_nothing_for_a_map_that_is_not_listed(): void
    {
        $this->map(self::COMET, ['slug' => 'comet']);
        $this->map(self::TAKEN_DOWN, ['slug' => 'gone', 'listed' => false]);

        $this->assertSame(self::COMET, Lookup::bySlug(Data::admin(), 'comet')['map_name']);
        $this->assertSame(['map_name' => null, 'map' => null], Lookup::bySlug(Data::admin(), 'gone'));
    }

    public function test_a_read_that_fails_says_so(): void
    {
        $this->map(self::COMET);

        $this->failQueriesOn('map');
        $this->assertNull(Lookup::facts(Data::admin(), [self::COMET]));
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

    public function test_packs_come_back_featured_first_then_by_title_each_with_its_maps(): void
    {
        $this->pack('bbbbbbbb-0000-4000-8000-000000000001', 'Beta');
        $this->pack('bbbbbbbb-0000-4000-8000-000000000002', 'Old', '2026-01-01 00:00:00.000000');
        $this->pack('bbbbbbbb-0000-4000-8000-000000000003', 'Alpha');
        $this->pack('bbbbbbbb-0000-4000-8000-000000000004', 'New', '2026-09-01 00:00:00.000000', 'x');
        $this->map('Isis 1.3', ['slug' => 'isis-1-3', 'archive_filename' => 'isis_1.3.sd7']);
        $this->map('Gone 1', ['listed' => false]);
        DB::table('map_pack_map')->insert([
            ['pack_id' => 'bbbbbbbb-0000-4000-8000-000000000004', 'map_name' => 'Isis 1.3', 'position' => 0],
            ['pack_id' => 'bbbbbbbb-0000-4000-8000-000000000004', 'map_name' => 'Gone 1', 'position' => 1],
            ['pack_id' => 'bbbbbbbb-0000-4000-8000-000000000004', 'map_name' => 'Never held 1', 'position' => 2],
        ]);

        $result = Packs::fetch(Data::anon());

        $this->assertNull($result['error']);
        $this->assertSame(['New', 'Old', 'Alpha', 'Beta'], array_column($result['packs'], 'title'));
        $this->assertSame([
            ['mapName' => 'Isis 1.3', 'slug' => 'isis-1-3', 'displayName' => null, 'archiveFilename' => 'isis_1.3.sd7', 'takenDown' => false],
            ['mapName' => 'Gone 1', 'slug' => 'map-2', 'displayName' => null, 'archiveFilename' => null, 'takenDown' => true],
            ['mapName' => 'Never held 1', 'slug' => null, 'displayName' => null, 'archiveFilename' => null, 'takenDown' => false],
        ], $result['packs'][0]['maps']);
        $this->assertSame([], $result['packs'][1]['maps']);
    }

    public function test_a_failed_pack_read_is_an_error_not_an_empty_list(): void
    {
        $this->pack('bbbbbbbb-0000-4000-8000-000000000003', 'Alpha');

        $this->failQueriesOn('map_pack_map');
        $result = Packs::fetch(Data::anon());
        $this->assertNotNull($result['error']);
        $this->assertSame([], $result['packs']);
    }
}
