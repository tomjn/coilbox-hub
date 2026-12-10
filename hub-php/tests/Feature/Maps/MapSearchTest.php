<?php

namespace Tests\Feature\Maps;

use App\Domain\Account\Caller;
use App\Domain\Gallery\GalleryQuery;
use App\Domain\Gallery\Items;
use App\Domain\Maps\Submit;
use App\Domain\Moderation\AuthorMerge;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SearchesCommittedRows;
use Tests\Concerns\SeedsGalleryRows;
use Tests\Concerns\SeedsMapRows;
use Tests\TestCase;

/**
 * Map and gallery search with MariaDB's full text index (#989). CI runs these
 * on MariaDB, so `match ... against` is what they check there. Locally SQLite
 * matches with `like`, so each search here has one answer on both.
 */
class MapSearchTest extends TestCase
{
    use RefreshDatabase;
    use SearchesCommittedRows;
    use SeedsGalleryRows;
    use SeedsMapRows;

    private const GLITTERS = 'bbbbbbbb-0000-4000-8000-000000000001';

    private const COMET = 'bbbbbbbb-0000-4000-8000-000000000002';

    private const PASS = 'bbbbbbbb-0000-4000-8000-000000000003';

    private const USER = '11111111-1111-1111-1111-111111111111';

    private function catalogue(): void
    {
        $this->seedMap(self::GLITTERS, 'All_That_Glitters_v2.2', 'all-that-glitters', [
            'display_name' => 'All That Glitters', 'description' => 'Search for the gold in this desolated red desert',
        ]);
        $this->seedMap(self::COMET, 'Comet Catcher Redux', 'comet-catcher-redux', ['description' => 'Islands in a frozen sea']);
        $this->seedMap(self::PASS, 'The Pass SD', 'the-pass', ['description' => 'A narrow pass through red rock']);
        $this->seedCredits(self::GLITTERS, [['[teh]Beherith', 'beherith'], ['The_Yak', 'the_yak']]);
        $this->seedCredits(self::COMET, [['IceXuick', 'icexuick']]);
    }

    /** @return list<string> */
    private function names(string $search): array
    {
        $names = array_column($this->get('/api/v1/maps?q='.urlencode($search))->assertOk()->json('maps'), 'map_name');
        sort($names);

        return $names;
    }

    public function test_a_name_search(): void
    {
        $this->catalogue();

        $this->assertSame(['Comet Catcher Redux'], $this->names('comet'));
        $this->assertSame(['Comet Catcher Redux'], $this->names('COMET'));
        // A word still being typed matches the words it starts.
        $this->assertSame(['All_That_Glitters_v2.2'], $this->names('glit'));
        // A name made with underscores is found by each of its words.
        $this->assertSame(['All_That_Glitters_v2.2'], $this->names('All_That_Glitters'));
        $this->get('/maps?q=glitters')->assertOk()->assertSee('/map/all-that-glitters', false)->assertDontSee('/map/comet-catcher-redux', false);
    }

    public function test_an_author_search(): void
    {
        $this->catalogue();

        $this->assertSame(['All_That_Glitters_v2.2'], $this->names('beherith'));
        $this->assertSame(['All_That_Glitters_v2.2'], $this->names('yak'));
        $this->assertSame(['Comet Catcher Redux'], $this->names('icex'));
    }

    public function test_a_multi_word_search(): void
    {
        $this->catalogue();

        // Redux starts with red.
        $this->assertSame(['All_That_Glitters_v2.2', 'Comet Catcher Redux', 'The Pass SD'], $this->names('red'));
        $this->assertSame(['All_That_Glitters_v2.2'], $this->names('red desert'));
        $this->assertSame(['All_That_Glitters_v2.2'], $this->names('"red desert"'));
        $this->assertSame([], $this->names('"desert red"'));
        $this->assertSame(['All_That_Glitters_v2.2', 'Comet Catcher Redux'], $this->names('desert or frozen'));
        $this->assertSame(['Comet Catcher Redux', 'The Pass SD'], $this->names('red -beherith'));
        // Short words and stop words are not in the index, and still count.
        $this->assertSame(['The Pass SD'], $this->names('the pass sd'));
        $this->assertSame(['All_That_Glitters_v2.2'], $this->names('v2.2'));
        // Only words the index holds left out, beside words it does not hold.
        $this->assertSame(['The Pass SD'], $this->names('sd -glitters'));
    }

