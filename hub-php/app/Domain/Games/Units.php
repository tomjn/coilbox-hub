<?php

namespace App\Domain\Games;

use App\Data\Client;
use App\Domain\Assets\Asset;
use App\Domain\Assets\AssetResolver;
use App\Support\TextOrder;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The encyclopedia's reads, as `lib/games/units.ts` (#227): a grid of a game's
 * units, one unit's page, and the two versions a compare view puts side by side.
 *
 * Everything here reads what anybody may see, by {@see Viewer::anyone()}: no
 * unit of a hidden game and no revision of a hidden release. The pages are
 * cached for everybody alike.
 *
 * Maps keyed by a lower cased def are plain arrays. PHP turns a numeric string
 * key into an integer, so read them with `isset` or `[$key]`, and cast keys back
 * to strings if iterating.
 */
final class Units
{
    public const UNIT_PAGE_SIZE = 48;

    /** `Number.MAX_SAFE_INTEGER`. */
    private const MAX_SAFE_INTEGER = 9007199254740991;

    /**
     * The grid's own shape of the query string, parsed and bounded. Values may
     * be strings or lists of them, as a query string arrives.
     *
     * Returns `['q' => ?string, 'retired' => bool, 'faction' => ?string, 'page' => int]`.
     *
     * @param  array<string, string|list<string>|null>  $params
     * @return array{q: ?string, retired: bool, faction: ?string, page: int}
     */
    public static function parseUnitGridFilters(array $params): array
    {
        $first = function (mixed $value): ?string {
            if (is_array($value)) {
                $value = $value[0] ?? null;
            }

            return $value === null ? null : (string) $value;
        };

        $q = $first($params['q'] ?? null);
        $q = $q === null ? '' : Js::trim($q);
        $faction = $first($params['faction'] ?? null);
        $faction = $faction === null ? '' : Js::trim($faction);

        $page = self::jsNumber($first($params['page'] ?? null));
        $valid = is_finite($page) && floor($page) === $page && abs($page) <= self::MAX_SAFE_INTEGER
            && $page > 1 && $page <= self::maxPage(self::UNIT_PAGE_SIZE);

        return [
            'q' => $q === '' ? null : $q,
            'retired' => $first($params['retired'] ?? null) === '1',
            'faction' => $faction === '' ? null : $faction,
            'page' => $valid ? (int) $page : 1,
        ];
    }

    /**
     * One page of a game's units. `$exclude` is the units nothing builds and no
     * start unit heads (#280), plus the morph levels that are not a base, kept
     * off the shelf.
     *
     * Returns `['units' => list of ['unit_name', 'full_name', 'faction_key', 'removed_at'],
     * 'count' => int, 'error' => ?string]`.
     *
     * @param  array{q: ?string, retired: bool, faction: ?string, page: int}  $filters
     * @param  list<string>  $exclude
     * @return array{units: list<array<string, mixed>>, count: int, error: ?string}
     */
    public static function loadUnitGrid(string $shortname, array $filters, array $exclude = []): array
    {
        // A game with no sides lists unassigned units despite exclusions.
        $excluding = $exclude !== [] && self::gameFactions($shortname) !== [];

        try {
            $query = self::query($shortname);
            if (! $filters['retired']) {
                $query->whereNull('u.removed_at');
            }
            if ($filters['faction'] !== null) {
                $query->where('u.faction_key', $filters['faction']);
            }
            if ($filters['q'] !== null) {
                // Either name is a name. A visitor who typed "commander" is
                // looking for armcom, whose def key does not say Commander.
                // `%` and `_` match as they did in the old `ilike` filter, and
                // `*` is `%`.
                $pattern = '%'.str_replace('*', '%', $filters['q']).'%';
                $like = 'lower(%s) like lower(?)'.(DB::connection()->getDriverName() === 'sqlite' ? " escape '\\'" : '');
                $query->where(fn (Builder $named) => $named->whereRaw(sprintf($like, 'u.unit_name'), [$pattern])
                    ->orWhereRaw(sprintf($like, 'u.full_name'), [$pattern]));
            }
            if ($excluding) {
                $query->whereNotIn('u.unit_name', $exclude);
            }
            $count = (clone $query)->count();
            $rows = self::byName($query)
                ->offset(($filters['page'] - 1) * self::UNIT_PAGE_SIZE)
                ->limit(self::UNIT_PAGE_SIZE)
                ->get(['u.unit_name', 'u.full_name', 'u.faction_key', 'u.removed_at']);
        } catch (QueryException $e) {
            return ['units' => [], 'count' => 0, 'error' => $e->getMessage()];
        }

        return [
            'units' => $rows->map(fn (object $row) => Stored::row($row, times: ['removed_at']) + ['game' => ['shortname' => $shortname]])->all(),
            'count' => $count,
            'error' => null,
        ];
    }

