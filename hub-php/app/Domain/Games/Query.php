<?php

namespace App\Domain\Games;

use App\Domain\Mirrors\Sources;
use App\Support\HubCache;
use App\Support\TextOrder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The games listing's read. No pagination, because a
 * catalog of games is a shelf rather than a warehouse. The games, their
 * counts and their downloads are each read once for every game (#990), so the
 * number of queries stays the same as games are added.
 */
final class Query
{
    /** What a card shows, plus the links `GET /api/v1/games` carries. */
    public const GAME_SUMMARY_COLUMNS = 'shortname,display_name,description,logo_path,logo_hash,logo_staged_tier,featured_at,downloads,card_path,card_hash,card_staged_tier,banner_path,banner_hash,banner_staged_tier,faction_count,unit_count,item_count,base_game,links';

    /** The columns of `game` a summary reads as they are stored. */
    private const STORED = ['shortname', 'display_name', 'description', 'logo_path', 'logo_hash', 'logo_staged_tier', 'featured_at', 'card_path', 'card_hash', 'card_staged_tier', 'banner_path', 'banner_hash', 'banner_staged_tier', 'base_game'];

    /**
     * Featured first, then alphabetical by the title a reader scans, then by
     * shortname, which is unique, so the order never shuffles between requests.
     */
    public static function compareGames(array $left, array $right): int
    {
        $leftFeatured = ($left['featured_at'] ?? null) !== null;
        $rightFeatured = ($right['featured_at'] ?? null) !== null;
        if ($leftFeatured !== $rightFeatured) {
            return $leftFeatured ? -1 : 1;
        }
        $byTitle = Js::localeCompare(Labels::gameTitle($left), Labels::gameTitle($right));
        if ($byTitle !== 0) {
            return $byTitle;
        }

        return Js::localeCompare($left['shortname'], $right['shortname']);
    }

    /**
     * Every game that is not a mutator. A mutator is reached from its base
     * game's page and from the API, which keeps returning it.
     *
     * @param  list<array>  $games
     * @return list<array>
     */
    public static function withoutMutators(array $games): array
    {
        return array_values(array_filter($games, fn (array $game) => ($game['base_game'] ?? null) === null));
    }

    /**
     * Every game the viewer may see, keyed as {@see GAME_SUMMARY_COLUMNS}, in
     * the listing's order.
     *
     * @return array{games: list<array>, error: string|null}
     */
    public static function fetchGames(?Viewer $viewer = null): array
    {
        try {
            $games = ($viewer ?? Viewer::anyone())->games(DB::table('game as g'))
                ->get(['g.id', 'g.links', ...array_map(fn (string $column) => 'g.'.$column, self::STORED)])
                ->map(fn ($row) => (array) $row)->all();
            $counts = self::counts($games);
            $downloads = self::downloads(array_column($games, 'id'));
        } catch (QueryException $e) {
            HubCache::doNotKeep();

            return ['games' => [], 'error' => $e->getMessage()];
        }

        $rows = [];
        foreach ($games as $game) {
            $row = [];
            foreach (explode(',', self::GAME_SUMMARY_COLUMNS) as $column) {
                $row[$column] = match ($column) {
                    'links' => $game['links'] === null ? null : json_decode((string) $game['links'], true),
                    'downloads' => $downloads[$game['id']],
                    'faction_count', 'unit_count', 'item_count' => $counts[$game['id']][$column],
                    default => $game[$column],
                };
            }
            $rows[] = $row;
        }
        usort($rows, self::compareGames(...));

        return ['games' => $rows, 'error' => null];
    }

    /**
     * Each game's sides, live units and published gallery items, by game id,
     * in three queries whatever the number of games. Random is a slot in the
     * lobby, not a side.
     *
     * @param  list<array{id: string, shortname: string}>  $games
     * @return array<string, array{faction_count: int, unit_count: int, item_count: int}>
     */
    public static function counts(array $games): array
    {
        $ids = array_column($games, 'id');
        $factions = $units = $items = [];
        if ($ids !== []) {
            $factions = DB::table('game_faction')->whereIn('game_id', $ids)
                ->whereRaw('lower(trim('.self::wrap('key').")) <> 'random'")
                ->whereRaw('lower(trim('.self::wrap('name').")) <> 'random'")
                ->groupBy('game_id')->selectRaw('game_id, count(*) as n')->pluck('n', 'game_id')->all();
            $units = DB::table('game_unit')->whereIn('game_id', $ids)->whereNull('removed_at')
                ->groupBy('game_id')->selectRaw('game_id, count(*) as n')->pluck('n', 'game_id')->all();
            $items = DB::table('item')->whereIn('game_key', array_values(array_unique(array_column($games, 'shortname'))))
                ->whereNull('deleted_at')->groupBy('game_key')->selectRaw('game_key, count(*) as n')->pluck('n', 'game_key')->all();
        }
        $out = [];
        foreach ($games as $game) {
            $out[$game['id']] = [
                'faction_count' => (int) ($factions[$game['id']] ?? 0),
                'unit_count' => (int) ($units[$game['id']] ?? 0),
                'item_count' => (int) ($items[$game['shortname']] ?? 0),
            ];
        }

        return $out;
    }

    /**
     * Each game's downloads: the owner's sources, best first, then the hub
     * mirrors' copies of its newest upload.
     *
     * @param  list<string>  $ids
     * @return array<string, list<array<string, mixed>>>
     */
    private static function downloads(array $ids): array
    {
        $out = array_fill_keys($ids, []);
        if ($ids === []) {
            return $out;
        }
        $rows = DB::table('game_download_source')->whereIn('game_id', $ids)->orderBy('sort_order')->orderBy('id')->get();
        foreach ($rows as $row) {
            $out[$row->game_id][] = array_filter(
                ['kind' => $row->kind, 'asset' => $row->asset, 'value' => $row->value, 'filename' => $row->filename],
                fn ($value) => $value !== null,
            );
        }
        foreach (Sources::games($ids) as $id => $copies) {
            $out[$id] = [...$out[$id], ...(is_array($copies) ? $copies : [])];
        }

        return $out;
    }

    /**
     * Every release each game has facts for, newest report first, keyed on the
     * lowercased shortname. Coilbox reads it to tell whether the hub holds the
     * release a player has installed. Null on a failed read, so the caller can
     * leave the field off rather than claim a game has no releases.
     *
     * @return array<string, list<string>>|null
     */
    public static function fetchReleases(?Viewer $viewer = null): ?array
    {
        try {
            $query = ($viewer ?? Viewer::anyone())->versions(DB::table('game_version as v')->join('game as g', 'g.id', '=', 'v.game_id'))
                ->orderByRaw('v.last_seen_at is null desc')->orderByDesc('v.last_seen_at');
            $rows = TextOrder::orderBy($query, 'v.version')->get(['v.version', 'g.shortname']);
        } catch (QueryException) {
            return null;
        }
        $releases = [];
        foreach ($rows as $row) {
            $releases[strtolower($row->shortname)][] = $row->version;
        }

        return $releases;
    }

    private static function wrap(string $column): string
    {
        return DB::connection()->getQueryGrammar()->wrap($column);
    }
}
