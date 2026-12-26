<?php

namespace Tests\Feature\Mirrors;

use App\Domain\Mirrors\B64;
use App\Domain\Mirrors\Signing;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;
use Tests\Unit\Mirrors\MirrorFixtures;

/** `POST /api/v1/uploads` and `GET /api/v1/uploads/{id}`, against the hub's database. */
class UploadApiTest extends TestCase
{
    use MirrorFixtures;
    use RefreshDatabase;

    private const USER = '11111111-1111-1111-1111-111111111111';

    private const OTHER = '33333333-3333-3333-3333-333333333333';

    private const ID = '22222222-2222-2222-2222-222222222222';

    private const GAME = 'bbbbbbbb-0000-4000-8000-000000000001';

    private ?string $token = null;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.mirrors.secret_key' => self::fixtureKeys()['hub_secret_key'],
            'hub.mirrors.next_secret_key' => '',
            'hub.mirrors.token_window' => 300,
            'hub.mirrors.reservation' => 86400,
            'app.url' => 'https://hub.test',
        ]);
        DB::table('mirror')->insert([
            'id' => 'jj-darkstars', 'name' => 'jj.darkstars.co.uk', 'base_url' => 'https://jj.test',
            'public_key' => self::fixtureKeys()['mirror_public_key'], 'enabled' => true, 'healthy' => true,
            'created_at' => '2026-11-17 12:00:00.000000',
        ]);
    }

    /** @return array<string, string> */
    private function auth(): array
    {
        $this->token ??= $this->hubToken(self::USER);

        return ['HTTP_AUTHORIZATION' => 'Bearer '.$this->token, 'CONTENT_TYPE' => 'application/json'];
    }

    /** @return array<string, mixed> */
    private function facts(array $overrides = []): array
    {
        return $overrides + [
            'sha256' => str_repeat('a', 64),
            'size' => 43,
            'filename' => 'New Map (v1.0) é.sd7',
            'kind' => 'map',
            'internal_name' => 'New Map 1.0',
            'version' => '1.0',
            'shortname' => null,
            'author' => 'someone',
            'description' => null,
        ];
    }

    /** The hub has the facts of the map the default upload is for. */
    private function map(string $name = 'New Map 1.0', string $slug = 'new-map-1-0'): void
    {
        DB::table('map')->insert([
            'id' => 'aaaaaaaa-0000-4000-8000-000000000001', 'map_name' => $name, 'slug' => $slug, 'width_elmos' => 6144, 'height_elmos' => 6144,
            'world_height_min' => -10.0, 'world_height_max' => 300.0, 'appearance' => '{}', 'curated_tags' => '[]', 'source_hash' => 'h',
            'source_archive' => $name, 'catalog_version' => 1, 'facts_digest' => 'd',
            'seen_at' => '2026-10-01 10:00:00.000000', 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000',
        ]);
    }

    private function game(?string $owner = self::USER): void
    {
        DB::table('game')->insert([
            'id' => self::GAME, 'shortname' => 'BA', 'display_name' => 'Balanced Annihilation', 'links' => '[]', 'conquest_factions' => '[]',
            'owner_user_id' => $owner, 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000',
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function archive(array $overrides = []): void
    {
        $filename = $overrides['filename'] ?? 'a.sd7';
        DB::table('archive')->insert($overrides + [
            'id' => self::ID, 'sha256' => str_repeat('b', 64), 'filename' => $filename, 'filename_lower' => mb_strtolower($filename),
            'kind' => 'map', 'internal_name' => 'New Map 1.0', 'version' => '0.9', 'shortname' => null, 'author' => null,
            'description' => null, 'size' => 43, 'uploader' => self::OTHER, 'state' => 'listed', 'game_id' => null,
            'upload_mirror_id' => 'jj-darkstars', 'reserved_until' => null, 'listed_at' => '2026-11-18 10:00:00.000000',
            'created_at' => '2026-11-18 09:00:00.000000', 'updated_at' => '2026-11-18 10:00:00.000000',
        ]);
    }

    private function send(array $facts): TestResponse
    {
        return $this->call('POST', '/api/v1/uploads', [], [], [], $this->auth(), json_encode($facts));
    }

    public function test_created_upload_returns_a_token_the_fixture_hub_key_verifies(): void
    {
        $this->map();
        Carbon::setTestNow(Carbon::createFromTimestamp(1794790000));

        $response = $this->send($this->facts());

        $id = $response->json('upload.id');
        $response->assertStatus(201)
            ->assertJsonPath('upload.state', 'uploading')
            ->assertJsonPath('upload.mirror', 'jj-darkstars')
            ->assertJsonPath('upload.upload_url', 'https://jj.test/upload.php')
            ->assertJsonPath('upload.limits_url', 'https://jj.test/limits.php')
            ->assertJsonPath('upload.start_by', 1794790300);
        $this->assertSame(1794790000 + 86400, $response->json('upload.reserved_until'));
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $response->assertHeader('Access-Control-Allow-Origin', '*');

        [$payloadB64, $sigB64] = explode('.', $response->json('upload.token'));
        $payloadBytes = B64::decode($payloadB64);
        $this->assertTrue(Signing::verify(Signing::CTX_TOKEN, $payloadBytes, B64::decode($sigB64), B64::decode(self::fixtureKeys()['hub_public_key'])));
        $payload = json_decode($payloadBytes, true);
        $this->assertSame('jj-darkstars', $payload['mirror']);
        $this->assertSame($id, $payload['upload']);
        $this->assertSame(str_repeat('a', 64), $payload['sha256']);
        $this->assertSame(43, $payload['size']);
        $this->assertSame('New Map (v1.0) é.sd7', $payload['filename']);
        $this->assertSame('map', $payload['kind']);
        $this->assertSame(1794790300, $payload['start_by']);

        $row = DB::table('archive')->where('id', $id)->first();
        $this->assertSame('uploading', $row->state);
        $this->assertSame(self::USER, $row->uploader);
        $this->assertSame('new map (v1.0) é.sd7', $row->filename_lower);

        Carbon::setTestNow();
    }

    public function test_reissued_upload_is_200(): void
    {
        $this->map();
        $id = $this->send($this->facts())->assertStatus(201)->json('upload.id');

        $this->send($this->facts())->assertStatus(200)->assertJsonPath('upload.id', $id);

        $this->assertSame(1, DB::table('archive')->count());
    }

    public function test_a_moderator_uploads_a_game_they_do_not_own(): void
    {
        $this->game(self::OTHER);
        $this->hubToken(self::USER);
        DB::table('user_capability')->insert(['user_id' => self::USER, 'capability' => 'can_moderate', 'granted_at' => '2026-01-01 00:00:00.000000']);

        $this->send($this->facts(['kind' => 'game', 'shortname' => 'BA', 'internal_name' => 'BA 1', 'version' => '1', 'filename' => 'ba.sdz']))
            ->assertStatus(201);

        $this->assertSame(self::GAME, DB::table('archive')->value('game_id'));
    }

    public function test_a_moderator_who_must_enter_a_code_is_treated_as_a_stranger(): void
    {
        $this->game(self::OTHER);
        $this->hubToken(self::USER);
        DB::table('user_capability')->insert(['user_id' => self::USER, 'capability' => 'can_moderate', 'granted_at' => '2026-01-01 00:00:00.000000']);
        DB::table('auth_factor')->insert([
            'id' => 'f0000000-0000-4000-8000-000000000001', 'user_id' => self::USER, 'friendly_name' => 'Phone', 'secret' => 'x',
            'status' => 'verified', 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000',
        ]);

        $this->send($this->facts(['kind' => 'game', 'shortname' => 'BA', 'internal_name' => 'BA 1', 'version' => '1', 'filename' => 'ba.sdz']))
            ->assertStatus(403)->assertJsonPath('reason', 'not_owner');

        $this->assertSame(0, DB::table('archive')->count());
    }

    public function test_duplicate_is_409_with_the_check_and_a_map_page_url_when_listed(): void
    {
        $this->map();
        $this->archive(['sha256' => str_repeat('a', 64)]);

        $url = $this->send($this->facts())->assertStatus(409)
            ->assertJsonPath('reason', 'duplicate')
            ->assertJsonPath('duplicate.check', 'sha256')
            ->assertJsonPath('duplicate.filename', 'a.sd7')
            ->assertJsonPath('duplicate.kind', 'map')
            ->assertJsonPath('duplicate.state', 'listed')
            ->assertJsonPath('duplicate.url', 'https://hub.test/map/new-map-1-0')
            ->json('duplicate.url');

        $this->get($url)->assertOk();
    }

    public function test_an_archive_that_is_not_listed_has_no_url(): void
    {
        $this->map();
        $this->archive(['state' => 'uploading', 'listed_at' => null, 'reserved_until' => '2099-01-01 00:00:00.000000', 'filename' => 'NEW MAP (V1.0) É.SD7']);

        $this->send($this->facts())->assertStatus(409)
            ->assertJsonPath('duplicate.check', 'filename')
            ->assertJsonPath('duplicate.state', 'uploading')
            ->assertJsonPath('duplicate.url', null);
    }

    public function test_a_duplicate_of_a_listed_game_links_the_game_page(): void
    {
        $this->game();
        $this->archive([
            'kind' => 'game', 'internal_name' => 'BA 1', 'version' => '1', 'shortname' => 'BA', 'game_id' => self::GAME, 'filename' => 'g.sdz',
        ]);

        $this->send($this->facts(['kind' => 'game', 'shortname' => 'BA', 'internal_name' => 'BA 1', 'version' => '1', 'filename' => 'ba.sdz']))
            ->assertStatus(409)
            ->assertJsonPath('duplicate.check', 'name_version')
            ->assertJsonPath('duplicate.url', 'https://hub.test/games/BA');
    }

    public function test_a_listed_duplicate_with_no_map_row_has_a_null_url(): void
    {
        $this->map();
        $this->archive(['sha256' => str_repeat('a', 64), 'internal_name' => 'Gone']);

        $this->send($this->facts())->assertStatus(409)->assertJsonPath('duplicate.url', null);
    }

    public function test_not_owner_403_unknown_game_422_no_mirror_503(): void
    {
        $this->map();
        $game = $this->facts(['kind' => 'game', 'shortname' => 'BA']);

        $this->send($game)->assertStatus(422)->assertJsonPath('reason', 'unknown_game')
            ->assertJsonPath('error', 'The hub does not know a game called "BA".');

        $this->game(self::OTHER);
        $this->send($game)->assertStatus(403)->assertJsonPath('reason', 'not_owner')
            ->assertJsonPath('error', 'You do not own the game "BA".');

        DB::table('mirror')->update(['healthy' => false]);
        $this->send($this->facts())->assertStatus(503)->assertJsonPath('reason', 'no_mirror');
    }

    public function test_unknown_map_is_422(): void
    {
        $facts = $this->facts();

        $this->send($facts)->assertStatus(422)->assertJsonPath('reason', 'unknown_map')
            ->assertJsonPath('error', 'The hub has no facts for the map "'.$facts['internal_name'].'". Send the map to the hub first.');
    }

    public function test_invalid_facts_are_400_and_nothing_is_reserved(): void
    {
        $this->map();

        $this->send($this->facts(['sha256' => 'nope']))->assertStatus(400)->assertJsonPath('reason', 'bad_request');
        $this->call('POST', '/api/v1/uploads', [], [], [], $this->auth(), 'not json')->assertStatus(400);

        $this->assertSame(0, DB::table('archive')->count());
    }

    public function test_an_oversized_body_is_413(): void
    {
        $this->map();

        $this->send($this->facts(['description' => str_repeat('x', 17000)]))->assertStatus(413);

        $this->assertSame(0, DB::table('archive')->count());
    }

    public function test_no_bearer_is_401_and_nothing_reserved(): void
    {
        $this->map();

        $this->postJson('/api/v1/uploads', $this->facts())->assertStatus(401);
        $this->getJson('/api/v1/uploads/'.self::ID)->assertStatus(401);

        $this->assertSame(0, DB::table('archive')->count());
    }

    public function test_missing_hub_key_is_503_before_anything_is_reserved(): void
    {
        config(['hub.mirrors.secret_key' => '']);
        $this->map();

        $this->send($this->facts())->assertStatus(503)->assertJsonPath('reason', 'not_configured');

        $this->assertSame(0, DB::table('archive')->count());
    }

    public function test_the_database_failing_is_503(): void
    {
        $this->map();
        $this->auth();
        // The caller's token is checked in the database too, so only the archive table fails.
        DB::beforeExecuting(function (string $query, array $bindings, $connection) {
            if (str_contains($query, 'archive')) {
                throw new QueryException($connection->getName(), $query, $bindings, new \PDOException('archive is down'));
            }
        });

        $this->send($this->facts())->assertStatus(503);
    }

    public function test_status_of_someone_elses_upload_is_404(): void
    {
        $this->archive();

        $this->getJson('/api/v1/uploads/'.self::ID, ['Authorization' => $this->auth()['HTTP_AUTHORIZATION']])->assertStatus(404);
    }

    public function test_a_malformed_upload_id_is_404(): void
    {
        $this->getJson('/api/v1/uploads/not-a-uuid', ['Authorization' => $this->auth()['HTTP_AUTHORIZATION']])->assertStatus(404);
    }

    public function test_status_returns_state_and_is_not_cached(): void
    {
        $this->archive(['uploader' => self::USER, 'filename' => 'a.sd7']);
        $this->auth();

        $response = $this->getJson('/api/v1/uploads/'.self::ID, ['Authorization' => $this->auth()['HTTP_AUTHORIZATION']]);

        $response->assertOk()->assertExactJson(['upload' => [
            'id' => self::ID, 'state' => 'listed', 'filename' => 'a.sd7', 'kind' => 'map', 'reserved_until' => null,
        ]]);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
    }
}
