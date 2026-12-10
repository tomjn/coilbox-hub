<?php

namespace App\Domain\Games;

use RuntimeException;

/** A game picture tried to claim a bucket path the promotion job is deleting. */
final class ArtPathReserved extends RuntimeException
{
    public function __construct(public readonly string $path)
    {
        parent::__construct('staged object '.$path.' is being deleted, so it cannot be claimed until that finishes');
    }
}
