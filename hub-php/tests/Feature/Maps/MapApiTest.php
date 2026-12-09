<?php

namespace Tests\Feature\Maps;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsMapRows;
use Tests\TestCase;

/** The route level cases from `lib/api/map*.test.ts`, plus the write path. */
class MapApiTest extends TestCase
{
    use RefreshDatabase;
    use SeedsMapRows;

    private const ID = 'aaaaaaaa-0000-0000-0000-000000000001';

    private const MAP = [
        'map_name' => 'Comet Catcher Remake 1.8',
        'source_archive' => 'Comet Catcher Remake 1.8',
        'source_hash' => 'src-comet',
        'catalog_version' => 3,
        'width_elmos' => 6144,
        'height_elmos' => 10240,
        'world_height_min' => -120.5,
        'world_height_max' => 890,
    ];

    /** The hub tokens are made first, so their own queries are not counted. */
    private function watchMapQueries(): void
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
    }

    /** @return list<string> the queries since {@see watchMapQueries()} that touched the map table */
    private function mapQueries(): array
    {
        return array_values(array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $sql) => preg_match('/[`"]map[`"]/', $sql) === 1));
    }

    private function postJson_(string $uri, mixed $body, ?string $token = 'good')
    {
        $headers = ['Content-Type' => 'application/json'];
        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.($token === 'good' ? $this->hubToken('user-1') : $token);
        }

        return $this->call('POST', $uri, [], [], [], $this->transformHeadersToServerVars($headers), is_string($body) ? $body : json_encode($body));
    }

    private static function batch(array ...$maps): array
    {
        return ['format' => 'coilbox-hub-maps', 'version' => 1, 'maps' => $maps];
    }

    public function test_no_token_is_a_401_before_the_body_is_read(): void
    {
        foreach (['/api/v1/maps', '/api/v1/maps/have'] as $uri) {
            $response = $this->postJson_($uri, 'not json at all', null);
            $response->assertStatus(401)->assertExactJson(['error' => 'Send an access token as "Authorization: Bearer <token>".']);
            $response->assertHeader('Access-Control-Allow-Origin', '*');
        }
        $this->postJson_('/api/v1/maps', 'not json', '1|nope')->assertStatus(401)
            ->assertExactJson(['error' => 'That access token is not valid. Sign in again and use a fresh one.']);
    }

    public function test_a_submission_answers_per_map_in_request_order(): void
    {
        // Zed is held under other bytes, so its facts are a conflict.
        $this->seedMap(self::ID, 'Zed 1.0', 'zed-1-0', ['source_hash' => 'other']);

        $response = $this->postJson_('/api/v1/maps', self::batch(
            ['map_name' => 'Zed 1.0'] + self::MAP,
            ['map_name' => 'Bad 1.0', 'slug' => 'x'] + self::MAP,
            ['map_name' => 'Alpha 1.0'] + self::MAP,
        ));

        $response->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame('{"format":"coilbox-hub-maps","version":1,"results":[{"map_name":"Zed 1.0","outcome":"conflict"},{"map_name":"Bad 1.0","outcome":"refused","said":"Unknown field: slug"},{"map_name":"Alpha 1.0","outcome":"stored"}]}', $response->getContent());
        $this->assertSame('user-1', DB::table('map')->where('map_name', 'Alpha 1.0')->value('submitted_by'));
        $this->assertFalse(DB::table('map')->where('map_name', 'Bad 1.0')->exists());
        $this->assertSame('src-comet', DB::table('map_source_conflict')->where('map_id', self::ID)->value('reported_source_hash'));
    }

    public function test_storing_facts_keeps_the_start_position_count_on_the_map(): void
    {
        $point = ['x' => 1, 'z' => 2];
        $this->postJson_('/api/v1/maps', self::batch(['points' => ['start' => [$point, $point, $point], 'metal' => [$point]]] + self::MAP))->assertOk();
        $this->assertSame(3, (int) DB::table('map')->where('map_name', self::MAP['map_name'])->value('start_positions'));

        // A newer reading of the archive replaces the points, and the count with them.
        $this->postJson_('/api/v1/maps', self::batch(['catalog_version' => 4, 'points' => ['start' => [$point]]] + self::MAP))->assertOk();
        $this->assertSame(1, (int) DB::table('map')->where('map_name', self::MAP['map_name'])->value('start_positions'));
    }

    public function test_a_batch_of_only_malformed_entries_never_reaches_the_database(): void
    {
        $token = $this->hubToken('user-1');
        $this->watchMapQueries();
        $response = $this->call('POST', '/api/v1/maps', [], [], [], $this->transformHeadersToServerVars(['Content-Type' => 'application/json', 'Authorization' => 'Bearer '.$token]), json_encode(self::batch(['width_elmos' => 0] + self::MAP)));

        $response->assertOk()->assertExactJson(['format' => 'coilbox-hub-maps', 'version' => 1, 'results' => [
            ['map_name' => 'Comet Catcher Remake 1.8', 'outcome' => 'refused', 'said' => '`width_elmos` is required and must be a positive integer.'],
        ]]);
        $this->assertSame([], $this->mapQueries());
    }

    public function test_a_body_past_the_byte_cap_is_a_413_and_bad_json_a_400(): void
    {
        $big = self::batch(['description' => str_repeat('é', 600000)] + self::MAP);
        $this->postJson_('/api/v1/maps', $big)->assertStatus(413)->assertExactJson(['error' => 'A request body may be at most 1048576 bytes.']);
        $this->postJson_('/api/v1/maps', '{nope')->assertStatus(400)->assertExactJson(['error' => 'The request body must be JSON.']);
    }

    public function test_have_answers_from_the_catalog(): void
    {
        $this->seedMap(self::ID, 'Comet Catcher Remake 1.8', 'comet', ['source_hash' => 'src-comet', 'catalog_version' => 2]);

        $this->postJson_('/api/v1/maps/have', ['keys' => [
            ['map_name' => 'Comet Catcher Remake 1.8', 'source_hash' => 'src-comet', 'catalog_version' => 3],
            ['map_name' => 'Other', 'source_hash' => 'h', 'catalog_version' => 1],
        ]])->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson([
            'format' => 'coilbox-hub-map-have', 'version' => 1, 'results' => [
                ['map_name' => 'Comet Catcher Remake 1.8', 'status' => 'changed'],
                ['map_name' => 'Other', 'status' => 'missing'],
            ],
        ]);

        $this->failQueriesOn('map');
        $this->postJson_('/api/v1/maps/have', ['keys' => [['map_name' => 'x', 'source_hash' => 'h', 'catalog_version' => 1]]])
            ->assertStatus(503)->assertExactJson(['error' => 'The map catalog could not be read just now.']);
    }

    public function test_lookup_needs_no_token_and_501_names_is_a_413_either_way(): void
    {
        $body = ['names' => array_map(fn (int $i) => 'Map '.$i, range(0, 500))];

        $this->watchMapQueries();
        $anonymous = $this->postJson_('/api/v1/maps/lookup', $body, null);
        $withToken = $this->postJson_('/api/v1/maps/lookup', $body, 'not-a-real-token');

        $anonymous->assertStatus(413);
        $withToken->assertStatus(413);
        $this->assertSame($anonymous->getContent(), $withToken->getContent());
        $this->assertSame([], $this->mapQueries());
    }

    public function test_lookup_asks_once_per_distinct_name_and_answers_every_position(): void
    {
        $this->seedMap(self::ID, 'A', 'a');
        $this->seedMapLicence();

        $response = $this->postJson_('/api/v1/maps/lookup', ['names' => ['A', 'B', 'A']], null);

        $response->assertOk()->assertJsonPath('format', 'coilbox-hub-map-lookup')->assertJsonPath('version', 1);
        $this->assertSame(['A', 'B', 'A'], array_column($response->json('results'), 'map_name'));
        $this->assertSame('a', $response->json('results.0.map.slug'));
        $this->assertNull($response->json('results.1.map'));
        $this->assertSame($response->json('results.0'), $response->json('results.2'));
        // An empty appearance stays an object on the way out.
        $this->assertStringContainsString('"appearance":{}', $response->getContent());
    }

    public function test_lookup_answers_null_for_a_map_that_is_not_listed(): void
    {
        $this->seedMap(self::ID, 'A', 'a', ['listed' => false]);

        $response = $this->postJson_('/api/v1/maps/lookup', ['names' => ['A']], null);

        $response->assertOk();
        $this->assertSame(['A'], array_column($response->json('results'), 'map_name'));
        $this->assertNull($response->json('results.0.map'));
    }

    public function test_by_slug_answers_the_name_and_the_lookup_entry_with_no_token(): void
    {
        $this->seedMap(self::ID, 'A', 'a-1a2b3c4d');
        $this->seedMapLicence();

        $response = $this->get('/api/v1/maps/by-slug/a-1a2b3c4d');

        $response->assertOk()->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertJsonPath('format', 'coilbox-hub-map-by-slug')->assertJsonPath('version', 1)
            ->assertJsonPath('slug', 'a-1a2b3c4d')->assertJsonPath('map_name', 'A')->assertJsonPath('map.slug', 'a-1a2b3c4d');
        $this->assertStringContainsString('"appearance":{}', $response->getContent());
    }

    public function test_by_slug_answers_null_for_an_unknown_slug(): void
    {
        $this->get('/api/v1/maps/by-slug/nope')->assertOk()
            ->assertExactJson(['format' => 'coilbox-hub-map-by-slug', 'version' => 1, 'slug' => 'nope', 'map_name' => null, 'map' => null]);
    }

    public function test_by_slug_answers_null_for_a_map_that_is_not_listed(): void
    {
        $this->seedMap(self::ID, 'A', 'a', ['listed' => false]);

        $this->get('/api/v1/maps/by-slug/a')->assertOk()
            ->assertExactJson(['format' => 'coilbox-hub-map-by-slug', 'version' => 1, 'slug' => 'a', 'map_name' => null, 'map' => null]);
    }

    public function test_by_slug_fails_loudly_when_the_catalog_cannot_be_read(): void
    {
        $this->failQueriesOn('map');

        $this->get('/api/v1/maps/by-slug/a')->assertStatus(503)->assertExactJson(['error' => 'The map catalog could not be read just now.']);
    }

    public function test_map_packs_list_and_fail_loudly(): void
    {
        $pack = '00000000-0000-4000-8000-0000000000bb';
        DB::table('map_pack')->insert(['id' => $pack, 'title' => 'BAR', 'blurb' => null, 'featured_at' => '2026-01-01 00:00:00.000000', 'created_at' => '2026-01-01 00:00:00.000000']);
        $this->seedMap(self::ID, 'Isis 1.3', 'isis-1-3');
        DB::table('map_pack_map')->insert(['pack_id' => $pack, 'map_name' => 'Isis 1.3', 'position' => 0]);

        $this->get('/api/v1/map-packs')->assertOk()
            ->assertHeader('Cache-Control', 'max-age=60, public, s-maxage=60')
            ->assertExactJson(['format' => 'coilbox-hub-map-packs', 'version' => 1, 'packs' => [
                ['id' => $pack, 'title' => 'BAR', 'featured' => true, 'maps' => [['id' => 'Isis 1.3', 'title' => 'Isis 1.3', 'download' => ['kind' => 'map', 'springName' => 'Isis 1.3']]]],
            ]]);

        $this->failQueriesOn('map_pack_map');
        $this->get('/api/v1/map-packs')->assertStatus(503)->assertExactJson(['error' => 'The map packs could not be read just now.']);
    }

    public function test_a_preflight_is_answered(): void
    {
        $this->call('OPTIONS', '/api/v1/maps/lookup')->assertNoContent()->assertHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
    }

    public function test_the_downloaded_ping_is_a_204_and_counts_the_map(): void
    {
        $this->seedMap(self::ID, 'Comet Catcher Remake 1.8', 'comet');

        $response = $this->postJson_('/api/v1/maps/downloaded', ['name' => 'Comet Catcher Remake 1.8'], null);

        $response->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
        $this->assertSame(1, (int) DB::table('download_day')->where('kind', 'map')->where('target_id', 'aaaaaaaa-0000-0000-0000-000000000001')->value('count'));
    }

    public function test_the_downloaded_ping_is_a_404_for_a_map_that_does_not_exist(): void
    {
        $this->postJson_('/api/v1/maps/downloaded', ['name' => 'Nope'], null)
            ->assertNotFound()->assertExactJson(['error' => 'No such map.'])->assertHeader('Access-Control-Allow-Origin', '*');
    }

    public function test_the_downloaded_ping_is_a_404_when_the_catalog_cannot_be_read(): void
    {
        $this->failQueriesOn('map');

        $this->postJson_('/api/v1/maps/downloaded', ['name' => 'Nope'], null)->assertNotFound()->assertExactJson(['error' => 'No such map.']);
    }

    public function test_the_downloaded_ping_refuses_a_body_that_is_not_json_or_has_no_usable_name(): void
    {
        $this->watchMapQueries();
        $this->postJson_('/api/v1/maps/downloaded', 'not json', null)
            ->assertStatus(400)->assertExactJson(['error' => 'The request body must be JSON.'])->assertHeader('Access-Control-Allow-Origin', '*');
        foreach ([[], ['name' => ''], ['name' => 5], ['name' => str_repeat('a', 257)], 'null', '[]'] as $body) {
            $this->postJson_('/api/v1/maps/downloaded', $body, null)->assertStatus(400);
        }
        $this->assertSame([], $this->mapQueries());
    }

    public function test_the_downloaded_ping_answers_a_preflight(): void
    {
        $this->call('OPTIONS', '/api/v1/maps/downloaded')->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
    }
}
