<?php

namespace App\Domain\Skins;

use App\Domain\Assets\ImageHeader;
use App\Domain\Assets\PicturePathReserved;
use App\Domain\Assets\StagedObjectException;
use App\Domain\Assets\StagedObjects;
use App\Domain\Assets\StagedStorage;
use App\Domain\Games\ImageUpload;
use App\Domain\Widgets\WidgetEdit;
use App\Support\HubCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The owner or a moderator changing a skin listing's picture (#977). Nothing
 * else changes here, because the text comes from the repo's `skin.json`.
 *
 * The picture is kept as a widget's image is (see
 * {@see WidgetEdit}), in the staging store, with no
 * moderation queue.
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
        $refusal = ImageUpload::refuseImageFile($file);
        if ($refusal !== null) {
            return $refusal;
        }
        $bytes = (string) file_get_contents($file->getRealPath());
        $header = ImageHeader::read(substr($bytes, 0, ImageHeader::BYTES));
        if ($header === null) {
            return ['ok' => false, 'message' => self::MESSAGES['wrongType']];
        }
        $path = 'skins/'.$id.'/image.'.($header['mime'] === 'image/png' ? 'png' : 'webp');
        $before = DB::table('skin')->where('id', $id)->value('image_path');
        try {
            StagedObjects::upload($path, $bytes, $header['mime'], true);
        } catch (StagedObjectException $e) {
            Log::error("skinImage: {$path} was not stored", ['error' => $e->getMessage()]);

            return ['ok' => false, 'message' => self::MESSAGES['imageNotSaved']];
        }
        // The hash is over the bytes, so the picture's address changes with them.
        try {
            StagedStorage::claim($path, fn () => DB::table('skin')->where('id', $id)->update([
                'image_path' => $path,
                'image_hash' => hash('sha256', $bytes),
                'image_staged_tier' => 'bucket',
                'updated_at' => self::now(),
            ]));
        } catch (PicturePathReserved $e) {
            Log::error("skinImage: {$path} was not claimed", ['error' => $e->getMessage()]);

            return ['ok' => false, 'message' => self::MESSAGES['imageNotSaved']];
        }
        HubCache::invalidate([HubCache::skin($id)]);
        if (is_string($before) && $before !== $path) {
            StagedObjects::remove([$before]);
        }

        return ['ok' => true, 'message' => trim(ImageUpload::note($note).' '.self::MESSAGES['imageSaved'])];
    }

    /** @return array{ok: bool, message: string} */
    public static function removeImage(string $id): array
    {
        $path = DB::table('skin')->where('id', $id)->value('image_path');
        DB::table('skin')->where('id', $id)->update(['image_path' => null, 'image_hash' => null, 'image_staged_tier' => null, 'updated_at' => self::now()]);
        HubCache::invalidate([HubCache::skin($id)]);
        if (is_string($path)) {
            StagedObjects::remove([$path]);
        }

        return ['ok' => true, 'message' => self::MESSAGES['imageRemoved']];
    }

    private static function now(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
    }
}
