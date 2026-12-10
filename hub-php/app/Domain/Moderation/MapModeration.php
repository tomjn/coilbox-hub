<?php

namespace App\Domain\Moderation;

use App\Data\Client;
use App\Data\Values;
use App\Domain\Account\Capabilities;
use App\Domain\Maps\MapTags;
use App\Domain\Points\CommunityPoints;
use App\Support\TextOrder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The two things a person does to one map by hand, `lib/maps/moderation.ts`
 * (issue #193): read the disagreements clients reported about it, and put on
 * the tags no measurement produces.
 *
 * Only the hub's own code reads `map_source_conflict`, behind the moderation
 * routes. The catalog is public. A write to a map takes the visitor's session
 * and refuses one that may not moderate (#1010). Nothing here acts on several
 * maps at once: clearing a map without reading its reports is the mistake
 * worth making impossible.
 */
final class MapModeration
{
    /** A ceiling on one queue, and on the second read for the maps it names. */
    public const CONFLICT_PAGE_SIZE = 200;

    /** Bounds on a free text field, not a view about what a tag should be. */
    public const CURATED_TAG_LIMIT = 20;

    public const CURATED_TAG_MAX_LENGTH = 64;

    /** How many maps a search offers. This reaches one map, it is not a listing. */
    public const SEARCH_LIMIT = 20;

    /** What the map feature control says, `lib/maps/featured.ts` (#394). */
    public const FEATURED_MESSAGES = [
        'featured' => 'Map featured.',
        'unfeatured' => 'Map no longer featured.',
        'signedOut' => 'You are signed out. Sign in, then try again.',
        'notAllowed' => 'Only a moderator can feature a map.',
        'notFound' => 'No map with that id.',
        'notSaved' => 'That could not be saved. Try again in a few minutes.',
        'notSent' => 'The form did not reach the hub. Reload the page and try again.',
    ];

    /**
     * Reports grouped under their maps, the most reported first, because one
     * map collecting reports from account after account is the case worth
     * reading. A report about a map the second read did not return was cleared
     * in between, so it is dropped.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  list<array{id: string, map_name: string, slug: string}>  $maps
     * @return list<array{id: string, mapName: string, slug: string, reports: list<array<string, mixed>>}>
     */
    public static function groupConflicts(array $rows, array $maps): array
    {
        $named = array_column($maps, null, 'id');
        $grouped = [];
        foreach ($rows as $row) {
            $map = $named[$row['map_id']] ?? null;
            if ($map === null) {
                continue;
            }
            $grouped[$map['id']] ??= ['id' => $map['id'], 'mapName' => $map['map_name'], 'slug' => $map['slug'], 'reports' => []];
            $grouped[$map['id']]['reports'][] = [
                'id' => $row['id'],
                'sourceArchive' => $row['source_archive'],
                'heldSourceHash' => $row['held_source_hash'],
                'reportedSourceHash' => $row['reported_source_hash'],
                'reportedBy' => $row['reported_by'],
                'at' => $row['at'],
            ];
        }
        $grouped = array_values($grouped);
        // Stable, so maps with as many reports keep the order of their newest report.
        usort($grouped, fn ($a, $b) => count($b['reports']) <=> count($a['reports']));

        return $grouped;
    }

    /**
     * Every map two clients disagreed about. Two reads rather than an embed,
     * so a stale schema cache cannot turn the queue into an error.
     *
     * @return list<array<string, mixed>>
     */
    public static function conflicts(int $limit = self::CONFLICT_PAGE_SIZE): array
    {
        try {
            $rows = self::conflictRows($limit);
        } catch (QueryException) {
            return [];
        }
        if ($rows === []) {
            return [];
        }
        try {
            $maps = DB::table('map')->whereIn('id', array_values(array_unique(array_column($rows, 'map_id'))))->get(['id', 'map_name', 'slug'])
                ->map(fn (object $row) => ['id' => (string) $row->id, 'map_name' => (string) $row->map_name, 'slug' => (string) $row->slug])->all();
        } catch (QueryException) {
            $maps = [];
        }

        return self::groupConflicts($rows, $maps);
    }

    /**
     * The newest reports of a disagreement, newest first.
     *
     * @return list<array{id: int, map_id: string, source_archive: string, held_source_hash: string, reported_source_hash: string, reported_by: string|null, at: string}>
     *
     * @throws QueryException
     */
    public static function conflictRows(int $limit): array
    {
        return DB::table('map_source_conflict')->orderByDesc('at')->orderBy('id')->limit($limit)
            ->get(['id', 'map_id', 'source_archive', 'held_source_hash', 'reported_source_hash', 'reported_by', 'at'])
            ->map(fn (object $row) => [
                'id' => (int) $row->id,
                'map_id' => (string) $row->map_id,
                'source_archive' => (string) $row->source_archive,
                'held_source_hash' => (string) $row->held_source_hash,
                'reported_source_hash' => (string) $row->reported_source_hash,
                'reported_by' => $row->reported_by === null ? null : (string) $row->reported_by,
                'at' => Values::timestamp((string) $row->at),
            ])->all();
    }

    /**
     * Forget everything held about one map, so the next client to submit it
     * starts it afresh. It refuses a map nobody has disagreed about, so this
     * is not a way to delete a map. Only the admin client may, as only the
     * secret key could call `clear_map_facts` before #994.
     */
    public static function clearFacts(Client $admin, string $mapId): bool
    {
        if ($admin->role() !== 'service_role') {
            return false;
        }
        try {
            return DB::transaction(function () use ($mapId) {
                if (! DB::table('map_source_conflict')->where('map_id', $mapId)->lockForUpdate()->exists()) {
                    return false;
                }
                DB::table('map_source_conflict')->where('map_id', $mapId)->delete();
                DB::table('map')->where('id', $mapId)->delete();
                CommunityPoints::revoke(CommunityPoints::MAP, $mapId);

                return true;
            });
        } catch (QueryException $e) {
            report($e);

            return false;
        }
    }

    /**
     * The tags a submitted field means: comma separated, lower cased because
     * every tag filter is, duplicates dropped, the moderator's order kept. A
     * tag longer than a phrase is a paste gone wrong.
     *
     * @return list<string>
     */
    public static function parseCuratedTags(string $value): array
    {
        $seen = [];
        foreach (explode(',', $value) as $part) {
            $tag = mb_strtolower(trim($part));
            if ($tag === '' || mb_strlen($tag) > self::CURATED_TAG_MAX_LENGTH) {
                continue;
            }
            $seen[$tag] = true;
            if (count($seen) === self::CURATED_TAG_LIMIT) {
                break;
            }
        }

        return array_map('strval', array_keys($seen));
    }

    /** @param list<string> $tags */
    public static function curatedTagsField(array $tags): string
    {
        return implode(', ', $tags);
    }

    /**
     * Only true when a map row took the tags, so a map that has gone is not
     * reported as saved. False when the session may not moderate.
     *
     * @param  list<string>  $tags
     */
    public static function setCuratedTags(?Client $session, string $mapId, array $tags): bool
    {
        if (! Capabilities::isModerator($session)) {
            return false;
        }
        try {
            return self::changeMap($mapId, ['curated_tags' => Values::json($tags)]) === 'changed';
        } catch (QueryException $e) {
            report($e);

            return false;
        }
    }

    /**
     * Put a map at the top of the catalog, or take it back down (#394).
     * `notAllowed`, `notFound` or `changed`.
     *
     * @throws QueryException
     */
    public static function setFeatured(?Client $session, string $mapId, bool $featured, string $userId): string
    {
        if (! Capabilities::isModerator($session)) {
            return 'notAllowed';
        }

        return self::changeMap($mapId, GameDecisions::stored(GameDecisions::who('featured', $featured, $userId)));
    }

    /**
     * One map's columns changed, with `updated_at` moved as Postgres's
     * trigger did. `notFound` or `changed`.
     *
     * @param  array<string, mixed>  $values  as stored
     */
    private static function changeMap(string $mapId, array $values): string
    {
        return DB::transaction(function () use ($mapId, $values) {
            // MariaDB counts an update that changes nothing as no row, so ask first.
            if (! DB::table('map')->where('id', $mapId)->lockForUpdate()->exists()) {
                return 'notFound';
            }
            DB::table('map')->where('id', $mapId)->update([...$values, 'updated_at' => Values::now()]);

            return 'changed';
        });
    }

    /**
     * One map as its moderation view shows it, or null. The derived tags are
     * the map's tags minus the curated ones.
     *
     * @return array{id: string, mapName: string, slug: string, displayName: string|null, curatedTags: list<string>, derivedTags: list<string>, featuredAt: string|null}|null
     */
    public static function moderatedMap(string $slug): ?array
    {
        try {
            $map = DB::table('map')->where('slug', $slug)->first(array_values(array_unique(['id', 'map_name', 'slug', 'display_name', 'featured_at', ...MapTags::COLUMNS])));
        } catch (QueryException) {
            return null;
        }
        if ($map === null) {
            return null;
        }
        $curated = Values::read('json', $map->curated_tags) ?? [];

        return [
            'id' => (string) $map->id,
            'mapName' => (string) $map->map_name,
            'slug' => (string) $map->slug,
            'displayName' => $map->display_name === null ? null : (string) $map->display_name,
            'curatedTags' => $curated,
            'derivedTags' => array_values(array_filter(MapTags::of($map), fn ($tag) => ! in_array($tag, $curated, true))),
            'featuredAt' => Values::read('ts', $map->featured_at),
        ];
    }

    /** An `ilike` pattern matching the text anywhere, with `\`, `%` and `_` taken literally. */
    public static function containsPattern(string $text): string
    {
        return '%'.preg_replace('/[\\\\%_]/', '\\\\$0', $text).'%';
    }

    /**
     * Maps whose canonical name contains what was typed. A contains match, not
     * ranked search, because the reader knows which map they want.
     *
     * @return list<array{mapName: string, slug: string}>
     */
    public static function search(string $term): array
    {
        $wanted = trim($term);
        if ($wanted === '') {
            return [];
        }
        // A backslash escapes `%` and `_`, as it does in MariaDB. SQLite has no escape character unless told.
        $escape = DB::connection()->getDriverName() === 'sqlite' ? " escape '\\'" : '';
        try {
            $rows = TextOrder::orderBy(DB::table('map')->whereRaw('lower(map_name) like lower(?)'.$escape, [self::containsPattern($wanted)]), 'map_name')
                ->limit(self::SEARCH_LIMIT)->get(['map_name', 'slug']);
        } catch (QueryException) {
            return [];
        }

        return $rows->map(fn (object $row) => ['mapName' => (string) $row->map_name, 'slug' => (string) $row->slug])->all();
    }

    /**
     * The featured maps, most recently featured first, for the moderation page.
     *
     * @return list<array{id: string, slug: string, map_name: string, display_name: string|null, featured_at: string}>
     */
    public static function featured(): array
    {
        try {
            $rows = DB::table('map')->whereNotNull('featured_at')->orderByDesc('featured_at')->orderBy('id')
                ->get(['id', 'slug', 'map_name', 'display_name', 'featured_at']);
        } catch (QueryException) {
            return [];
        }

        return $rows->map(fn (object $row) => [
            'id' => (string) $row->id,
            'slug' => (string) $row->slug,
            'map_name' => (string) $row->map_name,
            'display_name' => $row->display_name === null ? null : (string) $row->display_name,
            'featured_at' => Values::timestamp((string) $row->featured_at),
        ])->all();
    }
}