    /**
     * The units a player can never reach (#280): nothing builds them and no
     * start unit heads them. A mention counts only from a living row. Empty on
     * any read that fails rather than taking the grid down.
     *
     * A game where no unit reports a build option at all has no build tree to be
     * unreachable in, so there is no answer for it and the whole shelf stands.
     *
     * @return list<string>
     */
    public static function unbuildableUnits(string $shortname): array
    {
        try {
            $rows = self::byName(self::query($shortname)->whereNull('u.removed_at'))
                ->get(['u.unit_name', 'u.build_options'])->map(fn (object $row) => Stored::row($row, ['build_options']))->all();
            $startUnits = self::startUnits($shortname);
        } catch (QueryException) {
            return [];
        }
        if ($startUnits === null) {
            return [];
        }

        $starts = [];
        foreach ($startUnits as $name) {
            $starts[Js::lower((string) $name)] = true;
        }
        $referenced = [];
        foreach ($rows as $row) {
            foreach ($row['build_options'] ?? [] as $option) {
                $key = is_string($option) ? Js::lower($option) : '';
                if ($key !== '') {
                    $referenced[$key] = true;
                }
            }
        }
        if ($referenced === []) {
            return [];
        }

        $ghosts = [];
        foreach ($rows as $row) {
            $key = Js::lower($row['unit_name']);
            if (! isset($referenced[$key]) && ! isset($starts[$key])) {
                $ghosts[] = $row['unit_name'];
            }
        }

        return Js::sortCodeUnits($ghosts);
    }

    /**
     * Whether this game has ever retired a unit. True on a failed read, so a
     * toggle the reader may need stays where it is.
     */
    public static function hasRetiredUnits(string $shortname): bool
    {
        try {
            return self::query($shortname)->whereNotNull('u.removed_at')->exists();
        } catch (QueryException) {
            return true;
        }
    }

    /**
     * The levels of a morph chain that are not its base (#295), as stored, so
     * they can ride the grid's exclusion list. Live units only: a retired level
     * neither heads a group nor drags its live levels off the shelf. Empty on a
     * failed read.
     *
     * @return list<string>
     */
    public static function morphedAwayUnits(string $shortname): array
    {
        $rows = self::morphRows($shortname);
        if ($rows === null) {
            return [];
        }

        $names = [];
        foreach (Morph::morphGroups($rows) as $group) {
            foreach ($group['stages'] as $stage) {
                if ($stage['name'] !== $group['base']) {
                    $names[] = $stage['unit_name'];
                }
            }
        }

        return Js::sortCodeUnits($names);
    }

