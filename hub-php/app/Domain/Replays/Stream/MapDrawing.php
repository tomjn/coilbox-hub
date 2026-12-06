<?php

namespace App\Domain\Replays\Stream;

/**
 * One `NETMSG_MAPDRAW` message: a player putting a point on the map, drawing
 * a line, or erasing near a spot. Positions are in elmos, as the player sent
 * them. A point and an erase use only the first position.
 */
final readonly class MapDrawing
{
    public const POINT = 'point';

    public const LINE = 'line';

    public const ERASE = 'erase';

    public function __construct(
        public int $frame,
        public int $player,
        /** One of the constants above. */
        public string $type,
        public int $x1,
        public int $z1,
        public ?int $x2 = null,
        public ?int $z2 = null,
        /** A point's label, which can be empty. Null for a line or an erase. */
        public ?string $label = null,
        /** Where the packet starts in the decompressed file, which orders drawings and events that share a frame. */
        public int $at = 0,
    ) {}
}
