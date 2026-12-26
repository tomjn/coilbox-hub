<?php

namespace App\Domain\Engines;

use App\Domain\Mirrors\CatalogueChanges;
use App\Domain\Mirrors\Sources;
use App\Support\Site;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Rules shared by the engine upload and the engine pages.
 */
final class Engines
{
    public const NOTE_MAX = 1000;

    public const WARNING = 'Unofficial test build. Not made or supported by the Recoil team. It may crash, desync in multiplayer or damage your settings. Use it only if you know why you want it.';

    /** What each platform in `EngineFilename::PLATFORMS` is, in words a player knows. */
    public const PLATFORM_LABELS = [
        'amd64-linux' => 'Linux',
        'amd64-windows' => 'Windows',
        'arm64-macos' => 'macOS on Apple silicon',
    ];

    public static function platformLabel(string $platform): string
    {
        return self::PLATFORM_LABELS[$platform] ?? $platform;
    }

    /** A file size people can read at a glance, in the units a file manager shows. */
    public static function size(int $bytes): string
    {
        return match (true) {
            $bytes < 1024 => number_format($bytes).' bytes',
            // Picked from the rounded value, so a file just under 1 MB reads 1.0 MB, not 1,024.0 KB.
            round($bytes / 1024, 1) < 1024 => number_format($bytes / 1024, 1).' KB',
            default => number_format($bytes / 1024 / 1024, 1).' MB',
        };
    }

    public static function pagePath(string $version, string $platform): string
    {
        return '/engines/'.rawurlencode($version).'/'.rawurlencode($platform);
    }

    /**
     * Listed engines, newest first, optionally for one platform.
     *
     * @return list<array{id: string, version: string, platform: string, filename: string, size: int, sha256: string, note: string, listed_at: string, page_url: string, sources: list<string>}>
     */
    public static function listed(?string $platform = null): array
    {
        $rows = self::query()->when($platform !== null, fn ($q) => $q->where('platform', $platform))
            ->orderByDesc('listed_at')->orderByDesc('id')->get()->all();

        return self::shape($rows);
    }

    /**
     * One listed engine, even when no mirror holds it.
     *
     * @return array{id: string, version: string, platform: string, filename: string, size: int, sha256: string, note: string, listed_at: string, page_url: string, sources: list<string>, uploader: ?string}|null
     */
    public static function find(string $version, string $platform): ?array
    {
        $row = self::query()->where('version', $version)->where('platform', $platform)->first();
        if ($row === null) {
            return null;
        }

        return self::shape([$row])[0] + ['uploader' => $row->uploader];
    }

    /**
     * Replaces the note on a listed engine. Its uploader or a moderator may.
     * The change counts once in the catalogue, so mirrors and Coilbox see it.
     *
     * @return 'saved'|'not_allowed'|'not_found'|'bad_note'
     */
    public static function setNote(string $archiveId, string $userId, bool $moderator, string $note): string
    {
        // A browser counts a line break as one character and sends it as two.
        $note = trim((string) preg_replace('/\r\n?/', "\n", $note));

        return DB::transaction(function () use ($archiveId, $userId, $moderator, $note) {
            $row = DB::table('archive')->where('id', $archiveId)->where('kind', 'engine')->where('state', 'listed')->lockForUpdate()->first();
            if ($row === null) {
                return 'not_found';
            }
            if (! $moderator && $row->uploader !== $userId) {
                return 'not_allowed';
            }
            if ($note === '' || mb_strlen($note) > self::NOTE_MAX) {
                return 'bad_note';
            }
            CatalogueChanges::touch(DB::table('archive')->where('id', $archiveId), ['description' => $note], now('UTC')->format('Y-m-d H:i:s.u'));
            CatalogueChanges::bump();

            return 'saved';
        });
    }

    private static function query(): Builder
    {
        return DB::table('archive')->where('kind', 'engine')->where('state', 'listed');
    }

    /**
     * @param  list<object>  $rows
     * @return list<array{id: string, version: string, platform: string, filename: string, size: int, sha256: string, note: string, listed_at: string, page_url: string, sources: list<string>}>
     */
    private static function shape(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $held = DB::table('archive_mirror as am')->join('mirror as m', 'm.id', '=', 'am.mirror_id')
            ->whereIn('am.archive_id', array_map(fn ($r) => $r->id, $rows))->where('m.enabled', true)->where('m.healthy', true)
            ->orderBy('m.id')->get(['am.archive_id', 'm.base_url']);
        $byId = [];
        $sources = [];
        foreach ($rows as $row) {
            $byId[(string) $row->id] = $row;
            $sources[(string) $row->id] = [];
        }
        foreach ($held as $copy) {
            $row = $byId[(string) $copy->archive_id];
            $sources[(string) $copy->archive_id][] = $copy->base_url.'/engines/'.Sources::segment((string) $row->filename);
        }

        return array_map(fn ($row) => [
            'id' => (string) $row->id,
            'version' => (string) $row->version,
            'platform' => (string) $row->platform,
            'filename' => (string) $row->filename,
            'size' => (int) $row->size,
            'sha256' => (string) $row->sha256,
            'note' => (string) $row->description,
            'listed_at' => CarbonImmutable::parse((string) $row->listed_at, 'UTC')->utc()->format('Y-m-d\TH:i:s\Z'),
            'page_url' => Site::absolute(self::pagePath((string) $row->version, (string) $row->platform)),
            'sources' => $sources[(string) $row->id],
        ], $rows);
    }
}