    /**
     * The stages of one unit's life (#295), grouped over every unit the game
     * holds, retired ones included.
     *
     * Returns `['stages' => list, 'stage_stats' => list]`, both empty when the
     * unit turns into nothing and nothing turns into it. A stage is
     * `['unit_name', 'label', 'current', 'from', 'conditions', 'unlocks' => list
     * of ['name', 'label'], 'stats', 'found', 'removed_at']`. A stage stat row
     * is `['key', 'label', 'values' => list of string, 'changed']`.
     *
     * The chain and the unlocked units' names come from `$units`, every unit
     * of the game as {@see unitCatalog()} reads it, and from `$release`, that
     * release's revisions as {@see releaseCatalog()} reads them. Only the
     * stages' own facts are read here, in one request. Empty when either list
     * is missing.
     *
     * @param  list<array<string, mixed>>|null  $units
     * @param  list<array<string, mixed>>|null  $release
     * @return array{stages: list<array<string, mixed>>, stage_stats: list<array<string, mixed>>}
     */
    public static function loadUnitStages(string $shortname, string $unitName, ?string $version, ?array $units, ?array $release = null): array
    {
        $none = ['stages' => [], 'stage_stats' => []];
        $version = self::present($version) ? $version : null;

        $rows = $units === null ? null : self::catalogMorphRows($units, $version !== null ? $release : null, $version !== null);
        if ($rows === null) {
            return $none;
        }

        $key = Js::lower($unitName);
        $group = null;
        foreach (Morph::morphGroups($rows) as $candidate) {
            foreach ($candidate['stages'] as $stage) {
                if ($stage['name'] === $key) {
                    $group = $candidate;
                    break 2;
                }
            }
        }
        if ($group === null) {
            return $none;
        }

        $names = array_map(fn (array $stage) => $stage['unit_name'], $group['stages']);
        try {
            $held = self::query($shortname)->whereIn('u.unit_name', $names)
                ->get(['u.unit_name', 'u.full_name', 'u.build_options', 'u.stats', 'u.removed_at']);
            $revisions = $version === null ? collect() : self::joinRevisions(self::query($shortname)->whereIn('u.unit_name', $names))
                ->where('r.version', $version)->get(['u.unit_name', 'r.full_name', 'r.build_options', 'r.stats']);
        } catch (QueryException) {
            return $none;
        }

        // Each stage's facts, with its revision at the release beside them
        // when the page shows one.
        $atRelease = [];
        foreach ($revisions as $revision) {
            $atRelease[$revision->unit_name] = Stored::row($revision, ['build_options', 'stats']);
        }
        $facts = [];
        foreach ($held as $row) {
            $facts[Js::lower($row->unit_name)] = Stored::row($row, ['build_options', 'stats'], ['removed_at'])
                + ['revision' => $atRelease[$row->unit_name] ?? null];
        }

        // What one stage builds, lowercased and deduplicated, from whichever
        // record the page is showing.
        $optionsOf = function (array $stage) use ($facts, $version): array {
            $row = $facts[$stage['name']] ?? null;
            $reported = $version !== null
                ? ($row['revision']['build_options'] ?? null)
                : ($row['build_options'] ?? null);
            $options = [];
            foreach ($reported ?? [] as $option) {
                $lower = is_string($option) ? Js::lower($option) : '';
                if ($lower !== '') {
                    $options[$lower] = true;
                }
            }

            return array_map('strval', array_keys($options));
        };

        // Every name any stage builds, labelled as the catalog names it today.
        // The options are lower cased, so a unit stored with capitals is not
        // matched, as an `in` filter on them would not match it. A build option
        // nobody holds keeps its own key, as the page's Builds list does.
        $all = [];
        foreach ($group['stages'] as $stage) {
            foreach ($optionsOf($stage) as $option) {
                $all[$option] = true;
            }
        }
        $labels = [];
        foreach ($units as $unit) {
            if (isset($all[$unit['unit_name']])) {
                $labels[Js::lower($unit['unit_name'])] = $unit['full_name'] ?? $unit['unit_name'];
            }
        }

        $unlocksOf = function (array $stage, ?array $previous) use ($optionsOf, $labels): array {
            if ($previous === null) {
                return [];
            }
            $before = array_flip($optionsOf($previous));
            $new = array_values(array_filter($optionsOf($stage), fn (string $option) => ! isset($before[$option])));

            return array_map(
                fn (string $option) => ['name' => $option, 'label' => $labels[$option] ?? $option],
                Js::sortCodeUnits($new),
            );
        };

        $stages = [];
        foreach ($group['stages'] as $stage) {
            $row = $facts[$stage['name']] ?? null;
            $revision = $version !== null ? ($row['revision'] ?? null) : null;
            $found = $version !== null ? $revision !== null : $row !== null;
            // A stage nothing leads to unlocks nothing, rather than claiming its
            // whole build list is new.
            $previous = null;
            if ($stage['from'] !== null) {
                foreach ($group['stages'] as $candidate) {
                    if ($candidate['name'] === $stage['from']) {
                        $previous = $candidate;
                        break;
                    }
                }
            }

            $stages[] = [
                'unit_name' => $stage['unit_name'],
                // A release that named nothing falls back to the def key, not
                // to today's name.
                'label' => ($version !== null ? ($revision['full_name'] ?? null) : ($row['full_name'] ?? null)) ?? $stage['unit_name'],
                'current' => $stage['name'] === $key,
                'from' => $stage['from'] !== null ? ($facts[$stage['from']]['unit_name'] ?? $stage['from']) : null,
                'conditions' => $stage['conditions'],
                'unlocks' => $unlocksOf($stage, $previous),
                'stats' => ($version !== null ? ($revision['stats'] ?? null) : ($row['stats'] ?? null)) ?? [],
                'found' => $found,
                'removed_at' => $row['removed_at'] ?? null,
            ];
        }

        // The union of every stage's stat keys, in reading order, so a stat one
        // level introduces is on the table with the lower levels reading as not
        // recorded.
        $ordered = [];
        foreach ($stages as $stage) {
            foreach (Stats::statRows($stage['stats']) as $row) {
                $ordered[$row['key']] = true;
            }
        }
        $stageStats = [];
        foreach (array_map('strval', array_keys($ordered)) as $statKey) {
            // A stat whose value is a list of records draws as its own table
            // (#261) on the stage's page, not as JSON in a narrow column here.
            foreach ($stages as $stage) {
                if (Stats::tabularStatRows($stage['stats'][$statKey] ?? null) !== null) {
                    continue 2;
                }
            }
            $values = array_map(fn (array $stage) => Stats::formatStatValue($stage['stats'][$statKey] ?? null), $stages);
            $stageStats[] = [
                'key' => $statKey,
                'label' => Stats::statLabel($statKey),
                'values' => $values,
                'changed' => count(array_unique($values)) > 1,
            ];
        }

        return ['stages' => $stages, 'stage_stats' => $stageStats];
    }

