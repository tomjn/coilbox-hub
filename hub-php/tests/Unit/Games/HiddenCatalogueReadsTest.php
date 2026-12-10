<?php

namespace Tests\Unit\Games;

use App\Domain\Games\Changes;
use App\Domain\Games\CompareUnits;
use App\Domain\Games\FactionList;
use App\Domain\Games\Tree;
use App\Domain\Games\Units;
use App\Domain\Games\Viewer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\TestCase;

/**
 * The unit, tree and release change reads leave out a hidden game and a
 * hidden release (#1001), through {@see Viewer}. They are
 * cached for everybody, so they read as somebody signed out.
 */
class HiddenCatalogueReadsTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameCatalogue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalogue();
    }

    public function test_a_hidden_game_has_no_units_tree_releases_or_sides(): void
    {
        $this->assertSame([], Units::unitCatalog('HID'));
        $this->assertSame([], Units::releaseCatalog('HID', '0.1'));
        $this->assertNull(Units::loadUnitComparison('HID', 'secret', '0.1', '0.1'));
        $this->assertNull(CompareUnits::loadUnitPair('HID', 'secret', 'secret'));
        $this->assertNull(Tree::loadTree('HID'));
        $this->assertSame([], Changes::loadGameReleases('HID'));
        $this->assertNull(FactionList::load('HID'));
        $this->assertNull(Units::startUnits('HID'));
    }

    public function test_a_hidden_release_has_no_revisions_and_is_not_listed(): void
    {
        DB::table('game_version')->where('id', 2)->update(['hidden_at' => '2026-10-01 10:00:00.000000']);

        $this->assertSame(['1.0'], array_column(Changes::loadGameReleases('BA'), 'version'));
        $this->assertSame([], Units::releaseCatalog('BA', '2.0'));
        $this->assertSame(['armcom'], array_column(Units::releaseCatalog('BA', '1.0'), 'unit_name'));
        $comparison = Units::loadUnitComparison('BA', 'armcom', '1.0', '2.0');
        $this->assertTrue($comparison['left']['found']);
        $this->assertFalse($comparison['right']['found']);
        $this->assertSame(['1.0'], array_column(CompareUnits::loadUnitPair('BA', 'armcom', 'armsolar')[0]['revisions'], 'version'));
    }
}
