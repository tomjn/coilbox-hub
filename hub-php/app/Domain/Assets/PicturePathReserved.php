<?php

namespace App\Domain\Assets;

use RuntimeException;

/** A picture tried to claim a bucket path the promotion job is deleting. */
final class PicturePathReserved extends RuntimeException
{
    public function __construct(public readonly string $path)
    {
        parent::__construct('staged object '.$path.' is being deleted, so it cannot be claimed until that finishes');
    }
}