    /**
     * Every side a game has, as `['key', 'name']`, in the order the game first
     * reported them. Postgres gave them in whatever order its storage held,
     * which MariaDB cannot copy, so the order is now stated. The Random side
     * is left out. A failed read gives an empty list.
     *
     * @return list<array{key: string, name: string}>
     */
    public static function gameFactions(string $shortname): array
    {
        try {
            $rows = Viewer::anyone()->games(DB::table('game_faction as f')->join('game as g', 'g.id', '=', 'f.game_id'))
                ->where('g.shortname', $shortname)
                ->orderBy('f.id')
                ->get(['f.key', 'f.name'])->map(fn (object $row) => (array) $row);
        } catch (QueryException) {
            return [];
        }

        $factions = [];
        foreach ($rows as $row) {
            if (! Factions::isRandomFaction($row)) {
                $factions[] = ['key' => $row['key'], 'name' => $row['name']];
            }
        }

        return $factions;
    }

    /**
     * Every unit of a game the catalog holds, keyed on the lower cased def, each
     * as `['name' => as stored, 'label' => full name or name]`. Keying lower
     * cased makes a blueprint's roster join case insensitive by construction.
     * Null when the read fails, so the cache does not keep a short list.
     *
     * @return array<string, array{name: string, label: string}>|null
     */
    public static function unitNameLabels(string $shortname): ?array
    {
        $rows = self::rows(fn () => self::byName(self::query($shortname))->get(['u.unit_name', 'u.full_name']));
        if ($rows === null) {
            return null;
        }
        $names = [];
        foreach ($rows as $row) {
            $names[Js::lower($row['unit_name'])] = [
                'name' => $row['unit_name'],
                'label' => $row['full_name'] ?? $row['unit_name'],
            ];
        }

        return $names;
    }

    /**
     * What every unit of a game does, keyed on the lower cased def, for colouring
     * a blueprint's buildings. The value is `builder`, `weapon` or `energy`. A
     * unit with no role is absent.
     *
     * Reads only the stats the rule looks at and the first weapon, because every
     * unit carries a stats blob of up to 8,192 bytes and this reads them all.
     * Retired units are kept, as a layout made before a balance patch still
     * names them. Null when the read fails, so the cache does not keep a
     * game with no roles.
     *
     * @return array<string, string>|null
     */
    public static function unitRoles(string $shortname): ?array
    {
        $paths = [
            'builder' => '$.builder', 'weapon' => '$.weapons[0]', 'energyMake' => '$.energyMake',
            'windGenerator' => '$.windGenerator', 'tidalGenerator' => '$.tidalGenerator', 'energyUpkeep' => '$.energyUpkeep',
        ];
        $rows = self::rows(function () use ($shortname, $paths) {
            $query = self::byName(self::query($shortname))->select(['u.unit_name', 'u.build_options']);
            foreach ($paths as $name => $path) {
                $query->selectRaw(Stored::jsonAt('u.stats', $path).' as '.$name);
            }

            return $query->get();
        }, ['build_options', ...array_keys($paths)]);
        if ($rows === null) {
            return null;
        }
        $roles = [];
        foreach ($rows as $row) {
            $role = self::buildingRole($row);
            if ($role !== 'other') {
                $roles[Js::lower($row['unit_name'])] = $role;
            }
        }

        return $roles;
    }

