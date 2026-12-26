<?php

namespace App\Domain\Games;

use App\Domain\Assets\AssetResolver;
use App\Support\HubCache;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Each game's sides, and the unit a player starts each one with.
 *
 * A game's logo says which game it is. The start units say what it is: a BAR
 * commander, a Spring 1944 army HQ, a Zero-K nothing yet. The hub already holds
 * their buildpics for most games, so the listing card and the game's page draw
 * them rather than a tag somebody would have to write.
 *
 * A start unit belongs to a side through `game_unit.faction_key`. One the
 * catalog cannot place on a side the game lists is not drawn, because there is
 * no side to draw it against.
 *
 * ## A missing buildpic is still a unit
 *
 * A start unit the hub holds no picture for is drawn with the placeholder the
 * resolver falls through to, the way every other unit picture on the site is,
 * rather than dropped. The unit's name, its side and the fact that it is the
 * one a player starts with do not depend on whether a picture was uploaded.
 *
 * ## A game that has never said
 *
 * `start_units` is null until a client reports it, and plenty of games have
 * not. Their card draws three units picked at random out of the game's own
 * catalog, through {@see sampleUnits()}. They are not the units a player
 * starts with and nothing claims they are: they are there so a reader sees what
 * the game's units look like instead of a gap.
 *
 * A side commander is `['unit_name', 'label', 'picture']` where the picture is
 * a resolved asset from `AssetResolver::resolveAsset`. A game's sides are
 * `['factions' => [['key', 'name']], 'commanders' => [factionKey => commander],
 * 'sample' => [commander]]`.
 */
final class Sides
{
    /** How many units stand in for a game that has named no start units. Three is what the narrowest card has room for beside its counts. */
    public const SAMPLE_SIZE = 3;

    /**
     * @param  array<string, mixed>  $game
     * @return list<array{key: string, name: string}>
     */
    private static function factionsOf(array $game): array
    {
        $factions = [];
        foreach ($game['game_faction'] ?? [] as $faction) {
            if (! Factions::isRandomFaction($faction)) {
                $factions[] = ['key' => $faction['key'], 'name' => $faction['name']];
            }
        }
        usort($factions, fn (array $left, array $right) => Js::localeCompare($left['name'], $right['name']));

        return $factions;
    }

    /**
     * Which side each start unit belongs to, before any picture is looked up.
     * The one definition of "this game has start units worth drawing", so the
     * loader and the assembler cannot disagree about which games need a sample.
     *
     * @param  array<string, mixed>  $game
     * @param  list<array{key: string}>  $factions
     * @param  list<array<string, mixed>>  $units
     * @return array<string, array<string, mixed>> the unit for each side, by faction key
     */
    private static function placeStartUnits(array $game, array $factions, array $units): array
    {
        $placed = [];
        foreach ($game['start_units'] ?? [] as $unitName) {
            $unit = null;
            foreach ($units as $row) {
                if ($row['game']['shortname'] === $game['shortname'] && $row['unit_name'] === $unitName) {
                    $unit = $row;
                    break;
                }
            }
            $side = $unit['faction_key'] ?? null;
            if ($side === null || $side === '' || array_key_exists($side, $placed)) {
                continue;
            }
            if (! in_array($side, array_column($factions, 'key'), true)) {
                continue;
            }
            $placed[$side] = $unit;
        }

        return $placed;
    }

    /**
     * @param  array<string, mixed>  $unit
     * @param  array<string, mixed>  $held
     * @return array{unit_name: string, label: string, picture: array<string, mixed>}
     */
    private static function drawn(string $game, array $unit, array $held): array
    {
        return [
            'unit_name' => $unit['unit_name'],
            'label' => $unit['full_name'] ?? $unit['unit_name'],
            'picture' => AssetResolver::resolveAsset(AssetResolver::unit($game, $unit['unit_name']), $held),
        ];
    }

    /**
     * The games nobody has named a placeable start unit for, which are the
     * ones a random sample stands in for.
     *
     * @param  list<array<string, mixed>>  $games
     * @param  list<array<string, mixed>>  $units
     * @return list<string>
     */
    public static function gamesNeedingSample(array $games, array $units): array
    {
        $names = [];
        foreach ($games as $game) {
            if (self::placeStartUnits($game, self::factionsOf($game), $units) === []) {
                $names[] = $game['shortname'];
            }
        }

        return $names;
    }

    /**
     * The rows and the held pictures into one answer per game, keyed by
     * shortname. Apart from the reads so a test can hand it rows.
     *
     * @param  list<array<string, mixed>>  $games
     * @param  list<array<string, mixed>>  $units
     * @param  array<string, mixed>  $held
     * @param  array<string, list<array{unit_name: string, full_name: string|null}>>  $sampled  by shortname
     * @return array<string, array<string, mixed>>
     */
    public static function assembleSides(array $games, array $units, array $held, array $sampled = []): array
    {
        $sides = [];
        foreach ($games as $game) {
            $factions = self::factionsOf($game);

            $commanders = [];
            foreach (self::placeStartUnits($game, $factions, $units) as $key => $unit) {
                $commanders[$key] = self::drawn($game['shortname'], $unit, $held);
            }

            $sample = $commanders !== []
                ? []
                : array_map(fn (array $unit) => self::drawn($game['shortname'], $unit, $held), $sampled[$game['shortname']] ?? []);

            $sides[$game['shortname']] = ['factions' => $factions, 'commanders' => $commanders, 'sample' => $sample];
        }

        return $sides;
    }

