<?php

namespace App\Domain\Replays\Script;

/**
 * A `[playerN]` seat. Ally team and side come from the player's team.
 * A spectator has no team.
 */
final readonly class Player
{
    public function __construct(
        public int $id,
        public string $name,
        public bool $spectator,
        public ?int $team,
        public ?int $allyTeam,
        public ?string $side,
        /** The account number on the lobby server, from `AccountId` (SPADS) or `LobbyID` (Zero-K). Null for none. */
        public ?int $accountId = null,
    ) {}
}
