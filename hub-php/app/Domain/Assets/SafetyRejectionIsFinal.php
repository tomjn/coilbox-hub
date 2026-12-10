<?php

namespace App\Domain\Assets;

use RuntimeException;

/** A change to a picture rejected on safety grounds, which nothing may undo. */
final class SafetyRejectionIsFinal extends RuntimeException
{
    public function __construct(public readonly string $assetId)
    {
        parent::__construct('asset '.$assetId.' was rejected on safety grounds, which is final');
    }
}