    /**
     * Every unit of a game, retired ones included, with what it builds and
     * turns into, ordered by name. One list serves every unit page of the game,
     * so builders, build option labels and morph chains come from here rather
     * than a read per page. Each row is `['unit_name', 'full_name',
     * 'build_options', 'morph_targets', 'removed']`. Null on a failed read.
     *
     * @return list<array{unit_name: string, full_name: ?string, build_options: list<string>, morph_targets: mixed, removed: bool}>|null
     */
    public static function unitCatalog(string $shortname): ?array
    {
        $rows = self::rows(fn () => self::byName(self::query($shortname))
            ->get(['u.unit_name', 'u.full_name', 'u.build_options', 'u.morph_targets', 'u.removed_at']), ['build_options', 'morph_targets']);
        if ($rows === null) {
            return null;
        }

        return array_map(fn (array $row) => [
            'unit_name' => $row['unit_name'],
            'full_name' => $row['full_name'] ?? null,
            'build_options' => $row['build_options'] ?? [],
            'morph_targets' => $row['morph_targets'] ?? null,
            'removed' => ($row['removed_at'] ?? null) !== null,
        ], $rows);
    }

    /**
     * What one release said about every unit it has a record of, ordered by
     * name: `['unit_name', 'full_name', 'build_options', 'morph_targets']`
     * from each unit's revision. Shared by every unit page at that release.
     * Null on a failed read.
     *
     * @return list<array{unit_name: string, full_name: ?string, build_options: list<string>, morph_targets: mixed}>|null
     */
    public static function releaseCatalog(string $shortname, string $version): ?array
    {
        $rows = self::rows(fn () => self::byName(self::joinRevisions(self::query($shortname))->where('r.version', $version))
            ->get(['u.unit_name', 'r.full_name', 'r.build_options', 'r.morph_targets']), ['build_options', 'morph_targets']);
        if ($rows === null) {
            return null;
        }

        return array_map(fn (array $row) => [
            'unit_name' => $row['unit_name'],
            'full_name' => $row['full_name'] ?? null,
            'build_options' => $row['build_options'] ?? [],
            'morph_targets' => $row['morph_targets'] ?? null,
        ], $rows);
    }

    /**
     * Who builds this unit: the units holding it as a build option, as
     * `['name', 'label']` sorted by name.
     *
     * `$rows` is one release's list from {@see releaseCatalog()}, so an old
     * page's two directions agree, or today's from {@see unitCatalog()}. In
     * today's a retired builder does not count, since the build option a
     * retired unit holds is not a live path. A release's list marks nothing
     * retired, as the release has no say in that. Empty when the list is
     * missing.
     *
     * @param  list<array<string, mixed>>|null  $rows
     * @return list<array{name: string, label: string}>
     */
    public static function unitBuilders(string $unitName, ?array $rows): array
    {
        $builders = [];
        foreach ($rows ?? [] as $row) {
            if ($row['removed'] ?? false) {
                continue;
            }
            if (in_array($unitName, $row['build_options'] ?? [], true)) {
                // A release that named nothing falls back to the def key, not
                // to today's name.
                $builders[] = ['name' => $row['unit_name'], 'label' => $row['full_name'] ?? $row['unit_name']];
            }
        }
        usort($builders, fn (array $a, array $b) => Js::localeCompare($a['name'], $b['name']));

        return $builders;
    }