    public function test_a_search_with_no_results(): void
    {
        $this->catalogue();

        $this->assertSame([], $this->names('zzz'));
        $this->assertSame([], $this->names('comet beherith'));
        // MariaDB does not stem words, as Postgres did.
        $this->assertSame([], $this->names('glittering'));
        // Nothing to look for finds nothing.
        $this->assertSame([], $this->names('-comet'));
        $this->assertSame([], $this->names('+*'));
        $this->get('/maps?q=zzz')->assertOk()->assertSee('No map matches that.');
    }

    public function test_storing_a_map_keeps_its_author_names(): void
    {
        $entry = [
            'map_name' => 'Golden Valley 1.0', 'display_name' => null, 'description' => null, 'map_version' => null, 'author' => 'Marsh Wiggle',
            'archive_filename' => null, 'source_archive' => 'golden_valley.sd7', 'source_hash' => 'src-golden',
            'catalog_version' => 1, 'width_elmos' => 6144, 'height_elmos' => 6144, 'world_height_min' => -10,
            'world_height_max' => 300, 'min_wind' => null, 'max_wind' => null, 'tidal_strength' => null, 'void_water' => null,
            'void_ground' => null, 'water_coverage' => null, 'appearance' => new \stdClass, 'points' => ['start' => [], 'metal' => [], 'geo' => []],
        ];
        Submit::write(Caller::server(), [Submit::build($entry)], self::USER);
        $this->assertSame(['Golden Valley 1.0'], $this->names('wiggle'));

        // A newer reading of the archive credits somebody else.
        Submit::write(Caller::server(), [Submit::build(['author' => 'Someone Else', 'catalog_version' => 2] + $entry)], self::USER);
        $this->assertSame([], $this->names('wiggle'));
        $this->assertSame(['Golden Valley 1.0'], $this->names('someone'));
    }

    public function test_merging_authors_keeps_the_names_of_every_map_they_credit(): void
    {
        $this->catalogue();
        $this->assertSame([], $this->names('jools'));

        DB::table('user_capability')->insert(['user_id' => self::USER, 'capability' => 'can_moderate', 'granted_at' => '2026-01-01 00:00:00.000000']);
        $moderator = Caller::account(self::USER, 'aal1');
        $this->assertSame('merged', AuthorMerge::merge($moderator, 'icexuick', ['beherith'], 'Jools', ''));
        $this->assertSame(['All_That_Glitters_v2.2', 'Comet Catcher Redux'], $this->names('jools'));
        $this->assertSame([], $this->names('beherith'));

        $this->assertTrue(AuthorMerge::unmerge($moderator, 'beherith'));
        $this->assertSame(['All_That_Glitters_v2.2'], $this->names('beherith'));
        $this->assertSame(['Comet Catcher Redux'], $this->names('jools'));
    }

    public function test_gallery_items_are_searched_by_title_and_description(): void
    {
        $rush = $this->galleryItem(['title' => 'Lobster rush', 'description' => 'Fast eco opening']);
        $counter = $this->galleryItem(['title' => 'Lobster_counter', 'description' => 'Stops a rush']);
        $ids = function (string $search) {
            $found = GalleryQuery::applyFilters(Items::live(), GalleryQuery::parseFilters(['q' => $search]))->pluck('item.id')->all();
            sort($found);

            return $found;
        };
        $both = [$rush, $counter];
        sort($both);

        $this->assertSame($both, $ids('lobster'));
        $this->assertSame([$counter], $ids('counter'));
        $this->assertSame($both, $ids('rush'));
        $this->assertSame([$rush], $ids('eco opening'));
        $this->assertSame([], $ids('lobsters'));
    }
}
