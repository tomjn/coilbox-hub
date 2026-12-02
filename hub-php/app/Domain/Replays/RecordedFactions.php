<?php

namespace App\Domain\Replays;

use App\Domain\Assets\AssetResolver;
use App\Domain\Games\Factions;
use App\Support\HubCache;
use Illuminate\Support\Facades\DB;

/**
 * Which catalogue faction a replay's `replay_player.faction` stands for (#786).
 * A replay records a side name such as "Legion", or a start unit name such as
 * `legcom` when the catalogue could not place the unit, or null.
 *
 * A recorded value is placed by, in order:
 *
 * 1. a faction's key, or a name no other faction of the game has, ignoring case
 * 2. one of the game's start units that the catalogue puts in a faction
 * 3. the one start unit missing from the catalogue, when exactly one faction
 *    has no start unit placed in it. The game's side data gives each faction
 *    one start unit, and a faction whose units the catalogue left out has
 *    nothing else to say which one is its own.
 *
 * Random is never a faction here, as everywhere else on the hub. Anything else
 * is not placed, and callers show it as recorded.
 *
 * `replay.game` is the game's display name, so the lookup is by display name.
 * A faction key is only unique within its game, so where two games share a
 * display name, a value both of them place is not placed.
 */
final class RecordedFactions
{
    /**
     * What each named game's recorded values stand for, in one cached read.
     * Pass the result to {@see place()}.
     *
     * @param  list<string>  $games  display names, as `replay.game` holds them
     * @return array<string, array<string, array{key: string, name: string, game: string}>> by display name, then the recorded value in lower case
     */
    public static function of(array $games): array
    {
        $games = array_values(array_unique(array_filter($games, fn ($g) => $g !== '')));
        sort($games, SORT_STRING);
        if ($games === []) {
            return [];
        }

        return HubCache::remember('recorded-factions:v1:'.sha1(json_encode($games)), [HubCache::GAMES], HubCache::HOURS, fn () => self::load($games));
    }

    /**
     * The faction a recorded value stands for: its key, its name and the
     * shortname of its game, which {@see AssetResolver::faction()}
     * takes. Null when the hub cannot place it.
     *
     * @param  array<string, array<string, array{key: string, name: string, game: string}>>  $of  from {@see of()}
     * @return array{key: string, name: string, game: string}|null
     */
    public static function place(array $of, string $game, ?string $recorded): ?array
    {
        return $recorded === null ? null : $of[$game][mb_strtolower(trim($recorded))] ?? null;
    }

    /**
     * The logos for what a page's players recorded (#779), with one read of
     * the catalogue and one of the asset table however many players there
     * are. Pass the result to {@see logo()}. A value that is not placed, or
     * whose faction has no logo, is left out.
     *
     * @param  list<array{0: string, 1: ?string}>  $recorded  pairs of display name and recorded value
     * @return array<string, array{name: string, url: string}>
     */
    public static function logos(array $recorded): array
    {
        $of = self::of(array_column($recorded, 0));
        $placed = [];
        foreach ($recorded as [$game, $value]) {
            $faction = self::place($of, $game, $value);
            if ($faction !== null) {
                $placed[self::logoKey($game, $value)] = $faction;
            }
        }
        $urls = AssetResolver::factionLogos(array_values(array_map(fn ($f) => ['game' => $f['game'], 'key' => $f['key']], $placed)));

        $out = [];
        foreach ($placed as $key => $faction) {
            $url = $urls[AssetResolver::factionLogoKey($faction['game'], $faction['key'])] ?? null;
            if ($url !== null) {
                $out[$key] = ['name' => $faction['name'], 'url' => $url];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, array{name: string, url: string}>  $logos  from {@see logos()}
     * @return array{name: string, url: string}|null
     */
    public static function logo(array $logos, string $game, ?string $recorded): ?array
    {
        return $recorded === null ? null : $logos[self::logoKey($game, $recorded)] ?? null;
    }

    private static function logoKey(string $game, ?string $recorded): string
    {
        return $game."\0".mb_strtolower(trim((string) $recorded));
    }

    /**
     * @param  list<string>  $games
     * @return array<string, array<string, array{key: string, name: string, game: string}>>
     */
    private static function load(array $games): array
    {
        $rows = DB::table('game')->whereNull('hidden_at')->whereIn('display_name', $games)->orderBy('id')
            ->get(['id', 'shortname', 'display_name', 'start_units']);
        if ($rows->isEmpty()) {
            return [];
        }
        $ids = $rows->pluck('id')->all();
        $factions = DB::table('game_faction')->whereIn('game_id', $ids)->orderBy('id')->get(['game_id', 'key', 'name'])
            ->reject(fn ($f) => Factions::isRandomFaction(['key' => (string) $f->key, 'name' => (string) $f->name]))
            ->groupBy('game_id');
        $starts = [];
        foreach ($rows as $row) {
            $named = array_filter(json_decode((string) $row->start_units, true) ?? [], 'is_string');
            // Side data and unit names need not agree on case.
            $starts[$row->id] = array_values(array_unique(array_map(fn ($s) => mb_strtolower(trim($s)), $named)));
        }
        $units = DB::table('game_unit')->whereIn('game_id', $ids)->whereNull('removed_at')
            ->whereIn(DB::raw('LOWER(unit_name)'), array_values(array_unique(array_merge([], ...array_values($starts)))))
            ->get(['game_id', 'unit_name', 'faction_key'])->groupBy('game_id');

        $out = [];
        $clash = [];
        foreach ($rows as $row) {
            $byKey = [];
            foreach ($factions[$row->id] ?? [] as $f) {
                $byKey[$f->key] = ['key' => (string) $f->key, 'name' => (string) $f->name, 'game' => (string) $row->shortname];
            }
            // A key places its own faction. A name places one only when no other faction has it.
            $named = [];
            foreach ($byKey as $faction) {
                $named[mb_strtolower($faction['name'])][] = $faction;
            }
            $placed = array_map(fn ($fs) => $fs[0], array_filter($named, fn ($fs) => count($fs) === 1));
            foreach ($byKey as $faction) {
                $placed[mb_strtolower($faction['key'])] = $faction;
            }
            $held = [];
            foreach ($units[$row->id] ?? [] as $unit) {
                $name = mb_strtolower((string) $unit->unit_name);
                $held[$name] = true;
                // A faction's own key or name comes first.
                if (in_array($name, $starts[$row->id], true) && isset($byKey[$unit->faction_key])) {
                    $placed[$name] ??= $byKey[$unit->faction_key];
                }
            }
            $missing = array_values(array_filter($starts[$row->id], fn ($s) => ! isset($held[$s])));
            $reached = array_flip(array_map(fn ($s) => $placed[$s]['key'] ?? '', $starts[$row->id]));
            $unreached = array_values(array_filter($byKey, fn ($f) => ! isset($reached[$f['key']])));
            if (count($missing) === 1 && count($unreached) === 1) {
                $placed[$missing[0]] ??= $unreached[0];
            }

            $game = (string) $row->display_name;
            foreach ($placed as $value => $faction) {
                $before = $out[$game][$value] ?? null;
                if ($before === null && ! isset($clash[$game][$value])) {
                    $out[$game][$value] = $faction;
                } elseif ($before !== null && [$before['game'], $before['key']] !== [$faction['game'], $faction['key']]) {
                    unset($out[$game][$value]);
                    $clash[$game][$value] = true;
                }
            }
        }

        return $out;
    }
}
