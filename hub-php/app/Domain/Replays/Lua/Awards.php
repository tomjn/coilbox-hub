<?php

namespace App\Domain\Replays\Lua;

final readonly class Awards
{
    public function __construct(
        /** @var list<Award> in the order the game sent them */
        public array $awards,
    ) {}
}
