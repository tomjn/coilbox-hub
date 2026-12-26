<?php

namespace Tests\Feature\Gallery;

use App\Domain\Container\Container;
use App\Domain\Gallery\ItemWrites;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\SeedsGalleryRows;
use Tests\TestCase;

/**
 * The desktop app's `/api/v1/items` and `/api/v1/profile`, plus `/i/{id}` and
 * `/export`. The profile cases are ported from `app/api/v1/profile/route.test.ts`.
 */
class ItemsApiTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGalleryRows;

    private const USER = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';

    private const ID = '11111111-1111-1111-1111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
    }

    private function summary(string $id = self::ID): array
    {
        return [
            'id' => $id,
            'kind' => 'preset',
            'mode' => null,
            'title' => 'Example',
            'description' => '',
            'game_name' => 'Beyond All Reason',
            'game_key' => null,
            'map_name' => null,
            'tags' => ['eco'],
            'author_name' => 'Someone',
            'author_id' => self::USER,
            'created_at' => '2026-01-01T00:00:00+00:00',
            'featured_at' => null,
        ];
    }

    /** Adds the item {@see summary()} describes, and any more of the same shape. */
    private function seedSummarised(string $id = self::ID, array $over = []): string
    {
        return $this->galleryItem($over + [
            'id' => $id, 'title' => 'Example', 'game_name' => 'Beyond All Reason', 'tags' => ['eco'], 'author_name' => 'Someone',
            'author_id' => self::USER, 'created_at' => '2026-01-01 00:00:00.000000', 'updated_at' => '2026-01-01 00:00:00.000000',
        ]);
    }

    private function bearer(): array
    {
        return ['HTTP_AUTHORIZATION' => 'Bearer '.$this->hubToken(self::USER), 'CONTENT_TYPE' => 'application/json'];
    }

    private function postRaw(string $uri, string $body, array $server)
    {
        return $this->call('POST', $uri, [], [], [], $server, $body);
    }

    private function presetCode(): string
    {
        return Container::encodeCode('preset', Container::SUPPORTED_KIND_VERSIONS['preset'], (object) [
            'gameName' => 'Beyond All Reason',
            'mapName' => 'Comet Catcher Remake',
            'startPosType' => 2,
            'modOptionValues' => new \stdClass,
            'participants' => [],
        ]);
    }

    public function test_the_list_answers_200_with_the_format_marker_paging_and_a_cache_header(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->seedSummarised(sprintf('11111111-1111-1111-1111-%012d', $i), ['created_at' => sprintf('2026-01-01 00:00:%02d.000000', $i)]);
        }

        $response = $this->getJson('/api/v1/items?page=1');

        $response->assertOk();
        $response->assertExactJson([
            'format' => 'coilbox-hub-items',
            'version' => 1,
            'page' => 1,
            'page_size' => 24,
            'total' => 30,
            'items' => array_map(
                fn (int $i) => ['id' => sprintf('11111111-1111-1111-1111-%012d', $i), 'created_at' => sprintf('2026-01-01T00:00:%02d+00:00', $i)] + $this->summary(),
                range(30, 7),
            ),
        ]);
        $this->assertStringContainsString('public', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=60', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('s-maxage=60', $response->headers->get('Cache-Control'));
        $this->assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_an_unknown_query_parameter_is_a_400_and_never_reaches_the_database(): void
    {
        DB::enableQueryLog();

        $response = $this->getJson('/api/v1/items?orderBy=title');

        $response->assertStatus(400);
        $response->assertExactJson(['error' => 'Unknown query parameter: orderBy']);
        $this->assertSame([], DB::getQueryLog());
    }

    public function test_a_range_past_the_last_row_is_an_empty_page_with_the_real_total(): void
    {
        for ($i = 1; $i <= 4; $i++) {
            $this->seedSummarised(sprintf('11111111-1111-1111-1111-%012d', $i));
        }

        $response = $this->getJson('/api/v1/items?page=9');

        $response->assertOk();
        $response->assertJsonPath('items', []);
        $response->assertJsonPath('total', 4);
        $response->assertJsonPath('page', 9);
    }

    public function test_one_item_carries_a_container_url_rather_than_the_container(): void
    {
        $this->seedSummarised();

        $response = $this->getJson('/api/v1/items/'.self::ID);

        $response->assertOk();
        $response->assertJsonPath('format', 'coilbox-hub-item');
        $response->assertJsonPath('version', 1);
        $response->assertJsonPath('item.id', self::ID);
        $response->assertJsonPath('item.container_url', 'https://hub.test/i/'.self::ID);
        $response->assertJsonMissingPath('item.container');
    }

    public function test_an_unknown_item_is_a_404(): void
    {
        $response = $this->getJson('/api/v1/items/'.self::ID);

        $response->assertNotFound();
        $response->assertExactJson(['error' => 'No such item.']);
    }

    public function test_publishing_without_a_token_is_a_401(): void
    {
        $response = $this->postJson('/api/v1/items', ['code' => $this->presetCode(), 'title' => 'T']);

        $response->assertUnauthorized();
        $this->assertStringContainsString('Authorization: Bearer', $response->json('error'));
        $this->assertSame(0, DB::table('item')->count());
    }

    public function test_publishing_a_body_that_is_not_json_is_a_400(): void
    {
        $response = $this->postRaw('/api/v1/items', 'this is not json', $this->bearer());

        $response->assertStatus(400);
        $response->assertExactJson(['error' => 'The request body must be JSON.']);
    }

    public function test_publishing_a_good_code_is_a_201_with_a_container_url_ending_in_the_item_id(): void
    {
        $response = $this->postRaw('/api/v1/items', json_encode(['code' => $this->presetCode(), 'title' => 'Example']), $this->bearer());

        $response->assertStatus(201);
        $response->assertJsonPath('format', 'coilbox-hub-item');
        $id = $response->json('item.id');
        $this->assertStringEndsWith('/i/'.$id, $response->json('item.container_url'));
        $this->assertSame(1, DB::table('item')->count());
        $this->assertSame(self::USER, DB::table('item')->where('id', $id)->value('author_id'));
    }

    public function test_publishing_a_bad_code_is_a_422(): void
    {
        $response = $this->postRaw('/api/v1/items', json_encode(['code' => 'not-a-coilbox-code', 'title' => 'Example']), $this->bearer());

        $response->assertStatus(422);
        $this->assertStringContainsString('not something Coilbox made', $response->json('error'));
    }

    public function test_publishing_an_empty_compound_part_is_a_422_and_writes_no_row(): void
    {
        $code = Container::encodeCode('module', Container::SUPPORTED_KIND_VERSIONS['module'], (object) [
            'name' => 'Nothing',
            'packId' => 'coilbox-parts',
            'rootPieceId' => 'root',
            'pieces' => [(object) ['id' => 'root', 'name' => 'base'], (object) ['id' => 'p1', 'name' => 'flare', 'parentId' => 'root']],
            'game' => null,
        ]);

        $response = $this->postRaw('/api/v1/items', json_encode(['code' => $code, 'title' => 'Example']), $this->bearer());

        $response->assertStatus(422);
        $this->assertSame('This compound part has nothing in it. Add a lego part, a shape or your own mesh before you share it.', $response->json('error'));
        $this->assertSame(0, DB::table('item')->count());
    }

    public function test_publishing_past_the_rate_limit_is_a_429(): void
    {
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        for ($i = 0; $i < ItemWrites::PUBLISH_PER_HOUR; $i++) {
            $this->seedSummarised(sprintf('44444444-4444-4444-8444-%012d', $i), ['created_at' => $now]);
            RateLimiter::hit(ItemWrites::publishKey(self::USER), 3600);
        }

        $response = $this->postRaw('/api/v1/items', json_encode(['code' => $this->presetCode(), 'title' => 'Example']), $this->bearer());

        $response->assertStatus(429);
        $this->assertSame('Could not publish it: Too many published in the last hour. Try again later.', $response->json('error'));
    }

    public function test_the_import_ping_is_a_204_and_counts_a_live_item(): void
    {
        $this->seedSummarised();

        $response = $this->postJson('/api/v1/items/'.self::ID.'/imported');

        $response->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
        $this->assertSame(1, (int) DB::table('download_day')->where('kind', 'item')->where('target_id', self::ID)->value('count'));
    }

    public function test_the_import_ping_is_a_404_when_the_database_fails(): void
    {
        $this->withBrokenDatabase(fn () => $this->postJson('/api/v1/items/'.self::ID.'/imported')->assertNotFound()->assertExactJson(['error' => 'No such item.']));
    }

    public function test_the_import_ping_answers_a_preflight(): void
    {
        $this->options('/api/v1/items/'.self::ID.'/imported')->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
    }

    public function test_the_import_ping_is_a_404_for_an_item_that_is_gone(): void
    {
        $response = $this->postJson('/api/v1/items/'.self::ID.'/imported');

        $response->assertNotFound();
        $response->assertExactJson(['error' => 'No such item.']);
    }

    public function test_the_raw_container_keeps_an_empty_object_as_an_empty_object(): void
    {
        $this->seedSummarised(over: ['container' => '{"a": {}}']);

        $response = $this->get('/i/'.self::ID);

        $response->assertOk();
        $this->assertSame('{"a":{}}', $response->getContent());
        $this->assertStringContainsString('application/json', $response->headers->get('Content-Type'));
    }

    public function test_an_unknown_container_is_a_404(): void
    {
        $this->get('/i/'.self::ID)->assertNotFound();
    }

    public function test_the_export_lists_every_item_with_its_container_and_a_content_disposition(): void
    {
        $this->seedSummarised(over: ['container' => '{"a": {}}']);

        $response = $this->get('/export');

        $response->assertOk();
        $this->assertSame('inline; filename="coilbox-hub.json"', $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('application/json', $response->headers->get('Content-Type'));
        $this->assertSame(
            '{"format":"coilbox-hub-export","version":1,"count":1,"items":[{"id":"'.self::ID.'","kind":"preset","mode":null,"title":"Example","description":"","game_name":"Beyond All Reason","game_key":null,"map_name":null,"tags":["eco"],"container":{"a":{}},"author_name":"Someone","created_at":"2026-01-01T00:00:00+00:00","updated_at":"2026-01-01T00:00:00+00:00"}]}',
            $response->getContent(),
        );
    }

    public function test_the_profile_answers_with_the_display_name_uncacheable_by_anything_shared(): void
    {
        $token = $this->hubToken(self::USER);
        DB::table('profile')->updateOrInsert(['user_id' => self::USER], ['display_name' => 'Tom', 'created_at' => '2026-01-01 00:00:00.000000', 'updated_at' => '2026-01-01 00:00:00.000000']);

        $response = $this->getJson('/api/v1/profile', ['Authorization' => 'Bearer '.$token]);

        $response->assertOk();
        $response->assertExactJson(['display_name' => 'Tom', 'can_upload_engines' => false, 'can_seed_replays' => false]);
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_a_missing_token_is_a_401_that_tells_the_client_what_to_send(): void
    {
        $response = $this->getJson('/api/v1/profile');

        $response->assertUnauthorized();
        $this->assertStringContainsString('Authorization: Bearer', $response->json('error'));
    }

    public function test_an_invalid_token_is_a_401(): void
    {
        $response = $this->getJson('/api/v1/profile', ['Authorization' => 'Bearer 1|bad-token']);

        $response->assertUnauthorized();
        $this->assertStringContainsString('not valid', $response->json('error'));
    }

    public function test_the_profile_answers_the_cors_preflight(): void
    {
        $this->call('OPTIONS', '/api/v1/profile')->assertStatus(204);
    }
}
