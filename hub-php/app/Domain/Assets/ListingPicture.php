<?php

namespace App\Domain\Assets;

use App\Domain\Games\ImageUpload;
use App\Support\HubCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The one picture of a widget or skin listing, kept in the staging store with
 * no moderation queue. `$table` is `widget` or `skin`, written by the caller
 * and never taken from a request. The caller checks who may change it, and
 * gives the listing's cache tag and its own words.
 */
final class ListingPicture
{
    /**
     * Stores a PNG or WebP as the listing's picture, replacing any before it.
     *
     * @param  array{imageSaved: string, imageNotSaved: string, wrongType: string}  $messages
     * @return array{ok: bool, message: string}
     */
    public static function upload(string $table, string $id, string $tag, array $messages, mixed $file, string $note = ''): array
    {
        $refusal = ImageUpload::refuseImageFile($file);
        if ($refusal !== null) {
            return $refusal;
        }
        $bytes = (string) file_get_contents($file->getRealPath());
        $header = ImageHeader::read(substr($bytes, 0, ImageHeader::BYTES));
        if ($header === null) {
            return ['ok' => false, 'message' => $messages['wrongType']];
        }
        $path = $table.'s/'.$id.'/image.'.($header['mime'] === 'image/png' ? 'png' : 'webp');
        $before = DB::table($table)->where('id', $id)->value('image_path');
        try {
            StagedObjects::upload($path, $bytes, $header['mime'], true);
        } catch (StagedObjectException $e) {
            Log::error("{$table}Image: {$path} was not stored", ['error' => $e->getMessage()]);

            return ['ok' => false, 'message' => $messages['imageNotSaved']];
        }
        // The hash is over the bytes, so the picture's address changes with them.
        try {
            StagedStorage::claim($path, fn () => DB::table($table)->where('id', $id)->update([
                'image_path' => $path,
                'image_hash' => hash('sha256', $bytes),
                'image_staged_tier' => 'bucket',
                'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]));
        } catch (PicturePathReserved $e) {
            Log::error("{$table}Image: {$path} was not claimed", ['error' => $e->getMessage()]);

            return ['ok' => false, 'message' => $messages['imageNotSaved']];
        }
        HubCache::invalidate([$tag]);
        if (is_string($before) && $before !== $path) {
            StagedObjects::remove([$before]);
        }

        return ['ok' => true, 'message' => trim(ImageUpload::note($note).' '.$messages['imageSaved'])];
    }

    /** @return array{ok: bool, message: string} */
    public static function remove(string $table, string $id, string $tag, string $message): array
    {
        $path = DB::table($table)->where('id', $id)->value('image_path');
        DB::table($table)->where('id', $id)->update(['image_path' => null, 'image_hash' => null, 'image_staged_tier' => null, 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u')]);
        HubCache::invalidate([$tag]);
        if (is_string($path)) {
            StagedObjects::remove([$path]);
        }

        return ['ok' => true, 'message' => $message];
    }
}
