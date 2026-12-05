<?php

namespace Tests\Feature\Games;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGameUnitFacts;
use Tests\TestCase;

/**
 * How many database queries an uncached unit page costs (#590). Search
 * crawlers visit each unit page once, so nearly every visit misses the page
 * cache. What one unit's page shares with the rest of its game is cached per
 * game, so a second page of the game costs far fewer queries than the first.
 */
class UnitPageRequestsTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameUnitFacts;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        $this->insertGame('BA', ['display_name' => 'Balanced Annihilation']);
        $this->insertReleases('BA', [['version' => 'r1', 'last_seen_at' => '2026-01-01'], ['version' => 'r2', 'last_seen_at' => '2026-01-02']]);
        $this->insertFactions('BA', [['key' => 'arm', 'name' => 'ARM']]);
        $this->insertUnits('BA', static::units());
        foreach (static::pictures() as [$unit, $variant]) {
            $this->insertUnitPicture('BA', $unit, $variant);
        }
    }

    /** One unit row with every column a read may ask for. */
    private static function unit(string $name, ?string $label, array $options, array $morphs, array $stats, array $revisions, ?string $removed = null): array
    {
        return [
            'unit_name' => $name, 'full_name' => $label, 'faction_key' => 'arm',
            'build_options' => $options, 'morph_targets' => $morphs, 'stats' => $stats,
            'source_version' => 'r2', 'removed_at' => $removed,
            'game_unit_revision' => $revisions,
        ];
    }

    private static function revision(string $version, ?string $label, array $options, array $stats, array $morphs = []): array
    {
        return ['version' => $version, 'full_name' => $label, 'faction_key' => 'arm', 'build_options' => $options, 'stats' => $stats, 'morph_targets' => $morphs];
    }

    /** A small game: a commander that morphs, a lab, a builder, a retired shed and a unit with no pictures. */
    protected static function units(): array
    {
        return [
            self::unit('armcom', 'Commander', ['armsolar', 'armlab'], [['into' => 'armcom2', 'metal' => 600]], ['health' => 3700, 'metalCost' => 2700], [
                self::revision('r1', 'Commander Mk I', ['armsolar'], ['health' => 3000], [['into' => 'armcom2', 'metal' => 500]]),
                self::revision('r2', 'Commander', ['armsolar', 'armlab'], ['health' => 3700, 'metalCost' => 2700], [['into' => 'armcom2', 'metal' => 600]]),
            ]),
            self::unit('armcom2', 'Commander, level 2', ['armsolar', 'armlab', 'armfus'], [], ['health' => 4500], [
                self::revision('r1', 'Commander L2', ['armsolar', 'armlab'], ['health' => 4000]),
            ]),
            self::unit('armlab', 'Kbot Lab', ['armck'], [], ['health' => 2000], [
                self::revision('r1', 'Kbot Factory', ['armck'], ['health' => 1800]),
            ]),
            self::unit('armck', 'Construction Kbot', ['armsolar', 'armlab'], [], ['health' => 600], [
                self::revision('r1', 'Construction Kbot', ['armsolar'], ['health' => 550]),
            ]),
            self::unit('armsolar', 'Solar Collector', [], [], ['health' => 300], [
                self::revision('r1', null, [], ['health' => 280]),
            ]),
            // Added after r1, and the hub holds no picture of it.
            self::unit('armfus', 'Fusion Reactor', [], [], ['health' => 4000], []),
            self::unit('armshed', 'Kbot Shed', ['armck'], [], [], [
                self::revision('r1', 'Kbot Shed', ['armck'], []),
            ], '2026-01-01'),
        ];
    }

    /** @return list<array{0: string, 1: string}> */
    protected static function pictures(): array
    {
        return [
            ['armcom', 'buildpic'],
            ['armcom', 'render:angled'],
            ['armsolar', 'buildpic'],
            ['armlab', 'render:top'],
            ['armcom2', 'buildpic'],
            ['armck', 'buildpic'],
        ];
    }

    /** Loads a page and returns how many database queries it made. */
    protected function queriesFor(string $path): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->get($path)->assertOk();

        return count(DB::getQueryLog());
    }

    public function test_a_cold_unit_page_costs_fewer_queries_once_its_game_is_cached(): void
    {
        // Another unit's page fills the game's shared entries.
        $first = $this->queriesFor('/games/BA/units/armsolar');

        $this->assertLessThan($first, $this->queriesFor('/games/BA/units/armck'));
        $this->assertLessThan($first, $this->queriesFor('/games/BA/units/armfus'));
        // A unit that morphs reads its stages' stats as well as its own row.
        $this->assertLessThan($first, $this->queriesFor('/games/BA/units/armcom'));
    }

    public function test_a_cold_page_at_an_older_release_costs_fewer_queries_once_that_release_is_cached(): void
    {
        $first = $this->queriesFor('/games/BA/units/armsolar@r1');

        $this->assertLessThan($first, $this->queriesFor('/games/BA/units/armck@r1'));
        $this->assertLessThan($first, $this->queriesFor('/games/BA/units/armcom@r1'));
    }
}
