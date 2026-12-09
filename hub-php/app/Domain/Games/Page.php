<?php

namespace App\Domain\Games;

use App\Data\DataException;
use App\Data\MirrorSources;
use App\Support\TextOrder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Everything one game's page shows, in one place a test can reach (#226).
 *
 * The page keeps to what its viewer may see, by {@see Viewer}. The cached
 * page is read as anybody, and the edit page as its signed in visitor.
 */
final class Page
{
    /** The columns of `game` the page reads. */
    private const COLUMNS = [
        'id', 'shortname', 'display_name', 'description', 'links', 'conquest_factions', 'owner_user_id', 'hidden_at', 'base_game',
        'logo_path', 'logo_hash', 'logo_staged_tier', 'banner_path', 'banner_hash', 'banner_staged_tier',
        'card_path', 'card_hash', 'card_staged_tier',
    ];

    /**
     * Null when the game is not there, the viewer may not see it, or a read
     * fails.
     *
     * The page is an array with the keys `shortname`, `display_name`,
     * `description`, `links`, `conquest_factions`, `faction_count`,
     * `unit_count`, `item_count`, `factions` (alphabetical, Random left out,
     * each `key, name, logo_path, tagline, description`), `release` (the version most recently
     * reported, or null), `owner_user_id`, `hidden_at`, the `logo_`, `banner_`
     * and `card_` columns (`_path`, `_hash`, `_staged_tier`), `downloads`,
     * `base_game`, `base` (a related game or null) and `mutators`.
     *
     * @return array<string, mixed>|null
     */
    public static function loadGamePage(string $shortname, ?Viewer $viewer = null): ?array
    {
        $viewer ??= Viewer::anyone();
        try {
            $held = $viewer->games(DB::table('game as g'))->where('g.shortname', $shortname)
                ->first(array_map(fn (string $column) => 'g.'.$column, self::COLUMNS));
            if ($held === null) {
                return null;
            }
            $held = (array) $held;
            $counts = Query::counts([$held])[$held['id']];
            $factions = TextOrder::orderBy(DB::table('game_faction')->where('game_id', $held['id']), 'name')
                ->get(['key', 'name', 'logo_path', 'tagline', 'description'])->map(fn ($row) => (array) $row)->all();
            $sources = DB::table('game_download_source')->where('game_id', $held['id'])->orderBy('sort_order')->orderBy('id')
                ->get(['kind', 'value', 'asset', 'filename'])->map(fn ($row) => (array) $row)->all();
            $release = $viewer->versions(DB::table('game_version as v')->join('game as g', 'g.id', '=', 'v.game_id'))
                ->where('v.game_id', $held['id'])->orderByRaw('v.last_seen_at is null desc')->orderByDesc('v.last_seen_at')
                ->value('v.version');
        } catch (QueryException) {
            return null;
        }

        $base = ($held['base_game'] ?? null) ? Mutators::loadBaseGame($held['base_game'], $viewer) : null;
        $mutators = Mutators::loadMutators($held['shortname'], $viewer);

        $factions = array_values(array_filter($factions, fn (array $faction) => ! Factions::isRandomFaction($faction)));
        $factions = self::withLiveLogos($held['shortname'], $factions);

        return [
            'id' => $held['id'],
            'shortname' => $held['shortname'],
            'display_name' => $held['display_name'],
            'description' => $held['description'],
            'links' => Catalog::parseGameLinks(self::json($held['links'])),
            'conquest_factions' => Catalog::parseConquestFactions(self::json($held['conquest_factions'])),
            'faction_count' => $counts['faction_count'],
            'unit_count' => $counts['unit_count'],
            'item_count' => $counts['item_count'],
            'factions' => $factions,
            'release' => $release,
            'owner_user_id' => $held['owner_user_id'],
            'hidden_at' => $held['hidden_at'],
            'logo_path' => $held['logo_path'],
            'logo_hash' => $held['logo_hash'],
            'logo_staged_tier' => $held['logo_staged_tier'],
            'banner_path' => $held['banner_path'],
            'banner_hash' => $held['banner_hash'],
            'banner_staged_tier' => $held['banner_staged_tier'],
            'card_path' => $held['card_path'],
            'card_hash' => $held['card_hash'],
            'card_staged_tier' => $held['card_staged_tier'],
            'downloads' => [...Download::readDownloads($sources), ...self::mirrorCopies($held['id'])],
            'base_game' => $held['base_game'],
            'base' => $base,
            'mutators' => $mutators,
        ];
    }

    private static function json(?string $stored): mixed
    {
        return $stored === null ? null : json_decode($stored, true);
    }

    /**
     * Each side's logo, read from the approved logo pictures, so the page
     * shows the newest approved logo whatever the stored `logo_path` says.
     *
     * @param  list<array<string, mixed>>  $factions
     * @return list<array<string, mixed>>
     */
    private static function withLiveLogos(string $shortname, array $factions): array
    {
        if ($factions === []) {
            return $factions;
        }
        try {
            $logos = DB::table('asset')
                ->where('game', $shortname)
                ->where('variant', 'logo')
                ->where('moderation', 'approved')
                ->where('tier', 'static')
                ->whereNotNull('faction_key')
                ->orderByRaw('updated_at is null desc')
                ->orderByDesc('updated_at')
                ->orderBy('id')
                ->get(['faction_key', 'path']);
        } catch (QueryException) {
            // The stored logos are the best left to show.
            return $factions;
        }
        $newest = [];
        foreach ($logos as $logo) {
            $newest[$logo->faction_key] ??= $logo->path;
        }

        return array_map(fn (array $faction) => ['logo_path' => $newest[$faction['key']] ?? null] + $faction, $factions);
    }

    /**
     * The game's uploads on the healthy hub mirrors, newest upload first.
     * Supabase's function knew only the newest upload. A failed read leaves
     * the page without them rather than without the page.
     *
     * @return list<array<string, mixed>>
     */
    private static function mirrorCopies(?string $gameId): array
    {
        if ($gameId === null) {
            return [];
        }
        try {
            $copies = MirrorSources::gameUploads($gameId);
        } catch (DataException|QueryException) {
            return [];
        }

        return is_array($copies) ? array_values(array_filter(
            $copies,
            fn ($copy) => is_array($copy) && ($copy['kind'] ?? null) === 'url' && is_string($copy['value'] ?? null) && is_string($copy['filename'] ?? null),
        )) : [];
    }

    /**
     * The download list split for the page, keyed by each entry's place in
     * `$downloads`, which the counted redirect needs. `current` holds the
     * owner's sources and the newest upload's copies. `older` holds each
     * older upload with its copies.
     *
     * @param  list<array<string, mixed>>  $downloads
     * @return array{current: array<int, array<string, mixed>>, older: list<array{version: string, filename: string, copies: array<int, array<string, mixed>>}>}
     */
    public static function byUpload(array $downloads): array
    {
        $current = [];
        $older = [];
        $newest = null;
        foreach ($downloads as $i => $download) {
            $archive = $download['archive'] ?? null;
            $newest ??= $archive;
            if ($archive === null || $archive === $newest) {
                $current[$i] = $download;

                continue;
            }
            $older[$archive] ??= ['version' => (string) ($download['version'] ?? ''), 'filename' => (string) $download['filename'], 'copies' => []];
            $older[$archive]['copies'][$i] = $download;
        }

        return ['current' => $current, 'older' => array_values($older)];
    }
}
