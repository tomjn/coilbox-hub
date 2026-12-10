<?php

namespace Tests\Feature\Assets;

use App\Domain\Assets\StagedObjects;
use App\Domain\Assets\Upload;
use App\Support\HubCache;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tests\Unit\Assets\ImageAndCapsTest;

/**
 * The asset routes end to end against the database and the staged disk.
 * Ported from `app/api/v1/assets/upload/route.test.ts`, `app/assets/staged/[...path]/route.test.ts`
 * and `app/assets/games/[shortname]/[kind]/[hash]/route.test.ts`.
 */
class AssetRoutesTest extends TestCase
{
    use RefreshDatabase;

    private const USER = '11111111-1111-1111-1111-111111111111';

    private const GAME = '00000000-0000-4000-8000-0000000000aa';

    private ?string $token = null;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.asset_cdn_base' => null,
            'app.url' => 'https://hub.test',
        ]);
        Storage::fake('staged');
    }

    private function token(): string
    {
        return $this->token ??= $this->hubToken(self::USER);
    }

    private function grant(string ...$capabilities): void
    {
        foreach ($capabilities as $capability) {
            DB::table('user_capability')->insert(['user_id' => self::USER, 'capability' => $capability, 'granted_at' => '2026-01-01 00:00:00.000000']);
        }
    }

    /** @param array<string, mixed> $over */
    private function asset(array $over = []): array
    {
        $row = $this->assetRow($over);
        DB::table('asset')->insert($row);

        return $row;
    }

    /** A row for the `asset` table, not yet inserted. @param array<string, mixed> $over */
    private function assetRow(array $over = []): array
    {
        return [
            'id' => (string) Str::uuid(), 'game' => 'BYAR', 'unit_name' => 'armsolar', 'map_name' => null, 'variant' => 'buildpic',
            'source_hash' => 'raw-old', 'hash' => 'old', 'encode_profile' => 'webp-lossless-256', 'path' => 'units/BYAR/buildpic/old.webp',
            'origin' => 'extracted', 'tier' => 'bucket', 'mime' => 'image/webp', 'bytes' => 40, 'width' => 128, 'height' => 128,
            'map_width' => null, 'map_height' => null, 'source_archive' => 'byar_1.1.sdz', 'seen_at' => '2026-09-01 10:00:00.000000',
            'promoted_at' => null, 'uploaded_by' => 'someone', 'moderation' => 'approved', 'approval_source' => 'moderator',
            'created_at' => '2026-09-01 10:00:00.000000', 'updated_at' => '2026-09-01 10:00:00.000000', 'world_height_min' => null,
            'world_height_max' => null, 'rejection_kind' => null, 'blob_path' => null, 'blob_path_tier' => null,
            'bytes_missing_at' => null, 'faction_key' => null, ...$over,
        ];
    }

    /** @param array<string, mixed> $over */
    private function game(array $over = []): void
    {
        DB::table('game')->insert(['id' => self::GAME, 'shortname' => 'BYAR', 'links' => '[]', 'conquest_factions' => '[]', 'created_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u'), ...$over]);
    }

    private function declaration(array $over = []): string
    {
        return json_encode([...[
            'keyed_on' => 'unit', 'game' => 'BYAR', 'unit_name' => 'armsolar', 'variant' => 'buildpic',
            'source_hash' => 'raw-abc', 'encode_profile' => 'webp-lossless-256', 'origin' => 'extracted',
            'mime' => 'image/webp', 'bytes' => 40, 'source_archive' => 'byar_1.2.sdz',
        ], ...$over]);
    }

    private function upload(?string $declaration = null, ?string $bytes = null, array $headers = [])
    {
        $bytes ??= ImageAndCapsTest::webp(128, 128, true);
        $file = UploadedFile::fake()->createWithContent('buildpic.webp', $bytes);

        return $this->withHeaders(['Authorization' => 'Bearer '.$this->token(), ...$headers])
            ->post('/api/v1/assets/upload', ['asset' => $declaration ?? $this->declaration(['bytes' => strlen($bytes)]), 'file' => $file]);
    }

    /** Makes every query that reads or writes the table fail, while sign in and the other tables keep working. */
    private function failQueriesOn(string $table): void
    {
        DB::listen(function ($query) use ($table) {
            if (preg_match('/(from|into|update)\s+["`]'.$table.'["`]/i', $query->sql) === 1) {
                throw new QueryException($query->connectionName, $query->sql, $query->bindings, new \PDOException('down'));
            }
        });
    }

    private function stagedPath(?string $bytes = null): string
    {
        return 'units/BYAR/buildpic/'.hash('sha256', $bytes ?? ImageAndCapsTest::webp(128, 128, true)).'.webp';
    }

    public function test_an_upload_is_stored_written_and_answered_pending_with_no_path(): void
    {
        $bytes = ImageAndCapsTest::webp(128, 128, true);
        $hash = hash('sha256', $bytes);

        $response = $this->upload(null, $bytes, ['X-Real-IP' => '203.0.113.7']);

        $response->assertStatus(201)
            ->assertExactJson(['format' => 'coilbox-hub-asset-upload', 'version' => 1, 'moderation' => 'pending'])
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Access-Control-Allow-Origin', '*');

        $path = 'units/BYAR/buildpic/'.$hash.'.webp';
        $this->assertSame($bytes, StagedObjects::download($path));

        $row = DB::table('asset')->sole();
        $this->assertSame(['pending', null, 128, 128, $hash, $path], [$row->moderation, $row->approval_source, $row->width, $row->height, $row->hash, $row->path]);
        // The socket address is kept, not the header an uploader can set.
        $this->assertSame('127.0.0.1', DB::table('asset_upload_ip')->where('asset_id', $row->id)->value('ip'));
    }

    public function test_bytes_already_in_the_bucket_are_reused(): void
    {
        StagedObjects::upload($this->stagedPath(), 'already there', 'image/webp', false);

        $this->upload()->assertStatus(201);
        $this->assertSame('already there', StagedObjects::download($this->stagedPath()));
        $this->assertSame(1, DB::table('asset')->count());
    }

    public function test_a_row_that_cannot_be_written_is_a_503(): void
    {
        // The database refuses a picture at a path whose object is being deleted.
        DB::table('staged_object_deletion')->insert(['path' => $this->stagedPath(), 'reserved_at' => now('UTC')->format('Y-m-d H:i:s.u')]);

        $this->upload()->assertStatus(503)->assertExactJson(['error' => 'The asset was uploaded but its record could not be written.']);
        $this->assertSame(0, DB::table('asset')->count());
    }

    public function test_an_uploader_who_skips_the_queue_publishes_as_a_bypass_and_records_no_address(): void
    {
        $this->grant('can_moderate');
        $this->upload(null, null, ['X-Real-IP' => '203.0.113.7'])->assertStatus(201)->assertJson(['moderation' => 'approved']);

        $row = DB::table('asset')->sole();
        $this->assertSame(['approved', 'bypass'], [$row->moderation, $row->approval_source]);
        $this->assertSame(0, DB::table('asset_upload_ip')->count());
    }

    /** How many times a page cached under the `assets` tag is read, over an upload. */
    private function readsAroundAnUpload(callable $upload): int
    {
        $reads = 0;
        $page = function () use (&$reads) {
            return HubCache::remember('test:page', [HubCache::ASSETS], HubCache::WEEKS, function () use (&$reads) {
                return ++$reads;
            });
        };
        $page();
        $upload();
        $page();

        return $reads;
    }

    public function test_an_upload_that_skips_the_queue_refreshes_the_pages_that_draw_pictures(): void
    {
        $this->grant('can_moderate');
        $this->assertSame(2, $this->readsAroundAnUpload(fn () => $this->upload()->assertStatus(201)));
    }

    public function test_a_pending_upload_refreshes_the_pages_so_they_say_it_awaits_approval(): void
    {
        $this->assertSame(2, $this->readsAroundAnUpload(fn () => $this->upload()->assertStatus(201)));
    }

    public function test_the_games_owner_publishes_its_pictures_as_a_bypass(): void
    {
        $this->game(['owner_user_id' => self::USER]);
        $this->upload()->assertStatus(201)->assertJson(['moderation' => 'approved']);

        $row = DB::table('asset')->sole();
        $this->assertSame(['approved', 'bypass'], [$row->moderation, $row->approval_source]);
    }

    public function test_somebody_who_does_not_own_the_game_waits_for_a_moderator(): void
    {
        $this->hubToken('22222222-2222-2222-2222-222222222222');
        $this->game(['owner_user_id' => '22222222-2222-2222-2222-222222222222']);
        $this->upload()->assertStatus(201)->assertJson(['moderation' => 'pending']);
    }

    public function test_a_map_picture_is_not_published_because_its_uploader_owns_a_game(): void
    {
        $this->game(['owner_user_id' => self::USER]);
        $bytes = ImageAndCapsTest::webp(128, 128, true);
        $declaration = json_encode([
            'keyed_on' => 'map', 'map_name' => 'Comet Catcher', 'variant' => 'minimap', 'map_width' => 12, 'map_height' => 12,
            'source_hash' => 'raw-abc', 'encode_profile' => 'webp-lossless-256', 'origin' => 'extracted',
            'mime' => 'image/webp', 'bytes' => strlen($bytes), 'source_archive' => 'comet.sd7',
        ]);

        $this->upload($declaration, $bytes)->assertStatus(201)->assertJson(['moderation' => 'pending']);
    }

    public function test_a_replacement_refreshes_the_pages_that_drew_the_picture_it_replaced(): void
    {
        $this->asset();
        $this->grant('can_replace_any_asset');
        $this->assertSame(2, $this->readsAroundAnUpload(fn () => $this->upload()->assertStatus(200)));
    }

    public function test_a_holder_replaces_another_accounts_picture_and_it_goes_back_to_the_queue_as_theirs(): void
    {
        $this->asset();
        $this->grant('can_replace_any_asset');

        $this->upload()->assertStatus(200)->assertJson(['moderation' => 'pending']);

        $row = DB::table('asset')->sole();
        $this->assertSame([self::USER, 'pending'], [$row->uploaded_by, $row->moderation]);
    }

    public function test_an_account_without_the_capability_cannot_and_nothing_is_stored(): void
    {
        $this->asset(['source_archive' => 'byar_1.2.sdz']);
        $this->grant('can_moderate');

        $this->upload()->assertStatus(409)->assertExactJson(['error' => 'Another account uploaded the asset with that identity, so it cannot be replaced.']);
        $this->assertSame(0, DB::table('staged_object')->count());

        // The same archive with different bytes, so the disagreement is still recorded.
        $this->assertSame('raw-abc', DB::table('asset_source_conflict')->sole()->reported_source_hash);
    }

    public function test_a_holder_over_the_hourly_limit_is_turned_away_before_anything_is_stored(): void
    {
        $rows = [];
        for ($i = 0; $i < Upload::SUBJECT_UPLOADS_PER_HOUR; $i++) {
            $rows[] = ['unit_name' => 'recent'.$i, 'path' => 'units/recent'.$i.'.webp'];
        }
        foreach (array_chunk($rows, 50) as $chunk) {
            DB::table('asset')->insert(array_map(fn (array $row) => $this->assetRow([...$row, 'uploaded_by' => self::USER, 'seen_at' => now('UTC')->format('Y-m-d H:i:s.u')]), $chunk));
        }

        $this->upload()->assertStatus(429);
        $this->assertSame(0, DB::table('staged_object')->count());
    }

    public function test_the_refusals_before_the_database(): void
    {
        $this->post('/api/v1/assets/upload')->assertStatus(401)->assertExactJson(['error' => 'Send an access token as "Authorization: Bearer <token>".']);

        $this->withHeaders(['Authorization' => 'Bearer '.$this->token()])->postJson('/api/v1/assets/upload', ['asset' => 'x'])
            ->assertStatus(415)->assertExactJson(['error' => 'The request body must be multipart/form-data with an "asset" JSON part and a "file" part.']);

        $this->withHeaders(['Authorization' => 'Bearer '.$this->token()])->post('/api/v1/assets/upload', ['asset' => $this->declaration()])
            ->assertStatus(400)->assertExactJson(['error' => 'The "file" part is required and must carry the encoded bytes.']);

        $file = UploadedFile::fake()->createWithContent('b.webp', 'x');
        $this->withHeaders(['Authorization' => 'Bearer '.$this->token()])->post('/api/v1/assets/upload', ['file' => $file])
            ->assertStatus(400)->assertExactJson(['error' => 'The "asset" part is required and must be the declaration as JSON.']);

        $this->upload('{not json')->assertStatus(400)->assertExactJson(['error' => 'The "asset" part must be JSON.']);
        $this->upload($this->declaration(['width' => 128]))->assertStatus(400)->assertExactJson(['error' => 'Unknown field: width']);
        $this->upload($this->declaration(['bytes' => 41]))->assertStatus(400)->assertExactJson(['error' => 'The "file" part is 40 bytes and the declaration says 41.']);
        $this->upload(null, ImageAndCapsTest::webp(128, 128))->assertStatus(400)->assertExactJson(['error' => 'A "buildpic" must be losslessly encoded, and that one is not.']);

        $this->assertSame([0, 0], [DB::table('asset')->count(), DB::table('staged_object')->count()]);
    }

    public function test_preflights(): void
    {
        foreach (['/api/v1/auth', '/api/v1/assets/pictures', '/api/v1/assets/have', '/api/v1/assets/upload'] as $path) {
            $this->call('OPTIONS', $path)->assertStatus(204)
                ->assertHeader('Access-Control-Allow-Origin', '*')
                ->assertHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS')
                ->assertHeader('Access-Control-Allow-Headers', 'Authorization, Content-Type');
        }
    }

    public function test_auth_discovery(): void
    {
        config([
            'services.discord' => ['client_id' => 'discord-id', 'client_secret' => 'discord-secret'],
            'services.github' => ['client_id' => 'github-id', 'client_secret' => 'github-secret'],
            'services.twitch' => ['client_id' => 'twitch-id', 'client_secret' => 'twitch-secret'],
        ]);
        $this->getJson('/api/v1/auth')->assertOk()
            ->assertHeader('Cache-Control', 'max-age=86400, public, s-maxage=86400')
            ->assertJsonPath('format', 'coilbox-hub-auth')
            ->assertJsonMissingPath('supabase_url')
            ->assertJsonMissingPath('publishable_key')
            ->assertJsonPath('providers', ['discord', 'github', 'twitch'])
            ->assertJsonPath('email_password', false);
    }

    public function test_the_have_route(): void
    {
        // A picture in the queue counts as held.
        $this->asset(['moderation' => 'pending', 'approval_source' => null, 'source_hash' => 'raw-abc']);
        $this->withHeaders(['Authorization' => 'Bearer '.$this->token()])->postJson('/api/v1/assets/have', ['keys' => [
            ['keyed_on' => 'unit', 'game' => 'BYAR', 'unit_name' => 'armsolar', 'variant' => 'buildpic', 'source_hash' => 'raw-abc'],
            ['keyed_on' => 'unit', 'game' => 'BYAR', 'unit_name' => 'other', 'variant' => 'buildpic', 'source_hash' => 'raw-abc'],
        ]])->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson([
            'format' => 'coilbox-hub-asset-have', 'version' => 1, 'results' => [
                ['keyed_on' => 'unit', 'game' => 'BYAR', 'unit_name' => 'armsolar', 'variant' => 'buildpic', 'status' => 'have'],
                ['keyed_on' => 'unit', 'game' => 'BYAR', 'unit_name' => 'other', 'variant' => 'buildpic', 'status' => 'missing'],
            ],
        ]);
    }

    public function test_the_have_route_is_a_503_when_the_index_cannot_be_read(): void
    {
        $token = $this->token();
        $this->failQueriesOn('asset');

        $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/v1/assets/have', ['keys' => [
            ['keyed_on' => 'unit', 'game' => 'BYAR', 'unit_name' => 'armsolar', 'variant' => 'buildpic', 'source_hash' => 'raw-abc'],
        ]])->assertStatus(503)->assertExactJson(['error' => 'The asset index could not be read just now.']);
    }

    public function test_the_pictures_route_shows_approved_pictures_only_and_a_failure_is_no_picture(): void
    {
        $this->asset(['map_name' => 'Comet', 'game' => null, 'unit_name' => null, 'variant' => 'minimap', 'map_width' => 4, 'map_height' => 4, 'moderation' => 'pending', 'approval_source' => null]);
        $keys = ['keys' => [['keyed_on' => 'map', 'map_name' => 'Comet', 'variant' => 'minimap']]];
        $none = ['format' => 'coilbox-hub-asset-pictures', 'version' => 1, 'results' => [
            ['keyed_on' => 'map', 'map_name' => 'Comet', 'variant' => 'minimap', 'picture' => null],
        ]];

        $this->postJson('/api/v1/assets/pictures', $keys)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertExactJson($none);

        $this->withBrokenDatabase(fn () => $this->postJson('/api/v1/assets/pictures', $keys))->assertOk()->assertExactJson($none);
    }

    // The staged picture route.

    public function test_an_approved_staged_picture_is_served_as_an_image_cached_for_good(): void
    {
        $row = $this->asset(['path' => 'units/bar/buildpic/abc.webp']);
        StagedObjects::upload($row['path'], 'bytes', 'image/webp', false);

        $response = $this->get('/assets/staged/units/bar/buildpic/abc.webp');
        $response->assertOk();
        $this->assertSame('bytes', $response->getContent());
        $response->assertHeader('Content-Type', 'image/webp')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox")
            ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public')
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertHeaderMissing('Set-Cookie');
    }

    public function test_a_staged_row_with_an_unknown_type_is_octet_stream(): void
    {
        $row = $this->asset(['path' => 'a/b.webp', 'mime' => 'text/html']);
        StagedObjects::upload($row['path'], '<b>', 'text/html', false);

        $this->get('/assets/staged/a/b.webp')->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
    }

    public function test_a_promoted_picture_is_a_permanent_cached_redirect(): void
    {
        $this->asset(['path' => 'units/bar/buildpic/abc.webp', 'tier' => 'static']);
        $this->get('/assets/staged/units/bar/buildpic/abc.webp')->assertStatus(308)
            ->assertHeader('Location', 'https://tomjn.github.io/coilbox-assets/units/bar/buildpic/abc.webp')
            ->assertHeader('Cache-Control', 'immutable, max-age=31536000, public')
            ->assertHeader('Access-Control-Allow-Origin', '*');
    }

    public function test_every_staged_refusal_is_an_empty_uncached_404_and_a_failure_a_502(): void
    {
        $response = $this->get('/assets/staged/units/bar/buildpic/abc.webp');
        $response->assertStatus(404)->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame('', $response->getContent());

        // A row with no object behind it.
        $this->asset(['path' => 'x.webp']);
        $this->get('/assets/staged/x.webp')->assertStatus(404);

        $response = $this->withBrokenDatabase(fn () => $this->get('/assets/staged/x.webp'));
        $response->assertStatus(502)->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame('', $response->getContent());
    }

    // The game art route.

    public function test_staged_game_art_is_served_only_under_its_own_hash(): void
    {
        $bytes = 'logo bytes';
        $hash = hash('sha256', $bytes);
        $this->game(['shortname' => 'BA', 'logo_path' => 'games/BA/logo.png', 'logo_hash' => $hash, 'logo_staged_tier' => 'bucket']);
        StagedObjects::upload('games/BA/logo.png', $bytes, 'image/png', false);

        $response = $this->get('/assets/games/BA/logo/'.$hash);
        $response->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('Cache-Control', 'immutable, max-age=31536000, public');
        $this->assertSame($bytes, $response->getContent());

        // The bucket already holds newer bytes than the row names.
        $this->get('/assets/games/BA/logo/'.hash('sha256', 'older'))->assertStatus(404);
    }

    public function test_promoted_game_art_is_a_temporary_uncached_redirect(): void
    {
        $hash = str_repeat('a', 64);
        $this->game(['shortname' => 'ZK', 'card_path' => 'games/ZK/card.webp', 'card_hash' => $hash, 'card_staged_tier' => null]);
        $this->get('/assets/games/ZK/card/'.$hash)->assertStatus(307)
            ->assertHeader('Location', 'https://tomjn.github.io/coilbox-assets/games/ZK/card.webp')
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_a_bad_kind_or_hash_is_refused_without_a_read(): void
    {
        $this->withBrokenDatabase(function () {
            $this->get('/assets/games/BA/icon/'.str_repeat('a', 64))->assertStatus(404);
            $this->get('/assets/games/BA/logo/'.str_repeat('A', 64))->assertStatus(404);
            $this->get('/assets/games/BA/logo/abc')->assertStatus(404);
        });
    }

    public function test_a_game_art_read_that_fails_is_a_502(): void
    {
        $this->withBrokenDatabase(fn () => $this->get('/assets/games/BA/banner/'.str_repeat('a', 64)))->assertStatus(502);
    }
}
