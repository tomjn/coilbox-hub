<?php

namespace App\Domain\Assets;

/** {@see StagedObjects::upload()} refused because an object already sits at that path. */
class StagedAssetExistsException extends StagedObjectException
{
    public function __construct(public readonly string $path)
    {
        parent::__construct($path.' already exists in the staging bucket');
    }
}
