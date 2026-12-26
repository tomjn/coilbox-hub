<?php

namespace App\Domain\Replays\Stream;

/**
 * Commands a player sent, and whether they came from the player's selection,
 * a Lua widget or an AI. The units they went to are not kept.
 */
final readonly class Order
{
    /** `NETMSG_COMMAND`, given to the player's selection. */
    public const SELECTION = 'selection';

    /** `NETMSG_AICOMMAND` or `NETMSG_AICOMMANDS` with no AI, sent by a Lua widget. */
    public const LUA = 'lua';

    /** `NETMSG_AICOMMAND` sent by a skirmish AI. */
    public const AI = 'ai';

    public function __construct(
        public int $frame,
        public int $player,
        public string $origin,
        /** The AI number and its team, for an AI order. */
        public ?int $ai,
        public ?int $team,
        /** @var list<Command> */
        public array $commands,
        /** Where the packet starts in the decompressed file, as for `Event::$at`. */
        public int $at = 0,
    ) {}
}