    /**
     * One unit's page: current facts, or what one release said. Null when the
     * unit is not held or a read fails.
     *
     * Returns `unit_name`, `full_name`, `faction_key`, `faction_name`,
     * `build_options`, `stats`, `snippet`, `source_version`, `shown_version`
     * (set only when a revision for the asked release exists), `removed_at`,
     * `versions` (every release, newest first), `builds` and `built_by` (each a
     * list of `['name', 'label']`), `stages` and `stage_stats` (as
     * {@see loadUnitStages()}).
     *
     * What the page shares with every other unit of its game is passed in, so
     * the caller can cache it once per game: `$units` from {@see unitCatalog()},
     * `$release` giving {@see releaseCatalog()} for a release and only called
     * when the page shows one, `$factions` from {@see gameFactions()} and
     * `$versions`, every release newest first. The page itself reads the
     * unit's row, and its stages' facts when it morphs.
     *
     * @param  list<array<string, mixed>>|null  $units
     * @param  Closure(string): (list<array<string, mixed>>|null)  $release
     * @param  list<array{key: string, name: string}>  $factions
     * @param  list<string>  $versions
     * @return array<string, mixed>|null
     */
    public static function loadUnitPage(string $shortname, string $unitName, ?string $version, ?array $units, Closure $release, array $factions, array $versions): ?array
    {
        // The revision is read on its own, because a release with no revision
        // for this unit still has to render with the current facts.
        $asked = self::present($version) ? $version : null;
        try {
            $row = self::query($shortname)->where('u.unit_name', $unitName)->first([
                'u.id', 'u.unit_name', 'u.full_name', 'u.faction_key', 'u.build_options', 'u.stats', 'u.snippet', 'u.source_version', 'u.removed_at',
            ]);
            $revision = $row === null || $asked === null ? null : self::joinRevisions(self::query($shortname)->where('u.id', $row->id))
                ->where('r.version', $asked)->first(['r.full_name', 'r.faction_key', 'r.build_options', 'r.stats']);
        } catch (QueryException) {
            return null;
        }
        if ($row === null) {
            return null;
        }
        $row = Stored::row($row, ['build_options', 'stats'], ['removed_at']);
        $revision = $revision === null ? null : Stored::row($revision, ['build_options', 'stats']);

        $factionNames = [];
        foreach ($factions as $faction) {
            $factionNames[$faction['key']] = $faction['name'];
        }

        // An older version means the revision, when one exists. When it does not
        // the page still renders with the current facts, because a unit that
        // exists today and not in some old release is an ordinary answer.
        $fullName = $revision !== null ? $revision['full_name'] : $row['full_name'];
        $factionKey = $revision !== null ? $revision['faction_key'] : $row['faction_key'];
        $buildOptions = $revision !== null ? $revision['build_options'] : $row['build_options'];
        $stats = $revision !== null ? $revision['stats'] : $row['stats'];

        // What it builds, labelled by whatever the catalog calls each entry. A
        // build option nobody holds is still listed under its own key.
        $options = Js::sortCodeUnits(array_values(array_unique($buildOptions ?? [])));
        $labels = [];
        foreach ($units ?? [] as $entry) {
            $labels[$entry['unit_name']] = $entry['full_name'] ?? $entry['unit_name'];
        }
        $builds = array_map(fn (string $name) => ['name' => $name, 'label' => $labels[$name] ?? $name], $options);

        $shown = $revision !== null ? $asked : null;
        $released = $shown !== null ? $release($shown) : null;
        $staged = self::loadUnitStages($shortname, $row['unit_name'], $shown, $units, $released);

        return [
            'unit_name' => $row['unit_name'],
            'full_name' => $fullName,
            'faction_key' => $factionKey,
            'faction_name' => $factionKey !== null && $factionKey !== '' ? ($factionNames[$factionKey] ?? null) : null,
            'build_options' => $buildOptions ?? [],
            'stats' => $stats ?? [],
            'snippet' => $row['snippet'],
            'source_version' => $row['source_version'],
            'shown_version' => $shown,
            'removed_at' => $row['removed_at'],
            'versions' => $versions,
            'builds' => $builds,
            'built_by' => self::unitBuilders($row['unit_name'], $shown !== null ? $released : $units),
            'stages' => $staged['stages'],
            'stage_stats' => $staged['stage_stats'],
        ];
    }

    /**
     * The buildpic for every unit in a page of the grid, keyed by unit name.
     * Each value is a resolved picture from {@see AssetResolver::resolveAsset()}.
     *
     * `$held` is what {@see AssetResolver::fetchGameUnitPictures()} holds for
     * the game. Without it the pictures are looked up here.
     *
     * @param  list<array{unit_name: string}>  $units
     * @param  array<string, array<string, mixed>>|null  $held
     * @return array<string, array<string, mixed>>
     */
    public static function unitBuildpics(Client $client, string $shortname, array $units, ?array $held = null): array
    {
        $identities = array_map(fn (array $unit) => AssetResolver::unit($shortname, $unit['unit_name']), $units);

        $held ??= AssetResolver::fetchHeldAssets($client, $identities);
        $pictures = [];
        foreach ($identities as $index => $identity) {
            $pictures[$units[$index]['unit_name']] = AssetResolver::resolveAsset($identity, $held, null);
        }

        return $pictures;
    }

