<?php

namespace Tests\Unit\Maps;

use App\Domain\Account\Caller;
use App\Domain\Maps\Submit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsMapRows;
use Tests\TestCase;

/** Ported from `lib/maps/submit.test.ts`. */
class SubmitTest extends TestCase
{
    use RefreshDatabase;
    use SeedsMapRows;

    private const USER = '11111111-1111-1111-1111-111111111111';

    private static function entry(string $mapName): array
    {
        return [
            'map_name' => $mapName, 'display_name' => null, 'description' => null, 'map_version' => null, 'author' => null,
            'archive_filename' => null, 'source_archive' => 'comet_catcher_remake_1.8.sd7', 'source_hash' => 'src-comet',
            'catalog_version' => 3, 'width_elmos' => 6144, 'height_elmos' => 10240, 'world_height_min' => -120.5,
            'world_height_max' => 890, 'min_wind' => null, 'max_wind' => null, 'tidal_strength' => null, 'void_water' => null,
            'void_ground' => null, 'water_coverage' => null, 'appearance' => new \stdClass, 'points' => ['start' => [], 'metal' => [], 'geo' => []],
        ];
    }

    private static function submissions(string ...$names): array
    {
        return array_map(fn (string $name) => Submit::build(self::entry($name)), $names);
    }

    public function test_a_submission_carries_the_facts_both_slugs_and_the_digest(): void
    {
        $submission = Submit::build(self::entry('Comet Catcher Remake 1.8'));

        $this->assertSame('comet-catcher-remake-1-8', $submission['slug']);
        $this->assertMatchesRegularExpression('/^comet-catcher-remake-1-8-[0-9a-f]{8}$/', $submission['slug_alternative']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $submission['facts_digest']);
        $this->assertSame('Comet Catcher Remake 1.8', $submission['entry']['map_name']);
    }

    public function test_neither_slug_is_part_of_what_the_digest_covers(): void
    {
        $submission = Submit::build(self::entry('Comet Catcher Remake 1.8'));

        $this->assertStringNotContainsString($submission['slug'], json_encode($submission['entry']));
        $this->assertStringNotContainsString($submission['facts_digest'], json_encode($submission['entry']));
    }

    public function test_a_batch_is_written_in_a_settled_order(): void
    {
        DB::enableQueryLog();

        Submit::write(Caller::server(), self::submissions('Zed 1.0', 'Alpha 1.0', 'Middle 1.0'), self::USER);

        $looked = array_values(array_map(
            fn (array $query) => $query['bindings'][0],
            array_filter(DB::getQueryLog(), fn (array $query) => preg_match('/^select \* from [`"]map[`"] where [`"]map_name[`"] = /', $query['query']) === 1),
        ));
        $this->assertSame(['Alpha 1.0', 'Middle 1.0', 'Zed 1.0'], $looked);
        // An empty appearance is stored as an object, not a list.
        $this->assertSame('{}', DB::table('map')->where('map_name', 'Alpha 1.0')->value('appearance'));
        $this->assertSame([self::USER], DB::table('map')->pluck('submitted_by')->unique()->values()->all());
    }

    public function test_the_outcomes_come_back_keyed_by_name(): void
    {
        // Zed is held under other bytes, so what is sent for it is a conflict.
        $this->seedMap('aaaaaaaa-0000-4000-8000-000000000001', 'Zed 1.0', 'zed-1-0', ['source_hash' => 'held']);

        $written = Submit::write(Caller::server(), self::submissions('Zed 1.0', 'Alpha 1.0'), self::USER);

        $this->assertTrue($written['ok']);
        $this->assertSame(['outcome' => 'stored', 'said' => null], $written['outcomes']['Alpha 1.0']);
        $this->assertSame(['outcome' => 'conflict', 'said' => null], $written['outcomes']['Zed 1.0']);
    }
}
