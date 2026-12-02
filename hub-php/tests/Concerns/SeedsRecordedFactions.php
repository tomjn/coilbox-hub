<?php

namespace Tests\Concerns;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** A catalogue that places a recorded start unit in its faction (#786, #867). */
trait SeedsRecordedFactions
{
    /**
     * A game of this display name with four factions. The catalogue places
     * `fedcom` and `lozcom`, and holds no `legcom`, as Beyond All Reason's
     * holds none of Legion's units. `legcom` is still its fourth start unit,
     * so it counts as Legion.
     */
    protected function seedRecordedFactions(string $displayName): void
    {
        $now = '2026-10-01 10:00:00.000000';
        $game = 'cccccccc-0000-4000-8000-000000000001';
        DB::table('game')->insert([
            'id' => $game, 'shortname' => 'sf', 'display_name' => $displayName, 'links' => '[]', 'conquest_factions' => '[]',
            'start_units' => json_encode(['fedcom', 'lozcom', 'dummycom', 'legcom']), 'created_at' => $now, 'updated_at' => $now,
        ]);
        foreach (['fed' => 'Fed', 'loz' => 'Loz', 'random' => 'Random', 'legion' => 'Legion'] as $key => $name) {
            DB::table('game_faction')->insert(['game_id' => $game, 'key' => $key, 'name' => $name]);
        }
        foreach (['fedcom' => 'fed', 'lozcom' => 'loz', 'dummycom' => null] as $unit => $faction) {
            DB::table('game_unit')->insert([
                'game_id' => $game, 'unit_name' => $unit, 'full_name' => strtoupper($unit), 'faction_key' => $faction, 'build_options' => '[]', 'stats' => '{}',
                'facts_digest' => '', 'morph_targets' => '[]', 'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    /** @return int how many times the page read the factions of the catalogue */
    protected function factionReads(callable $page): int
    {
        Cache::flush();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $page();

        return count(array_filter(DB::getQueryLog(), fn ($q) => (bool) preg_match('/from [`"]game_faction[`"]/', $q['query'])));
    }
}
