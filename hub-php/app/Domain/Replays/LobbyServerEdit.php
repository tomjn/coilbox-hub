<?php

namespace App\Domain\Replays;

use App\Domain\Assets\ImageHeader;
use App\Domain\Assets\PicturePathReserved;
use App\Domain\Assets\StagedObjectException;
use App\Domain\Assets\StagedObjects;
use App\Domain\Assets\StagedStorage;
use App\Domain\Games\ImageUpload;
use App\Support\Text;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Editing what a lobby server's page shows (#808). The address name, the
 * addresses and how to connect to each are changed on the list, through
 * {@see LobbyServers}.
 *
 * The icon and banner are kept as game art and widget images are: in the
 * staging store on the droplet's disk, at a fixed path each upload replaces,
 * with no moderation queue. A new picture column here must also be named in
 * `StagedStorage::LISTING_PICTURES`, or the daily sweep deletes its files.
 */
final class LobbyServerEdit
{
    public const DESCRIPTION_MAX = 4000;

    public const URL_MAX = 512;

    private const DISCORD_HOSTS = ['discord.gg', 'discord.com', 'www.discord.com'];

    /** The upload form's `kind`, named as the browser's picture script names its shapes, to this table's column. */
    private const KINDS = ['logo' => 'icon', 'banner' => 'banner'];

    private const GONE = 'That server is not in the list.';

    /** The text fields an owner may change (#809). How to connect, the addresses and the address name stay with moderators. */
    private const BRANDING = ['label', 'description', 'website', 'discord'];

    /**
     * A moderator's or an owner's save: the name, description, links and
     * whether the server is listed. Anything else in the input is ignored.
     * Protocol, TLS and the self-signed setting are kept for each address, and
     * moderators change them through {@see LobbyServers::setConnection()} (#835).
     *
     * @param  array<string, mixed>  $input
     * @return array{ok: bool, message: string}
     */
    public static function saveBranding(int $id, array $input): array
    {
        return self::write($id, $input, self::BRANDING, ['listed']);
    }

