<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\RecordedFactions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Placing what a replay recorded in a catalogue faction (#786). */
class RecordedFactionsTest extends TestCase
{
    use RefreshDatabase;

    private const NOW = '2026-10-01 10:00:00.000000';

    /**
     * A game as Beyond All Reason's catalogue has it: four sides, and none of
     * Legion's units.
     *
     * @param  array<string, ?string>  $units  faction key by unit name
     */
    private function game(string $id, string $shortname, array $starts, array $factions, array $units, array $fields = []): void
    {
        DB::table('game')->insert($fields + [
            'id' => $id, 'shortname' => $shortname, 'display_name' => 'Beyond All Reason', 'links' => '[]', 'start_units' => json_encode($starts),
            'conquest_factions' => '[]', 'created_at' => self::NOW, 'updated_at' => self::NOW,
        ]);
        foreach ($factions as $key => $name) {
            DB::table('game_faction')->insert(['game_id' => $id, 'key' => $key, 'name' => $name]);
        }
        foreach ($units as $unit => $faction) {
            DB::table('game_unit')->insert([
                'game_id' => $id, 'unit_name' => $unit, 'faction_key' => $faction, 'build_options' => '[]', 'stats' => '{}',
                'facts_digest' => '', 'morph_targets' => '[]', 'last_seen_at' => self::NOW, 'created_at' => self::NOW, 'updated_at' => self::NOW,
            ]);
        }
    }

    private function bar(string $id = 'aaaaaaaa-0000-4000-8000-000000000001', string $shortname = 'BYAR', array $fields = []): void
    {
        $this->game($id, $shortname, ['armcom', 'corcom', 'dummycom', 'legcom'],
            ['armada' => 'Armada', 'cortex' => 'Cortex', 'random' => 'Random', 'legion' => 'Legion'],
            ['armcom' => 'armada', 'corcom' => 'cortex', 'dummycom' => null], $fields);
    }

    /** @return array<string, ?string> the faction key each value is placed in */
    private static function keys(array ...$values): array
    {
        $of = RecordedFactions::of(['Beyond All Reason']);
        $out = [];
        foreach ($values as [$value]) {
            $out[$value] = RecordedFactions::place($of, 'Beyond All Reason', $value)['key'] ?? null;
        }

        return $out;
    }

    public function test_side_names_keys_and_start_units_are_placed_in_their_faction(): void
    {
        $this->bar();

        $this->assertSame(
            ['Armada' => 'armada', 'cortex' => 'cortex', 'ARMCOM' => 'armada', 'corcom' => 'cortex', 'legcom' => 'legion', 'Legion' => 'legion', 'Random' => null, 'dummycom' => null, 'legcomlvl2' => null],
            self::keys(['Armada'], ['cortex'], ['ARMCOM'], ['corcom'], ['legcom'], ['Legion'], ['Random'], ['dummycom'], ['legcomlvl2']),
        );
        $this->assertSame(
            ['key' => 'legion', 'name' => 'Legion', 'game' => 'BYAR'],
            RecordedFactions::place(RecordedFactions::of(['Beyond All Reason']), 'Beyond All Reason', 'legcom'),
        );
        $this->assertNull(RecordedFactions::place([], 'Beyond All Reason', null));
    }

    public function test_a_missing_start_unit_is_only_placed_when_one_faction_is_left(): void
    {
        $this->game('aaaaaaaa-0000-4000-8000-000000000001', 'BYAR', ['armcom', 'corcom', 'legcom'],
            ['armada' => 'Armada', 'cortex' => 'Cortex', 'legion' => 'Legion'], ['armcom' => 'armada']);

        $this->assertSame(['corcom' => null, 'legcom' => null], self::keys(['corcom'], ['legcom']));
    }

    public function test_hidden_games_count_for_nothing_and_a_value_two_games_of_one_name_place_is_not_placed(): void
    {
        $this->bar();
        $this->game('aaaaaaaa-0000-4000-8000-000000000002', 'hidden', ['scavcom'], ['scavengers' => 'Scavengers'], ['scavcom' => 'scavengers'], ['hidden_at' => self::NOW]);
        $this->game('aaaaaaaa-0000-4000-8000-000000000003', 'other', ['legcom'], ['cortex' => 'Cortex'], ['legcom' => 'cortex']);

        // Both games have a Cortex with the key `cortex`, which is still two factions.
        $this->assertSame(
            ['armcom' => 'armada', 'legcom' => null, 'Legion' => 'legion', 'Cortex' => null, 'Scavengers' => null, 'scavcom' => null],
            self::keys(['armcom'], ['legcom'], ['Legion'], ['Cortex'], ['Scavengers'], ['scavcom']),
        );
        $this->assertSame('BYAR', RecordedFactions::place(RecordedFactions::of(['Beyond All Reason']), 'Beyond All Reason', 'armcom')['game']);
    }

    public function test_side_data_and_unit_names_may_differ_in_case(): void
    {
        $this->game('aaaaaaaa-0000-4000-8000-000000000001', 'BYAR', ['armcom', 'CORCOM', 'legcom'],
            ['armada' => 'Armada', 'cortex' => 'Cortex', 'legion' => 'Legion'], ['ArmCom' => 'armada', 'corcom' => 'cortex']);

        $this->assertSame(['armcom' => 'armada', 'CorCom' => 'cortex', 'legcom' => 'legion'], self::keys(['armcom'], ['CorCom'], ['legcom']));
    }

    public function test_a_faction_named_like_a_missing_start_unit_keeps_its_own_name(): void
    {
        // Cortex's start unit is called "cortex" and is missing, and so is all of Legion.
        $this->game('aaaaaaaa-0000-4000-8000-000000000001', 'BYAR', ['armcom', 'cortex'],
            ['armada' => 'Armada', 'cortex' => 'Cortex', 'legion' => 'Legion'], ['armcom' => 'armada']);

        $this->assertSame(['cortex' => 'cortex', 'Legion' => 'legion'], self::keys(['cortex'], ['Legion']));
    }
}
