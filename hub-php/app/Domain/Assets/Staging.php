<?php

namespace App\Domain\Assets;

use App\Data\DataException;
use App\Data\StagedObjects;
use App\Domain\Account\Caller;
use App\Domain\Account\NotAllowed;

/**
 * The staging tier, the private `staged-pictures` bucket, kept on the hub's
 * `staged` disk. Only the server caller can read or write it. Every path here
 * is the content addressed one {@see AssetPath} builds, except a game's logo
 * and banner.
 */
final class Staging
{
    public const BUCKET = 'staged-pictures';

    /**
     * Write one object, refusing to overwrite. Throws
     * {@see StagedAssetExistsException} when an object is already there, which
     * for a content addressed path means nothing needs uploading.
     */
    public static function put(Caller $server, string $path, string $bytes, string $contentType): void
    {
        self::mustBeServer($server);
        $key = ltrim($path, '/');
        try {
            StagedObjects::upload($key, $bytes, $contentType, false);
        } catch (DataException $e) {
            if ($e->status === 409) {
                throw new StagedAssetExistsException($key);
            }
            throw $e;
        }
    }

    /** Write a game's logo or banner, replacing what was at that fixed path. */
    public static function putGameImage(Caller $server, string $path, string $bytes, string $contentType): void
    {
        self::mustBeServer($server);
        StagedObjects::upload(ltrim($path, '/'), $bytes, $contentType, true);
    }

    /** One object's bytes, or null when nothing is at the path. */
    public static function download(Caller $server, string $path): ?string
    {
        self::mustBeServer($server);

        return StagedObjects::download(ltrim($path, '/'));
    }

    /** @param list<string> $paths */
    public static function remove(Caller $server, array $paths): void
    {
        if ($paths === []) {
            return;
        }
        self::mustBeServer($server);
        StagedObjects::remove(array_map(fn (string $p) => ltrim($p, '/'), $paths));
    }

    private static function mustBeServer(Caller $caller): void
    {
        if (! $caller->isServer()) {
            throw new NotAllowed('Only the hub reads and writes staged pictures.');
        }
    }
}