    /**
     * A few live units of each named game the viewer may see, at random, in
     * one query whatever the number of games. Six at most for each game.
     * Empty when nothing is asked for or the read fails: a sample is what
     * stands in for missing facts, so failing to get one leaves the card as
     * it was rather than the page.
     *
     * @param  list<string>  $shortnames
     * @return array<string, list<array{unit_name: string, full_name: string|null}>>
     */
    public static function sampleUnits(array $shortnames, int $count = self::SAMPLE_SIZE, ?Viewer $viewer = null): array
    {
        $sampled = [];
        $count = min(max($count, 0), 6);
        if ($shortnames === [] || $count === 0) {
            return $sampled;
        }
        $ranked = ($viewer ?? Viewer::anyone())->games(DB::table('game_unit as u')->join('game as g', 'g.id', '=', 'u.game_id'))
            ->whereIn('g.shortname', array_map('strval', $shortnames))
            ->whereNull('u.removed_at')
            ->select('g.shortname', 'u.unit_name', 'u.full_name')
            ->selectRaw('row_number() over (partition by u.game_id order by '.DB::query()->getGrammar()->compileRandom('').') as pick');
        try {
            $rows = DB::query()->fromSub($ranked, 's')->where('s.pick', '<=', $count)->get();
        } catch (QueryException) {
            HubCache::doNotKeep();

            return $sampled;
        }
        foreach ($rows as $row) {
            $sampled[$row->shortname][] = ['unit_name' => $row->unit_name, 'full_name' => $row->full_name];
        }

        return $sampled;
    }

    /**
     * The sides of every named game the viewer may see, keyed by shortname. A
     * game that failed to read is absent from the answer, and a page draws its
     * card or header without sides rather than failing, because the sides
     * dress the page and are not what it is for.
     *
     * Five reads, whatever the number of games, in order, because each one
     * needs the last: the games and their sides, the units their start lists
     * name, a sample for whichever games that left with nothing, and then the
     * pictures covering both sets of units.
     *
     * @param  list<string>  $shortnames
     * @return array<string, array<string, mixed>>
     */
    public static function loadGameSides(array $shortnames, ?Viewer $viewer = null): array
    {
        if ($shortnames === []) {
            return [];
        }
        $viewer ??= Viewer::anyone();

        try {
            $games = $viewer->games(DB::table('game as g'))->whereIn('g.shortname', $shortnames)
                ->get(['g.id', 'g.shortname', 'g.start_units'])
                ->map(fn ($row) => ['id' => $row->id, 'shortname' => $row->shortname, 'start_units' => $row->start_units === null ? null : json_decode($row->start_units, true), 'game_faction' => []])
                ->keyBy('id')->all();
            $factions = $games === [] ? [] : DB::table('game_faction')->whereIn('game_id', array_map('strval', array_keys($games)))
                ->orderBy('id')->get(['game_id', 'key', 'name']);
        } catch (QueryException) {
            HubCache::doNotKeep();

            return [];
        }
        foreach ($factions as $faction) {
            $games[$faction->game_id]['game_faction'][] = ['key' => $faction->key, 'name' => $faction->name];
        }
        $games = array_values($games);

        $startUnits = [];
        foreach ($games as $game) {
            foreach ($game['start_units'] ?? [] as $unitName) {
                $startUnits[$unitName] = true;
            }
        }
        $startUnits = array_map('strval', array_keys($startUnits));

        $units = [];
        if ($startUnits !== []) {
            try {
                $units = $viewer->games(DB::table('game_unit as u')->join('game as g', 'g.id', '=', 'u.game_id'))
                    ->whereIn('g.shortname', $shortnames)
                    ->whereIn('u.unit_name', $startUnits)
                    ->whereNull('u.removed_at')
                    ->get(['u.unit_name', 'u.full_name', 'u.faction_key', 'g.shortname'])
                    ->map(fn ($row) => ['unit_name' => $row->unit_name, 'full_name' => $row->full_name, 'faction_key' => $row->faction_key, 'game' => ['shortname' => $row->shortname]])
                    ->all();
            } catch (QueryException) {
                HubCache::doNotKeep();

                $units = [];
            }
        }

        $sampled = self::sampleUnits(self::gamesNeedingSample($games, $units), viewer: $viewer);

        $identities = array_map(fn (array $unit) => AssetResolver::unit($unit['game']['shortname'], $unit['unit_name']), $units);
        foreach ($sampled as $shortname => $sample) {
            foreach ($sample as $unit) {
                $identities[] = AssetResolver::unit((string) $shortname, $unit['unit_name']);
            }
        }
        $held = AssetResolver::fetchHeldUnitAssets($identities);

        return self::assembleSides($games, $units, $held, $sampled);
    }
}