    /**
     * Every angle of a unit, resolved through the picture ladder in one read
     * rather than one per angle. Every angle comes back, held or not, so the
     * caller sees the ladder's substitution (a missing angle resolves to the
     * buildpic) and drops what it cannot draw.
     *
     * Returns a list of `['angle' => string, 'asset' => resolved picture]`.
     *
     * @param  array<string, array<string, mixed>>|null  $held  as {@see unitBuildpics()}
     * @return list<array{angle: string, asset: array<string, mixed>}>
     */
    public static function unitRenders(Client $client, string $shortname, string $unitName, ?array $held = null): array
    {
        $angles = Asset::unitRenderAngles();
        $identities = array_map(
            fn (string $angle) => AssetResolver::unit($shortname, $unitName, Asset::unitRenderVariantPrefix().$angle),
            $angles,
        );
        $held ??= AssetResolver::fetchHeldAssets($client, $identities);

        $renders = [];
        foreach ($angles as $index => $angle) {
            $renders[] = ['angle' => $angle, 'asset' => AssetResolver::resolveAsset($identities[$index], $held, null)];
        }

        return $renders;
    }

    /**
     * The buildpic on its own terms, beside the render rather than under it
     * (#259). The render's own resolution substitutes a buildpic when no top
     * down render is stored, and this read lets a page show both at once when
     * the hub holds both.
     *
     * @param  array<string, array<string, mixed>>|null  $held  as {@see unitBuildpics()}
     * @return array<string, mixed>
     */
    public static function unitBuildpic(Client $client, string $shortname, string $unitName, ?array $held = null): array
    {
        $identity = AssetResolver::unit($shortname, $unitName);
        $held ??= AssetResolver::fetchHeldAssets($client, [$identity]);

        return AssetResolver::resolveAsset($identity, $held, null);
    }

    /**
     * What two releases said about one unit, side by side. Null on a failed read
     * or when the unit is not held.
     *
     * Returns `unit_name`, `left` and `right` (each `['version', 'found',
     * 'full_name', 'faction_key', 'build_options', 'stats']`, with `found` false
     * and empty facts when the hub holds no revision for that release) and
     * `rows` (as {@see Stats::compareStatRows()}).
     *
     * @return array<string, mixed>|null
     */
    public static function loadUnitComparison(string $shortname, string $unitName, string $leftVersion, string $rightVersion): ?array
    {
        try {
            $row = self::query($shortname)->where('u.unit_name', $unitName)->first(['u.id', 'u.unit_name']);
            $revisions = $row === null ? [] : self::joinRevisions(self::query($shortname)->where('u.id', $row->id))
                ->whereIn('r.version', [$leftVersion, $rightVersion])
                ->get(['r.version', 'r.full_name', 'r.faction_key', 'r.build_options', 'r.stats'])
                ->map(fn (object $revision) => Stored::row($revision, ['build_options', 'stats']))->all();
        } catch (QueryException) {
            return null;
        }
        if ($row === null) {
            return null;
        }

        $side = function (string $version) use ($revisions): array {
            foreach ($revisions as $revision) {
                if ($revision['version'] === $version) {
                    return [
                        'version' => $version,
                        'found' => true,
                        'full_name' => $revision['full_name'],
                        'faction_key' => $revision['faction_key'],
                        'build_options' => $revision['build_options'],
                        'stats' => $revision['stats'],
                    ];
                }
            }

            return [
                'version' => $version,
                'found' => false,
                'full_name' => null,
                'faction_key' => null,
                'build_options' => [],
                'stats' => [],
            ];
        };

        $left = $side($leftVersion);
        $right = $side($rightVersion);

        return [
            'unit_name' => $row->unit_name,
            'left' => $left,
            'right' => $right,
            // The union of both sides' keys, so a stat one release introduced is
            // still on the table and the other side reads as not recorded.
            'rows' => Stats::compareStatRows($left['stats'] ?? [], $right['stats'] ?? []),
        ];
    }

    /**
     * Every live unit of a game beside what it turns into.
     *
     * @return list<array{unit_name: string, morph_targets: mixed}>|null
     */
    private static function morphRows(string $shortname): ?array
    {
        $rows = self::rows(fn () => self::byName(self::query($shortname)->whereNull('u.removed_at'))
            ->get(['u.unit_name', 'u.morph_targets']), ['morph_targets']);
        if ($rows === null) {
            return null;
        }

        return array_map(fn (array $row) => [
            'unit_name' => $row['unit_name'],
            'morph_targets' => $row['morph_targets'] ?? null,
        ], $rows);
    }

