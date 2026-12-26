<?php

namespace App\Domain\Maps;

use App\Domain\Account\Caller;
use App\Domain\Account\Capabilities;
use App\Domain\Games\Download;
use App\Domain\Mirrors\ArchivePages;
use App\Domain\Moderation\MapOwnership;
use App\Support\HubCache;
use App\Support\Text;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The writes a map's owner, an owner of one of its authors, or a moderator
 * makes from the map's edit page, plus asking to own a map or an author.
 *
 * The rule is {@see MapEditors}. Anybody may read a map's download sources,
 * and only a visitor it says may edit the map may add or remove them. Each
 * write asks it first for the visitor, so a refusal says so before anything
 * is tried.
 */
final class MapEdits
{
    public const KINDS = ['url', 'github'];

    public const OWNERSHIP_MESSAGES = [
        'sent' => 'Request sent. A moderator will look at it.',
        'already' => 'You have already asked for that. A moderator will look at it.',
        'notSaved' => 'The request could not be sent. Try again in a few minutes.',
        'notSent' => 'The form did not reach the hub. Reload the page and try again.',
    ];

    public const DOWNLOADS_MESSAGES = [
        'saved' => 'Downloads saved.',
        'signedOut' => 'You are signed out. Sign in, then save your changes again.',
        'notAllowed' => 'You can no longer change this map. Only its owner, an owner of its author, or a moderator can save its downloads.',
        'notSaved' => 'The downloads could not be saved. Try again in a few minutes.',
        'notSent' => 'The form did not reach the hub. Reload the page and try again.',
    ];

    /**
     * The map behind a slug when this visitor may edit it, else null. Null
     * also covers an unknown slug and a failed read, so a stranger cannot
     * tell a map they may not edit from one that does not exist.
     *
     * @return array{id: string, map_name: string}|null
     */
    public static function editableMap(?Caller $session, string $slug): ?array
    {
        if ($session === null || $slug === '') {
            return null;
        }
        try {
            $map = DB::table('map')->where('slug', $slug)->first(['id', 'map_name']);
            if ($map === null) {
                return null;
            }

            return self::canEdit($session, (string) $map->id) ? ['id' => (string) $map->id, 'map_name' => (string) $map->map_name] : null;
        } catch (QueryException) {
            return null;
        }
    }

    /** Whether this visitor may edit one map's sources. A failed read is no. */
    public static function canEdit(?Caller $session, string $mapId): bool
    {
        if ($session?->userId() === null) {
            return false;
        }
        try {
            return MapEditors::canEdit($session->userId(), Capabilities::isModerator($session), $mapId);
        } catch (QueryException) {
            return false;
        }
    }

    /**
     * One map's sources as the edit form shows them, in order.
     *
     * @return list<array<string, mixed>>
     */
    public static function downloads(string $mapId): array
    {
        try {
            return Download::readDownloads(DB::table('map_download_source')->where('map_id', $mapId)->orderBy('sort_order')->orderBy('id')
                ->get(['kind', 'value', 'asset', 'filename'])->map(fn (object $row) => (array) $row)->all());
        } catch (QueryException) {
            return [];
        }
    }

    /**
     * The map's uploads to the hub mirrors, newest first, each with the mirrors
     * holding it. Null when they could not be read, so the page can say so
     * rather than claim there are none.
     *
     * @return list<array<string, mixed>>|null
     */
    public static function mirrorStatus(Caller $session, string $mapId): ?array
    {
        try {
            return ArchivePages::forMap($session, $mapId);
        } catch (QueryException) {
            return null;
        }
    }

    /**
     * The ordered sources, replaced whole on every save. The new list goes in
     * before the old one comes out, the order game sources are saved in, so a
     * failed insert leaves the list the editor had.
     *
     * @return array{ok: bool, message: string}
     */
    public static function editDownloadSources(?Caller $session, ?string $userId, string $slug, string $payload): array
    {
        $messages = self::DOWNLOADS_MESSAGES;
        if ($slug === '') {
            return self::no($messages['notSent']);
        }
        if ($session === null || $userId === null) {
            return self::no($messages['signedOut']);
        }
        $parsed = Download::parseDownloads($payload, self::KINDS, 'map');
        if (! $parsed['ok']) {
            return self::no($parsed['message']);
        }
        $map = self::editableMap($session, $slug);
        if ($map === null) {
            return self::no($messages['notAllowed']);
        }

        $rows = [];
        foreach ($parsed['downloads'] as $index => $download) {
            $rows[] = [
                'map_id' => $map['id'],
                'kind' => $download['kind'],
                'value' => $download['value'],
                'asset' => $download['asset'] ?? null,
                'filename' => $download['filename'] ?? null,
                'sort_order' => $index,
            ];
        }
        try {
            self::checkSources($rows);
            // The new list and the old one's removal in one transaction, so a failure leaves the list the editor had.
            DB::transaction(function () use ($map, $rows) {
                $held = DB::table('map_download_source')->where('map_id', $map['id'])->lockForUpdate()->get(['id', 'kind', 'value', 'sha256']);
                // The form sends no hashes, so a source that stays keeps the one it had.
                $hashes = [];
                foreach ($held as $source) {
                    if ($source->kind === 'url' && $source->sha256 !== null) {
                        $hashes[(string) $source->value] = (string) $source->sha256;
                    }
                }
                foreach ($rows as &$row) {
                    $row['sha256'] = $row['kind'] === 'url' ? ($hashes[$row['value']] ?? null) : null;
                }
                unset($row);
                $held = $held->pluck('id')->all();
                if ($rows !== []) {
                    DB::table('map_download_source')->insert($rows);
                }
                if ($held !== []) {
                    DB::table('map_download_source')->whereIn('id', $held)->delete();
                }
            });
        } catch (QueryException|Refused $e) {
            Log::error("editMapDownloadSources: {$slug} was not saved", ['error' => $e->getMessage()]);

            return self::no($messages['notSaved']);
        }

        HubCache::invalidate([HubCache::map($slug)]);

        return ['ok' => true, 'message' => $messages['saved']];
    }

