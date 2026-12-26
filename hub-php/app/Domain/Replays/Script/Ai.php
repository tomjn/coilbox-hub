<?php

namespace App\Domain\Replays\Script;

/** An `[aiN]` seat: a skirmish or Lua AI playing a team, hosted by a player. */
final readonly class Ai
{
    public function __construct(
        public int $id,
        public string $name,
        public ?int $team,
        public ?int $allyTeam,
        public ?string $side,
    ) {}
}