    /**
     * Every unit of a game beside what it turns into, today or in one release,
     * from the cached lists. Null when the release's list is missing.
     *
     * @param  list<array<string, mixed>>  $units
     * @param  list<array<string, mixed>>|null  $release
     * @return list<array{unit_name: string, morph_targets: mixed}>|null
     */
    private static function catalogMorphRows(array $units, ?array $release, bool $atRelease): ?array
    {
        if (! $atRelease) {
            return array_map(fn (array $unit) => ['unit_name' => $unit['unit_name'], 'morph_targets' => $unit['morph_targets'] ?? null], $units);
        }
        if ($release === null) {
            return null;
        }

        $targets = [];
        foreach ($release as $revision) {
            $targets[$revision['unit_name']] = $revision['morph_targets'] ?? [];
        }

        // A release that reported nothing about a unit reported no edges for
        // it. Falling back to today's would draw a chain it never had.
        return array_map(fn (array $unit) => ['unit_name' => $unit['unit_name'], 'morph_targets' => $targets[$unit['unit_name']] ?? []], $units);
    }

    /** The widget's `M.category`, as `lib/blueprint/role.ts` reads it from the selected stats. */
    private static function buildingRole(array $row): string
    {
        $declared = fn (string $key): int|float => is_int($row[$key] ?? null) || is_float($row[$key] ?? null) ? $row[$key] : 0;

        $options = $row['build_options'] ?? [];
        if (($row['builder'] ?? null) === true || (is_array($options) && $options !== [])) {
            return 'builder';
        }
        if (($row['weapon'] ?? null) !== null) {
            return 'weapon';
        }
        if ($declared('energyMake') > 0 || $declared('windGenerator') > 0 || $declared('tidalGenerator') > 0 || $declared('energyUpkeep') < 0) {
            return 'energy';
        }

        return 'other';
    }

    /**
     * The units of one game anybody may see, as `u`, with the game as `g`.
     * {@see Tree}, {@see Changes} and {@see CompareUnits} read through it too.
     */
    public static function query(string $shortname): Builder
    {
        return Viewer::anyone()->games(DB::table('game_unit as u')->join('game as g', 'g.id', '=', 'u.game_id'))
            ->where('g.shortname', $shortname);
    }

    /** Joins each unit's revisions as `r`, leaving out those of a release hidden from anybody. */
    public static function joinRevisions(Builder $units): Builder
    {
        return Viewer::anyone()->revisions($units->join('game_unit_revision as r', 'r.unit_id', '=', 'u.id'));
    }

    /**
     * The start units of a game anybody may see. Null when there is no such
     * game.
     *
     * @return list<string>|null
     *
     * @throws QueryException when the read fails
     */
    public static function startUnits(string $shortname): ?array
    {
        $game = Viewer::anyone()->games(DB::table('game as g'))->where('g.shortname', $shortname)->first(['g.start_units']);

        return $game === null ? null : (Stored::row($game, ['start_units'])['start_units'] ?? []);
    }

    private static function byName(Builder $units): Builder
    {
        return TextOrder::orderBy($units, 'u.unit_name');
    }

    /**
     * Rows from a read, with their JSON decoded. Null when the read fails.
     *
     * @param  Closure(): Collection<int, object>  $read
     * @param  list<string>  $json
     * @return list<array<string, mixed>>|null
     */
    private static function rows(Closure $read, array $json = []): ?array
    {
        try {
            return $read()->map(fn (object $row) => Stored::row($row, $json, ['removed_at']))->all();
        } catch (QueryException) {
            return null;
        }
    }

    /**
     * The highest page whose first row number is still a safe integer, from
     * `maxPage` in `lib/gallery/query.ts`.
     */
    private static function maxPage(int $pageSize): int
    {
        return intdiv(self::MAX_SAFE_INTEGER, $pageSize);
    }

    /** JavaScript's `Number(string)`, which is NaN for anything it cannot read. */
    private static function jsNumber(?string $value): float
    {
        if ($value === null) {
            return NAN;
        }
        $text = Js::trim($value);
        if ($text === '') {
            return 0.0;
        }
        if (preg_match('/^0[xX][0-9a-fA-F]+$/', $text)) {
            return (float) hexdec($text);
        }
        if (preg_match('/^0[bB][01]+$/', $text)) {
            return (float) bindec(substr($text, 2));
        }
        if (preg_match('/^0[oO][0-7]+$/', $text)) {
            return (float) octdec(substr($text, 2));
        }
        if (preg_match('/^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/', $text)) {
            return (float) $text;
        }

        return NAN;
    }

    /** JavaScript truthiness for an optional string: null and empty are absent. */
    private static function present(?string $value): bool
    {
        return $value !== null && $value !== '';
    }
}
