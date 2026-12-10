<?php

namespace App\Domain\Mirrors;

use App\Data\Client;
use App\Data\Tables;
use App\Data\Values;
use App\Domain\Engines\Engines;
use App\Domain\Maps\MapEdits;
use App\Domain\Moderation\Access;
use Illuminate\Support\Facades\DB;

/**
 * The uploaded archives listed on three pages (#993), each for its own
 * visitors, checked here:
 *
 * - {@see mine()}: a signed in account's own uploads and its games' uploads.
 * - {@see moderation()}: every listed upload, for moderators.
 * - {@see forMap()}: a map's uploads, for whoever may edit the map.
 */
final class ArchivePages
{
    /**
     * The visitor's own uploads, and every upload of a game they own, newest
     * first. Empty for somebody signed out. Was `my_archives`.
     *
     * @return list<array<string, mixed>>
     */
    public static function mine(?Client $client): array
    {
        $user = $client?->knownUserId();
        if ($user === null) {
            return [];
        }
        $owned = DB::table('game')->where('owner_user_id', $user)->pluck('id')->all();
        $rows = DB::table('archive')->where('state', '<>', 'failed')
            ->where(fn ($q) => $q->where('uploader', $user)->orWhereIn('game_id', $owned))
            ->orderByDesc('created_at')->orderBy('id')->get();
        $ts = fn ($value) => Values::read('ts', $value);

        return $rows->map(fn ($a) => Values::jsonbKeys([
            'id' => $a->id,
            'filename' => $a->filename,
            'kind' => $a->kind,
            'state' => $a->state,
            'internal_name' => $a->internal_name,
            'version' => $a->version,
            'created_at' => $ts($a->created_at),
            'listed_at' => $ts($a->listed_at),
            'removed_at' => $ts($a->removed_at),
            'removal_reason' => $a->removal_reason,
            'mine' => $a->uploader === $user,
            'via_game' => $a->game_id !== null && in_array($a->game_id, $owned, true),
        ]))->all();
    }

    /**
     * Reported archives first, then the newest listed uploads whose file name
     * holds the query. Null for anybody but a moderator. Was
     * `moderation_archives`.
     *
     * @return array{reported: list<array<string, mixed>>, recent: list<array<string, mixed>>}|null
     */
    public static function moderation(?Client $client, ?string $query): ?array
    {
        if ($client?->knownUserId() === null || ! Access::isModerator($client)) {
            return null;
        }
        $query = mb_strtolower(Tables::btrim($query ?? ''));

        $reports = [];
        $first = [];
        foreach (DB::table('archive_mismatch')->whereNull('handled_at')->orderBy('created_at')->orderBy('id')->get() as $report) {
            $reports[$report->archive_id][] = Values::jsonbKeys([
                'found' => Values::read('json', $report->found),
                'created_at' => Values::read('ts', $report->created_at),
            ]);
            $first[$report->archive_id] ??= $report->created_at;
        }
        $reported = DB::table('archive')->whereIn('id', array_keys($first))->where('state', 'listed')->get()->all();
        usort($reported, fn ($a, $b) => strcmp($first[$a->id], $first[$b->id]) ?: strcmp($a->id, $b->id));

        $recent = [];
        foreach (DB::table('archive')->where('state', 'listed')->orderByDesc('listed_at')->orderBy('id')->get() as $archive) {
            if ($query === '' || str_contains((string) $archive->filename_lower, $query)) {
                $recent[] = $archive;
                if (count($recent) === 100) {
                    break;
                }
            }
        }

        $rows = self::moderationRows([...$reported, ...$recent]);

        return [
            'recent' => array_map(fn ($a) => $rows[$a->id], $recent),
            'reported' => array_map(fn ($a) => Values::jsonbKeys($rows[$a->id] + ['reports' => $reports[$a->id]]), $reported),
        ];
    }

