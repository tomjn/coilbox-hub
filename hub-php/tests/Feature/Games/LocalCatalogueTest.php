<?php

namespace Tests\Feature\Games;

use App\Domain\Games\Query;
use App\Domain\Games\Sides;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\TestCase;

/**
 * The games listing read from MariaDB with the query builder.
 */
class LocalCatalogueTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameCatalogue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalogue();
    }

    public function test_game_browse_counts_and_lists_downloads_with_the_mirror_copies(): void
    {
        $this->seedItem('33333333-3333-4333-8333-000000000001', 'BA');
        $this->seedItem('33333333-3333-4333-8333-000000000002', 'BA');
        $this->seedGameMirrorCopy(self::GAME, 'ba.sdz', 'abc');

        $game = Query::fetchGames()['games'][0];
        $row = ['shortname' => $game['shortname'], 'faction_count' => $game['faction_count'], 'unit_count' => $game['unit_count'], 'item_count' => $game['item_count'], 'downloads' => $game['downloads']];

        $this->assertSame([
            'shortname' => 'BA',
            'faction_count' => 2,
            'unit_count' => 3,
            'item_count' => 2,
            'downloads' => [
                ['kind' => 'rapid', 'value' => 'ba:stable'],
                ['kind' => 'url', 'value' => 'https://m.test/games/ba.sdz', 'sha256' => 'abc', 'filename' => 'ba.sdz'],
            ],
        ], $row);
    }

    public function test_game_browse_carries_the_owners_links(): void
    {
        $links = [['label' => 'Website', 'url' => 'https://ba.test'], ['label' => 'Discord', 'url' => 'https://discord.test/ba']];
        DB::table('game')->where('id', self::GAME)->update(['links' => json_encode($links)]);

        $game = Query::fetchGames()['games'][0];
        $row = ['shortname' => $game['shortname'], 'links' => $game['links']];

        $this->assertSame(['shortname' => 'BA', 'links' => $links], $row);
    }

    public function test_sample_units_come_only_from_visible_games(): void
    {
        // Two live units and the removed one, so all three would show if the removed filter broke.
        DB::table('game_unit')->where('unit_name', 'corcom')->delete();

        $rows = [];
        foreach (Sides::sampleUnits(['BA', 'HID']) as $shortname => $units) {
            foreach ($units as $unit) {
                $rows[] = ['shortname' => $shortname] + $unit;
            }
        }

        $this->assertCount(2, $rows);
        $this->assertSame(['BA'], array_values(array_unique(array_column($rows, 'shortname'))));
        $this->assertEqualsCanonicalizing(['armcom', 'armsolar'], array_column($rows, 'unit_name'));
    }
}