    /**
     * A moderator's change to the server's map service URL (#1034). Owners cannot
     * set it, because Coilbox sends requests to it. Blank takes it away.
     *
     * @return array{ok: bool, message: string}
     */
    public static function saveMapService(int $id, mixed $url): array
    {
        if (! is_string($url)) {
            return self::no('Send the map service address as text.');
        }
        $url = trim($url);
        if ($url !== '' && ! self::address($url, ['http', 'https'])) {
            return self::no('Give the map service as a full address starting https:// or http://, up to '.self::URL_MAX.' characters.');
        }
        if (DB::table('lobby_server')->where('id', $id)->doesntExist()) {
            return self::no(self::GONE);
        }
        DB::table('lobby_server')->where('id', $id)->update(['map_service_url' => $url === '' ? null : $url]);

        return ['ok' => true, 'message' => $url === '' ? 'Map service taken away.' : 'Map service saved.'];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<string>  $fields  text fields to write
     * @param  list<string>  $ticks  checkboxes to write, false when absent
     * @return array{ok: bool, message: string}
     */
    private static function write(int $id, array $input, array $fields, array $ticks): array
    {
        $values = [];
        foreach ($fields as $field) {
            $value = $input[$field] ?? '';
            if (! is_string($value)) {
                return self::no('Send the '.$field.' as text.');
            }
            $values[$field] = trim(Text::unixLines($value));
        }
        if ($values['label'] === '' || mb_strlen($values['label']) > LobbyServers::LABEL_MAX) {
            return self::no(LobbyServers::badLabel());
        }
        if (mb_strlen($values['description']) > self::DESCRIPTION_MAX) {
            return self::no('The description may be at most '.self::DESCRIPTION_MAX.' characters.');
        }
        if ($values['website'] !== '' && ! self::address($values['website'], ['http', 'https'])) {
            return self::no('Give the website as a full address starting https:// or http://, up to '.self::URL_MAX.' characters.');
        }
        if ($values['discord'] !== '' && ! self::address($values['discord'], ['https'], self::DISCORD_HOSTS)) {
            return self::no('Give the Discord link as an invite address starting https://discord.gg/ or https://discord.com/.');
        }
        if (DB::table('lobby_server')->where('id', $id)->doesntExist()) {
            return self::no(self::GONE);
        }
        $checked = [];
        foreach ($ticks as $tick) {
            $checked[$tick] = (bool) ($input[$tick] ?? false);
        }
        DB::table('lobby_server')->where('id', $id)->update(array_map(fn ($v) => $v === '' ? null : $v, $values) + $checked);

        return ['ok' => true, 'message' => 'Server saved.'];
    }

    /**
     * Stores a PNG or WebP as the server's icon or banner, replacing any
     * before it.
     *
     * @return array{ok: bool, message: string}
     */
    public static function uploadPicture(int $id, string $kind, mixed $file, string $note = ''): array
    {
        $column = self::KINDS[$kind] ?? null;
        if ($column === null) {
            return self::no(ImageUpload::UPLOAD_MESSAGES['noKind']);
        }
        $refusal = ImageUpload::refuseImageFile($file);
        if ($refusal !== null) {
            return $refusal;
        }
        $bytes = (string) file_get_contents($file->getRealPath());
        $header = ImageHeader::read(substr($bytes, 0, ImageHeader::BYTES));
        if ($header === null) {
            return self::no(ImageUpload::UPLOAD_MESSAGES['wrongType']);
        }
        $row = DB::table('lobby_server')->where('id', $id)->first();
        if ($row === null) {
            return self::no(self::GONE);
        }
        $path = 'lobby-servers/'.$id.'/'.$column.'.'.($header['mime'] === 'image/png' ? 'png' : 'webp');
        try {
            StagedObjects::upload($path, $bytes, $header['mime'], true);
        } catch (StagedObjectException $e) {
            Log::error("lobbyServerPicture: {$path} was not stored", ['error' => $e->getMessage()]);

            return self::no(ImageUpload::UPLOAD_MESSAGES['notSaved']);
        }
        // The hash is over the bytes, so the page's picture address changes with them.
        try {
            StagedStorage::claim($path, fn () => DB::table('lobby_server')->where('id', $id)
                ->update([$column.'_path' => $path, $column.'_hash' => hash('sha256', $bytes)]));
        } catch (PicturePathReserved $e) {
            Log::error("lobbyServerPicture: {$path} was not claimed", ['error' => $e->getMessage()]);

            return self::no(ImageUpload::UPLOAD_MESSAGES['notSaved']);
        }
        $before = $row->{$column.'_path'};
        if ($before !== null && $before !== $path) {
            StagedObjects::remove([$before]);
        }

        return ['ok' => true, 'message' => trim(ImageUpload::note($note).' '.ucfirst($column).' uploaded.')];
    }

    /** @return array{ok: bool, message: string} */
    public static function removePicture(int $id, string $kind): array
    {
        $column = self::KINDS[$kind] ?? null;
        $row = DB::table('lobby_server')->where('id', $id)->first();
        if ($column === null || $row === null) {
            return self::no($row === null ? self::GONE : ImageUpload::UPLOAD_MESSAGES['noKind']);
        }
        DB::table('lobby_server')->where('id', $id)->update([$column.'_path' => null, $column.'_hash' => null]);
        if ($row->{$column.'_path'} !== null) {
            StagedObjects::remove([$row->{$column.'_path'}]);
        }

        return ['ok' => true, 'message' => ucfirst($column).' removed.'];
    }

    /**
     * Whether this is a full web address a page may link to, so no `javascript:`
     * or other scheme reaches an `href`.
     *
     * @param  list<string>  $schemes
     * @param  list<string>|null  $hosts
     */
    private static function address(string $url, array $schemes, ?array $hosts = null): bool
    {
        if (strlen($url) > self::URL_MAX || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return false;
        }

        return in_array(strtolower((string) parse_url($url, PHP_URL_SCHEME)), $schemes, true)
            && ($hosts === null || in_array(strtolower((string) parse_url($url, PHP_URL_HOST)), $hosts, true));
    }

    /** @return array{ok: false, message: string} */
    private static function no(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }
}
