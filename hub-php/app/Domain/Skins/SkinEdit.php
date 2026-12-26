<?php

namespace App\Domain\Skins;

use App\Domain\Assets\ListingPicture;
use App\Domain\Games\ImageUpload;
use App\Support\HubCache;

/**
 * The owner or a moderator changing a skin listing's picture (#977). Nothing
 * else changes here, because the text comes from the repo's `skin.json`.
 *
 * The picture is kept as a widget's image is, by {@see ListingPicture}.
 */
final class SkinEdit
{
    public const MESSAGES = [
        'imageSaved' => 'Picture uploaded.',
        'imageRemoved' => 'Picture removed.',
        'imageNotSaved' => ImageUpload::UPLOAD_MESSAGES['notSaved'],
        'wrongType' => ImageUpload::UPLOAD_MESSAGES['wrongType'],
    ];

    /**
     * Stores a PNG or WebP as the skin's picture, replacing any before it.
     *
     * @return array{ok: bool, message: string}
     */
    public static function uploadImage(string $id, mixed $file, string $note = ''): array
    {
        return ListingPicture::upload('skin', $id, HubCache::skin($id), self::MESSAGES, $file, $note);
    }

    /** @return array{ok: bool, message: string} */
    public static function removeImage(string $id): array
    {
        return ListingPicture::remove('skin', $id, HubCache::skin($id), self::MESSAGES['imageRemoved']);
    }
}