    /**
     * Add one `url` source after a map's existing ones, for a script that
     * knows the map by its versioned name (#738). The same people as the edit
     * form may do it. A value the map already has adds nothing, so a batch
     * job can run again safely.
     *
     * @return array{ok: true, outcome: 'added'|'already_there', slug: string}|array{ok: false, status: int, error: string}
     */
    public static function addDownloadSource(Caller $session, string $mapName, string $kind, string $value, string $filename): array
    {
        if ($kind !== 'url') {
            return self::refused('Only a "url" source can be added here.', 422);
        }
        $parsed = Download::parseDownload($kind, $value, '', $filename);
        if (! $parsed['ok']) {
            return self::refused($parsed['message'], 422);
        }
        if ($parsed['download'] === null) {
            return self::refused('"value" must be the web address to download the map from.', 422);
        }
        $download = $parsed['download'];

        try {
            $map = DB::table('map')->where('map_name', $mapName)->first(['id', 'slug']);
        } catch (QueryException $e) {
            Log::error("addDownloadSource: {$mapName} could not be read", ['error' => $e->getMessage()]);

            return self::refused('The map catalog could not be read just now.', 503);
        }
        if ($map === null) {
            return self::refused('The hub has no facts for that map. Send them to POST /api/v1/maps, then try again.', 404);
        }
        $slug = (string) $map->slug;
        if (! self::canEdit($session, (string) $map->id)) {
            return self::refused('Only the map\'s owner, an owner of its author, or a moderator can add its downloads.', 403);
        }

        try {
            $held = DB::table('map_download_source')->where('map_id', $map->id)->get(['value', 'sort_order'])->map(fn (object $row) => (array) $row)->all();
        } catch (QueryException $e) {
            Log::error("addDownloadSource: {$slug} sources could not be read", ['error' => $e->getMessage()]);

            return self::refused('The map catalog could not be read just now.', 503);
        }
        if (in_array($download['value'], array_column($held, 'value'), true)) {
            return ['ok' => true, 'outcome' => 'already_there', 'slug' => $slug];
        }
        if (count($held) >= Download::MAX_DOWNLOADS) {
            return self::refused('A map holds at most '.Download::MAX_DOWNLOADS.' download sources.', 422);
        }

        $last = array_map('intval', array_column($held, 'sort_order'));
        $row = [
            'map_id' => (string) $map->id,
            'kind' => $download['kind'],
            'value' => $download['value'],
            'filename' => $download['filename'],
            'sort_order' => $last === [] ? 0 : max($last) + 1,
        ];
        try {
            self::checkSources([$row]);
            DB::table('map_download_source')->insert($row);
        } catch (QueryException|Refused $e) {
            Log::error("addDownloadSource: {$slug} was not saved", ['error' => $e->getMessage()]);

            return self::refused('The download could not be saved just now.', 503);
        }

        HubCache::invalidate([HubCache::map($slug)]);

        return ['ok' => true, 'outcome' => 'added', 'slug' => $slug];
    }

    /**
     * What a signed in visitor may ask to own from this map's page: the map
     * when nobody owns it, and each credited author nobody owns.
     *
     * @param  array<string, mixed>  $page  {@see MapPage::load()}
     * @return list<array{value: string, label: string}>
     */
    public static function ownershipTargets(array $page): array
    {
        $targets = [];
        if (($page['ownerUserId'] ?? null) === null) {
            $targets[] = ['value' => 'map', 'label' => 'This map'];
        }
        foreach ($page['facts']['authors'] ?? [] as $author) {
            if (! in_array($author['key'], $page['ownedAuthorKeys'] ?? [], true)) {
                $targets[] = ['value' => 'author:'.$author['key'], 'label' => 'Every map by '.$author['name']];
            }
        }

        return $targets;
    }

    /**
     * Ask to own a map or one of its authors. Only a target the page offered
     * is accepted, so nobody files a request for an author the map does not
     * credit. Answers which of {@see OWNERSHIP_MESSAGES} to show.
     */
    public static function requestOwnership(Caller $session, string $userId, string $slug, string $target, string $note): string
    {
        $page = MapPage::cached($slug);
        if ($page === null || ! in_array($target, array_column(self::ownershipTargets($page), 'value'), true)) {
            return 'notSent';
        }
        $note = mb_substr(trim(Text::unixLines($note)), 0, 2000);
        $isMap = $target === 'map';

        return MapOwnership::ask($session, $userId, $isMap ? $page['mapId'] : null, $isMap ? null : substr($target, strlen('author:')), $note !== '' ? $note : null);
    }

    /**
     * The checks on `map_download_source`, which MariaDB does not hold.
     *
     * @param  list<array<string, mixed>>  $rows
     *
     * @throws Refused
     */
    private static function checkSources(array $rows): void
    {
        foreach ($rows as $row) {
            if (($violation = MapTables::violation('map_download_source', $row)) !== null) {
                throw new Refused($violation);
            }
        }
    }

    private static function no(string $message): array
    {
        return ['ok' => false, 'message' => $message];
    }

    private static function refused(string $error, int $status): array
    {
        return ['ok' => false, 'status' => $status, 'error' => $error];
    }
}
