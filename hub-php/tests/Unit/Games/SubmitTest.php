<?php

namespace Tests\Unit\Games;

use App\Domain\Account\Caller;
use App\Domain\Games\Js;
use App\Domain\Games\Submit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use stdClass;
use Tests\TestCase;

/** `lib/games/submit.test.ts`, plus digests pinned to what the Next app computes. */
class SubmitTest extends TestCase
{
    use RefreshDatabase;

    private const USER = '11111111-1111-1111-1111-111111111111';

    private function unit(string $name, array $overrides = []): array
    {
        return $overrides + [
            'name' => $name,
            'full_name' => null,
            'faction_key' => null,
            'build_options' => [],
            'stats' => new stdClass,
            'morph_targets' => [],
        ];
    }

    public function test_digests_match_the_next_app_byte_for_byte(): void
    {
        // Both values were computed by running `unitDigest` from the Next app
        // on the same units. A mismatch would make every unit read as changed.
        $stats = json_decode('{"health":5000,"speed":1.25,"big":1e21,"tiny":0.0000001,"small":0.000001,"neg":-0,"int":890.0,"arr":[1,"x",null,true],"nested":{"b":1,"a":"é \""}}');
        $unit = $this->unit('armcom', [
            'full_name' => 'Commander',
            'faction_key' => 'armada',
            'build_options' => ['armsolar', 'armmex'],
            'stats' => $stats,
            'morph_targets' => json_decode('[{"into":"b2","time":10},{"into":"a1"}]'),
        ]);
        $this->assertSame('1336988dbf540e88972671f3d64276e6383ff835f3a2816af73bc66a778ee72b', Submit::unitDigest($unit));
        $this->assertSame('f485580ac708c6b067824aaa0aa8165d85812cedda070fe0e28d5d4238a7820f', Submit::unitDigest($this->unit('x')));
    }

    public function test_canonical_json_sorts_keys_by_code_unit_and_writes_numbers_as_javascript_does(): void
    {
        $value = json_decode('{"z":1,"😀":2,"�":3,"a":[1.5,1e15,123456789012345680000]}');
        $this->assertSame('{"a":[1.5,1000000000000000,123456789012345680000],"z":1,"😀":2,"�":3}', Js::canonicalJson($value));
    }

    public function test_trim_removes_what_javascripts_trim_removes(): void
    {
        $this->assertSame('a', Js::trim("\t\u{A0}\u{3000}\u{FEFF}a \u{2028}\r\n"));
        // Neither is white space to JavaScript.
        $this->assertSame("\u{85}a\u{180E}", Js::trim(" \u{85}a\u{180E} "));
    }

    public function test_the_digest_is_a_hash_over_the_normalised_facts(): void
    {
        $digest = Submit::unitDigest($this->unit('armcom', ['full_name' => 'Commander']));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $digest);
        $this->assertSame($digest, Submit::unitDigest($this->unit('armcom', ['full_name' => 'Commander'])));
    }

    public function test_a_changed_stat_changes_the_digest(): void
    {
        $this->assertNotSame(
            Submit::unitDigest($this->unit('armcom', ['stats' => (object) ['health' => 5000]])),
            Submit::unitDigest($this->unit('armcom', ['stats' => (object) ['health' => 4500]])),
        );
    }

    public function test_absent_and_null_optional_text_are_one_fact(): void
    {
        $this->assertSame(Submit::unitDigest($this->unit('armcom')), Submit::unitDigest($this->unit('armcom', ['full_name' => null])));
    }

    public function test_build_options_reach_one_digest_whatever_order(): void
    {
        $this->assertSame(
            Submit::unitDigest($this->unit('armcom', ['build_options' => ['armmex', 'armsolar']])),
            Submit::unitDigest($this->unit('armcom', ['build_options' => ['armsolar', 'armmex']])),
        );
    }

    public function test_changed_morphs_are_different_facts(): void
    {
        $this->assertNotSame(
            Submit::unitDigest($this->unit('armcom')),
            Submit::unitDigest($this->unit('armcom', ['morph_targets' => [(object) ['into' => 'armcom1']]])),
        );
    }

    public function test_morph_targets_reach_one_digest_whatever_order(): void
    {
        $this->assertSame(
            Submit::unitDigest($this->unit('armcom', ['morph_targets' => [(object) ['into' => 'armcom1'], (object) ['into' => 'armcom2']]])),
            Submit::unitDigest($this->unit('armcom', ['morph_targets' => [(object) ['into' => 'armcom2'], (object) ['into' => 'armcom1']]])),
        );
    }

    /** @param list<array<string, mixed>> $units */
    private function submission(array $units, array $over = []): array
    {
        return Submit::buildGameSubmission($over + [
            'shortname' => 'BA',
            'release' => '1.9.0',
            'complete' => true,
            'start_units' => ['armcom'],
            'factions' => [['key' => 'armada', 'name' => 'Armada']],
            'units' => $units,
            'display_name' => 'Balanced Annihilation',
            'description' => null,
            'base_game' => 'BAR',
            'links' => null,
        ]);
    }

    public function test_one_request_carries_the_whole_batch_and_answers_in_request_order(): void
    {
        $first = Submit::submitGameFacts(Caller::server(), $this->submission([$this->unit('armcom')]), self::USER);
        $this->assertSame(['faction:accepted', 'unit:accepted'], array_map(fn ($r) => $r['kind'].':'.$r['outcome'], $first['results']));

        // armcom is as held. armmex is refused for a name no column takes, and costs only itself.
        $built = $this->submission([$this->unit('armcom'), $this->unit('armmex', ['full_name' => str_repeat('x', 300)])]);
        $written = Submit::submitGameFacts(Caller::server(), $built, self::USER);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $built['units'][0]['facts_digest']);
        $this->assertTrue($written['ok']);
        $this->assertSame(['faction:accepted', 'unit:unchanged', 'unit:refused'], array_map(fn ($r) => $r['kind'].':'.$r['outcome'], $written['results']));
        $this->assertNotSame('', $written['results'][2]['said']);
        $this->assertArrayNotHasKey('said', $written['results'][0]);

        $this->assertSame(['armcom'], DB::table('game_unit')->pluck('unit_name')->all());
        $this->assertSame('{}', DB::table('game_unit')->where('unit_name', 'armcom')->value('stats'));
        $this->assertSame(self::USER, DB::table('game')->where('shortname', 'BA')->value('submitted_by'));
        $this->assertSame('BAR', DB::table('game')->where('shortname', 'BA')->value('base_game'));
    }

    public function test_a_database_failure_is_one_refusal_for_the_request(): void
    {
        $submission = $this->submission([], ['complete' => false, 'start_units' => null, 'factions' => null, 'display_name' => null, 'base_game' => null]);

        $written = $this->withBrokenDatabase(fn () => Submit::submitGameFacts(Caller::server(), $submission, self::USER));

        $this->assertFalse($written['ok']);
    }
}
