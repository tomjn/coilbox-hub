<?php

namespace Tests\Unit\Replays;

use App\Domain\Replays\MapDrawings;
use App\Domain\Replays\ReplayException;
use App\Domain\Replays\ReplayReader;
use App\Domain\Replays\Stream\MapDrawing;
use Tests\Concerns\ChecksReplays;
use Tests\TestCase;

/**
 * `NETMSG_MAPDRAW` in the stream, and which drawings an erase takes off, by
 * the engine's `CInMapDrawModel::EraseNear` (#899).
 */
class MapDrawingsTest extends TestCase
{
    use ChecksReplays;

    public function test_drawings_are_read_from_real_replays(): void
    {
        $reader = new ReplayReader;
        $bar = $reader->read(base_path('tests/Fixtures/replays/bar-tangerine.sdfz'))->stream->mapDrawings;
        $this->assertSame(
            [[8026, 2, MapDrawing::POINT, 6756, 5459, ''], [18457, 4, MapDrawing::POINT, 4754, 6998, '']],
            array_map(fn ($d) => [$d->frame, $d->player, $d->type, $d->x1, $d->z1, $d->label], $bar),
        );
        // The Splinter Faction game erases three spots as it starts.
        $sf = $reader->read(base_path('tests/Fixtures/replays/sf-tumult.sdfz'))->stream->mapDrawings;
        $this->assertSame(
            [[3, 0, MapDrawing::ERASE, 2537, 918], [3, 0, MapDrawing::ERASE, 4631, 6250], [3, 0, MapDrawing::ERASE, 0, 0]],
            array_map(fn ($d) => [$d->frame, $d->player, $d->type, $d->x1, $d->z1], $sf),
        );
    }

    /**
     * @param  list<list<int|string>>  $drawings
     * @return list<array<string, mixed>>
     */
    private static function rows(array $drawings, ?array $mapSize = null): array
    {
        $rows = MapDrawings::of((new ReplayReader)->readBytes(self::withDrawings('bar-tangerine', $drawings)), $mapSize);

        // The file's own two points come after the ones added here.
        return array_values(array_filter($rows, fn ($r) => $r['frame'] < 8026));
    }

    public function test_an_erase_reaches_less_than_100_elmos_and_a_line_by_its_first_end(): void
    {
        $rows = self::rows([
            [100, 2, 'point', 1000, 1000, 'near'],
            [100, 2, 'point', 1100, 1000, 'edge'],
            [100, 2, 'line', 2000, 1000, 1000, 1001],
            [100, 2, 'line', 1001, 1001, 3000, 3000],
            [200, 2, 'erase', 1000, 1000],
        ]);

        $this->assertSame(
            [['near', 200], ['edge', null], [null, null], [null, 200]],
            array_map(fn ($r) => [$r['label'], $r['erased_frame']], $rows),
        );
    }

    public function test_an_erase_reaches_only_drawings_by_the_same_kind_of_player(): void
    {
        // Player 6 is a spectator. Player 2's team dies at frame 27717, so it is spectating after.
        $rows = self::rows([
            [100, 2, 'point', 1000, 1000, 'player'],
            [100, 6, 'point', 1000, 1000, 'spectator'],
            [200, 6, 'erase', 1000, 1000],
            [300, 4, 'point', 1000, 1000, 'again'],
        ]);
        $this->assertSame(
            [['player', false, 2, null], ['spectator', true, null, 200], ['again', false, 4, null]],
            array_map(fn ($r) => [$r['label'], $r['spectator'], $r['team'], $r['erased_frame']], $rows),
        );

        $after = MapDrawings::of((new ReplayReader)->readBytes(self::withDrawings('bar-tangerine', [[27800, 2, 'point', 10, 10, 'dead']])), null);
        $this->assertSame([true, 2], [end($after)['spectator'], end($after)['team']]);
    }

    public function test_positions_are_kept_in_the_map_as_the_engine_clamps_them(): void
    {
        $rows = self::rows([[100, 2, 'line', 4294967000, 500, 9000, 9000]], [8192, 6144]);

        $this->assertSame([8191, 500, 8191, 6143], [$rows[0]['x1'], $rows[0]['z1'], $rows[0]['x2'], $rows[0]['z2']]);
    }

    public function test_a_drawing_that_does_not_fit_its_layout_is_damage(): void
    {
        $b = gzdecode(self::withDrawings('bar-tangerine', [[100, 2, 'erase', 1, 1]]));
        // The erase's own size byte says one byte more than the packet holds.
        $at = strpos($b, chr(32).chr(12).chr(2).chr(1).pack('VV', 1, 1));
        $b[$at + 1] = chr(13);

        $this->expectException(ReplayException::class);
        (new ReplayReader)->readBytes($b);
    }
}
