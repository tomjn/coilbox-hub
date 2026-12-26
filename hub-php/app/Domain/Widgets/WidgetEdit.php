<?php

namespace App\Domain\Widgets;

use App\Domain\Assets\ImageHeader;
use App\Domain\Assets\PicturePathReserved;
use App\Domain\Assets\StagedObjectException;
use App\Domain\Assets\StagedObjects;
use App\Domain\Assets\StagedStorage;
use App\Domain\Games\ImageUpload;
use App\Support\HubCache;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * An owner or a moderator editing a widget listing (#713). Only the title,
 * description, author credit, games and image change here. The source address
 * never does: an author moves a widget by changing `@updateURL` in the file.
 *
 * The image is kept as game art is, in the staging store on the droplet's
 * disk, at a fixed path each upload replaces. It has no moderation queue,
 * because only the owner or a moderator can upload it, as with game art.
 */
final class WidgetEdit
{
    /** The details an owner may change. The licence comes from the file, so it stays as it was added. */
    public const FIELDS = ['title', 'description', 'author'];

    public const MESSAGES = [
        'saved' => 'Listing saved.',
        'imageSaved' => 'Image uploaded.',
        'imageRemoved' => 'Image removed.',
        'imageNotSaved' => 'The image could not be saved. Try again in a few minutes.',
        'wrongType' => ImageUpload::UPLOAD_MESSAGES['wrongType'],
    ];

    /**
     * Whether this person may edit the listing: its owner, or a moderator.
     * `$moderator` is only asked when they are not the owner.
     *
     * @param  array<string, mixed>  $widget  From {@see Widgets::find()}.
     * @param  callable(): bool  $moderator
     */
    public static function mayEdit(array $widget, ?string $userId, callable $moderator): bool
    {
        return $userId !== null && ($widget['owner_user_id'] === $userId || $moderator());
    }

    /**
     * Saves the details and games. Anything else in the input, such as a
     * `source_url`, is ignored.
     *
     * @param  array<string, mixed>  $input
     * @return array{ok: bool, message: string}
     */
    public static function save(string $id, array $input): array
    {
        $details = WidgetAdd::details($input, self::FIELDS);
        if (! $details['ok']) {
            return ['ok' => false, 'message' => $details['message']];
        }
        $games = $input['games'] ?? [];
        $picked = WidgetAdd::games(is_array($games) ? array_values($games) : $games);
        if (! $picked['ok']) {
            return ['ok' => false, 'message' => $picked['message']];
        }
        DB::transaction(function () use ($id, $details, $picked) {
            DB::table('widget')->where('id', $id)->update([
                'title' => $details['values']['title'],
                'description' => $details['values']['description'],
                'author' => $details['values']['author'],
                'updated_at' => self::now(),
            ]);
            // The form offers no hidden game, so their links stay as they are.
            DB::table('widget_game')->where('widget_id', $id)
                ->whereNotIn('game_id', DB::table('game')->whereNotNull('hidden_at')->select('id'))
                ->delete();
            DB::table('widget_game')->insert(array_map(fn (string $game) => ['widget_id' => $id, 'game_id' => $game], $picked['ids']));
        });
        HubCache::invalidate([HubCache::widget($id)]);

        return ['ok' => true, 'message' => self::MESSAGES['saved']];
    }

    /**
     * Stores a PNG or WebP as the widget's image, replacing any before it.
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
        $path = 'widgets/'.$id.'/image.'.($header['mime'] === 'image/png' ? 'png' : 'webp');
        $before = DB::table('widget')->where('id', $id)->value('image_path');
        try {
            StagedObjects::upload($path, $bytes, $header['mime'], true);
        } catch (StagedObjectException $e) {
            Log::error("widgetImage: {$path} was not stored", ['error' => $e->getMessage()]);

            return ['ok' => false, 'message' => self::MESSAGES['imageNotSaved']];
        }
        // The hash is over the bytes, so the page's image address changes with them.
        try {
            StagedStorage::claim($path, fn () => DB::table('widget')->where('id', $id)->update([
                'image_path' => $path,
                'image_hash' => hash('sha256', $bytes),
                'image_staged_tier' => 'bucket',
                'updated_at' => self::now(),
            ]));
        } catch (PicturePathReserved $e) {
            Log::error("widgetImage: {$path} was not claimed", ['error' => $e->getMessage()]);

            return ['ok' => false, 'message' => self::MESSAGES['imageNotSaved']];
        }
        HubCache::invalidate([HubCache::widget($id)]);
        if (is_string($before) && $before !== $path) {
            StagedObjects::remove([$before]);
        }
        $note = ImageUpload::note($note);

        return ['ok' => true, 'message' => trim($note.' '.self::MESSAGES['imageSaved'])];
    }

    /** @return array{ok: bool, message: string} */
    public static function removeImage(string $id): array
    {
        $path = DB::table('widget')->where('id', $id)->value('image_path');
        DB::table('widget')->where('id', $id)->update(['image_path' => null, 'image_hash' => null, 'image_staged_tier' => null, 'updated_at' => self::now()]);
        HubCache::invalidate([HubCache::widget($id)]);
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