    /**
     * Every upload of a map's archive except failed ones, newest first, with
     * the mirrors that last reported holding each. Null for anybody who may
     * not edit the map. Was `map_mirror_status`.
     *
     * @return list<array<string, mixed>>|null
     */
    public static function forMap(?Client $client, string $mapId): ?array
    {
        $mapId = strtolower($mapId);
        if (! MapEdits::canEdit($client, $mapId)) {
            return null;
        }
        $name = DB::table('map')->where('id', $mapId)->value('map_name');
        if ($name === null) {
            return [];
        }
        $user = $client?->knownUserId();
        $archives = DB::table('archive')->where('kind', 'map')->where('internal_name', $name)->where('state', '<>', 'failed')
            ->orderByDesc('created_at')->orderBy('id')->get();
        $held = [];
        $copies = DB::table('archive_mirror as am')->join('mirror as m', 'm.id', '=', 'am.mirror_id')
            ->whereIn('am.archive_id', $archives->pluck('id')->all())->orderBy('m.id')
            ->get(['am.archive_id', 'am.last_seen_at', 'm.name', 'm.enabled', 'm.healthy']);
        foreach ($copies as $copy) {
            $held[$copy->archive_id][] = Values::jsonbKeys([
                'name' => $copy->name,
                'linked' => (bool) $copy->enabled && (bool) $copy->healthy,
                'last_seen_at' => Values::read('ts', $copy->last_seen_at),
            ]);
        }
        $ts = fn ($value) => Values::read('ts', $value);

        return $archives->map(fn ($a) => Values::jsonbKeys([
            'filename' => $a->filename,
            'state' => $a->state,
            'created_at' => $ts($a->created_at),
            'listed_at' => $ts($a->listed_at),
            'removed_at' => $ts($a->removed_at),
            'removal_reason' => $a->removal_reason,
            'mine' => $a->uploader === $user,
            'mirrors' => $held[$a->id] ?? [],
        ]))->all();
    }

    /**
     * Each archive's row on the moderation page, by id: its facts, its hub
     * page, who uploaded it and links to the copies on healthy mirrors.
     *
     * @param  list<object>  $archives
     * @return array<string, array<string, mixed>>
     */
    private static function moderationRows(array $archives): array
    {
        if ($archives === []) {
            return [];
        }
        $mapNames = array_values(array_unique(array_map(fn ($a) => $a->internal_name, array_filter($archives, fn ($a) => $a->kind === 'map'))));
        $slugs = $mapNames === [] ? [] : DB::table('map')->whereIn('map_name', $mapNames)->pluck('slug', 'map_name')->all();
        $gameIds = array_values(array_unique(array_filter(array_map(fn ($a) => $a->game_id, $archives))));
        $shortnames = $gameIds === [] ? [] : DB::table('game')->whereIn('id', $gameIds)->pluck('shortname', 'id')->all();
        $uploaders = array_values(array_unique(array_filter(array_map(fn ($a) => $a->uploader, $archives))));
        $names = $uploaders === [] ? [] : DB::table('profile')->whereIn('user_id', $uploaders)->pluck('display_name', 'user_id')->all();
        $copies = [];
        $held = DB::table('archive_mirror as am')->join('mirror as m', 'm.id', '=', 'am.mirror_id')
            ->whereIn('am.archive_id', array_map(fn ($a) => $a->id, $archives))->where('m.enabled', true)->where('m.healthy', true)
            ->orderBy('m.id')->get(['am.archive_id', 'm.base_url']);
        $byId = [];
        foreach ($archives as $archive) {
            $byId[$archive->id] = $archive;
        }
        foreach ($held as $copy) {
            $archive = $byId[$copy->archive_id];
            $copies[$copy->archive_id][] = $copy->base_url.'/'.$archive->kind.'s/'.Sources::segment((string) $archive->filename);
        }

        $rows = [];
        foreach ($byId as $id => $a) {
            $page = match ($a->kind) {
                'map' => isset($slugs[$a->internal_name]) ? '/map/'.Sources::segment((string) $slugs[$a->internal_name]) : null,
                'engine' => Engines::pagePath((string) $a->version, (string) $a->platform),
                default => isset($shortnames[$a->game_id]) ? '/games/'.Sources::segment((string) $shortnames[$a->game_id]) : null,
            };
            $rows[$id] = Values::jsonbKeys([
                'id' => $a->id,
                'sha256' => $a->sha256,
                'filename' => $a->filename,
                'kind' => $a->kind,
                'internal_name' => $a->internal_name,
                'version' => $a->version,
                'platform' => $a->platform,
                'shortname' => $a->shortname,
                'author' => $a->author,
                'size' => (int) $a->size,
                'listed_at' => Values::read('ts', $a->listed_at),
                'page' => $page,
                'uploader' => $a->uploader,
                'uploader_name' => $a->uploader === null || ! array_key_exists($a->uploader, $names) ? null : (string) $names[$a->uploader],
                'copies' => $copies[$id] ?? [],
            ]);
        }

        return $rows;
    }
}
