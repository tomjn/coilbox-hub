<?php

namespace Tests\Feature\Maps;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsMapRows;
use Tests\TestCase;

/** The backfill of `map.listed` from the per map licence rows (#986). */
class MapListedMigrationTest extends TestCase
{
    use RefreshDatabase;
    use SeedsMapRows;

    public function test_a_map_a_per_map_licence_row_denies_starts_out_unlisted(): void
    {
        $migration = require database_path('migrations/2027_01_11_120000_add_listed_to_map.php');
        $migration->down();

        $maps = ['Open 1.0', 'No row 1.0', 'Denied 1.0', 'Unknown 1.0', 'Rendered only 1.0', 'Extracted only 1.0'];
        foreach ($maps as $i => $name) {
            $this->seedMap(sprintf('aaaaaaaa-0000-4000-8000-%012d', $i), $name, 'map-'.$i);
        }
        // A blanket row that denies everything does not unlist a map by itself.
        $this->seedMapLicence(null, 'denied', 'denied');
        $this->seedMapLicence('Open 1.0', 'allowed', 'allowed');
        $this->seedMapLicence('Denied 1.0', 'denied', 'denied');
        $this->seedMapLicence('Unknown 1.0', 'unknown', 'unknown');
        $this->seedMapLicence('Rendered only 1.0', 'denied', 'allowed');
        $this->seedMapLicence('Extracted only 1.0', 'allowed', 'denied');

        $migration->up();

        $this->assertSame(
            ['Denied 1.0', 'Unknown 1.0'],
            DB::table('map')->where('listed', false)->orderBy('map_name')->pluck('map_name')->all(),
        );
        $this->assertSame(4, DB::table('map')->where('listed', true)->count());
        // The licence rows stay as the record of the decision.
        $this->assertSame(6, DB::table('asset_licence')->count());
    }

    public function test_a_new_map_is_listed_by_default(): void
    {
        $this->seedMap('aaaaaaaa-0000-4000-8000-000000000001', 'Fresh 1.0', 'fresh');

        $this->assertTrue((bool) DB::table('map')->value('listed'));
    }
}
