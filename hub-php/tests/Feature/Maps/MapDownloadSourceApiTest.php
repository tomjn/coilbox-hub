<?php

namespace Tests\Feature\Maps;

use App\Domain\Games\Download;
use App\Support\HubCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Moderation\ModerationTestCase;

/** `POST /api/v1/maps/download-sources`: a script adds one address to one map (#738). */
class MapDownloadSourceApiTest extends ModerationTestCase
{
    use RefreshDatabase;

    private const OWNER = '11111111-1111-1111-1111-111111111111';

    private const STRANGER = '22222222-2222-2222-2222-222222222222';

    private const MOD = '33333333-3333-3333-3333-333333333333';

    private const COMET = 'aaaaaaaa-0000-4000-8000-000000000001';

    private const SOURCE = [
        'map_name' => 'Comet 1.0',
        'kind' => 'url',
        'value' => 'https://maps.example.test/comet_1.0.sd7',
        'filename' => 'comet_1.0.sd7',
    ];

    /** @var array<string, string> */
    private array $tokens = [];

    /** The hub's request to Supabase carries no token, so the fake follows who `add()` is sending as. */
    private bool $sendingAsModerator = false;

    protected function setUp(): void
    {
        parent::setUp();
        config(['hub.maps_store' => 'mariadb']);
        $this->tokens = ['owner' => $this->hubToken(self::OWNER), 'stranger' => $this->hubToken(self::STRANGER), 'moderator' => $this->hubToken(self::MOD)];
        $this->supabase([
            'POST /rpc/is_moderator' => fn (Request $r) => self::reply($this->sendingAsModerator),
        ]);
        DB::table('map')->insert([
            'id' => self::COMET, 'map_name' => 'Comet 1.0', 'slug' => 'comet', 'width_elmos' => 6144, 'height_elmos' => 6144,
            'world_height_min' => -10.0, 'world_height_max' => 300.0, 'appearance' => '{}', 'curated_tags' => '[]',
            'source_hash' => 'h', 'source_archive' => 'Comet 1.0', 'catalog_version' => 1, 'facts_digest' => 'd',
            'seen_at' => '2026-10-01 10:00:00.000000', 'created_at' => '2026-10-01 10:00:00.000000',
            'updated_at' => '2026-10-01 10:00:00.000000', 'owner_user_id' => self::OWNER,
        ]);
        DB::table('map_download_source')->insert([
            'map_id' => self::COMET, 'kind' => 'github', 'value' => 'owner/comet', 'sort_order' => 4,
        ]);
    }

    /** @param array<string, string> $body */
    private function add(array $body, ?string $token = 'moderator'): TestResponse
    {
        $this->sendingAsModerator = $token === 'moderator';
        $headers = ['Content-Type' => 'application/json'] + ($token === null ? [] : ['Authorization' => 'Bearer '.($this->tokens[$token] ?? $token)]);

        return $this->call('POST', '/api/v1/maps/download-sources', [], [], [], $this->transformHeadersToServerVars($headers), json_encode($body));
    }

    /** @return list<array{kind: string, value: string, filename: ?string, sort_order: int}> */
    private function sources(): array
    {
        return DB::table('map_download_source')->where('map_id', self::COMET)->orderBy('sort_order')
            ->get(['kind', 'value', 'filename', 'sort_order'])->map(fn ($row) => (array) $row)->all();
    }

    public function test_a_moderator_adds_a_source_after_the_others_and_sending_it_again_adds_nothing(): void
    {
        HubCache::remember('page', [HubCache::map('comet')], HubCache::HOURS, fn () => 'old');

        $this->add(self::SOURCE)->assertStatus(201)->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['map_name' => 'Comet 1.0', 'slug' => 'comet', 'outcome' => 'added']);

        $after = [
            ['kind' => 'github', 'value' => 'owner/comet', 'filename' => null, 'sort_order' => 4],
            ['kind' => 'url', 'value' => self::SOURCE['value'], 'filename' => 'comet_1.0.sd7', 'sort_order' => 5],
        ];
        $this->assertEquals($after, $this->sources());
        $this->assertSame('new', HubCache::remember('page', [HubCache::map('comet')], HubCache::HOURS, fn () => 'new'));

        // Padded with spaces it is still the same address.
        $this->add(['value' => '  '.self::SOURCE['value'].' '] + self::SOURCE)->assertOk()
            ->assertExactJson(['map_name' => 'Comet 1.0', 'slug' => 'comet', 'outcome' => 'already_there']);
        $this->assertEquals($after, $this->sources());
    }

    public function test_the_map_owner_may_add_and_a_stranger_may_not(): void
    {
        $this->add(self::SOURCE, 'stranger')->assertStatus(403)
            ->assertExactJson(['error' => 'Only the map\'s owner, an owner of its author, or a moderator can add its downloads.']);
        $this->assertCount(1, $this->sources());

        $this->add(self::SOURCE, 'owner')->assertStatus(201)->assertJsonPath('outcome', 'added');
        $this->assertCount(2, $this->sources());
    }

    public function test_a_missing_or_unknown_token_is_a_401(): void
    {
        $this->add(self::SOURCE, null)->assertStatus(401)->assertJsonStructure(['error']);
        $this->add(self::SOURCE, 'nobody')->assertStatus(401)->assertJsonStructure(['error']);
        $this->assertCount(1, $this->sources());
    }

    public function test_a_map_the_hub_has_no_facts_for_is_a_404_with_a_reason(): void
    {
        $this->add(['map_name' => 'Nowhere 2.0'] + self::SOURCE)->assertNotFound()
            ->assertExactJson(['error' => 'The hub has no facts for that map. Send them to POST /api/v1/maps, then try again.']);
    }

    public function test_a_source_the_edit_form_would_refuse_is_refused(): void
    {
        $refused = [
            ['value' => 'javascript:alert(1)'] + self::SOURCE,
            ['value' => 'ftp://maps.example.test/c.sd7'] + self::SOURCE,
            ['filename' => 'dir/comet.sd7'] + self::SOURCE,
            ['filename' => ''] + self::SOURCE,
            ['value' => ''] + self::SOURCE,
            ['kind' => 'github', 'value' => 'owner/other'] + self::SOURCE,
        ];
        foreach ($refused as $body) {
            $this->add($body)->assertStatus(422)->assertJsonStructure(['error']);
        }
        $this->assertSame('Only a "url" source can be added here.', $this->add(['kind' => 'rapid'] + self::SOURCE)->json('error'));
        $this->add(['map_name' => ''] + self::SOURCE)->assertStatus(400);
        $this->add(array_diff_key(self::SOURCE, ['filename' => 1]))->assertStatus(400)->assertExactJson(['error' => '"filename" must be a string.']);
        $this->assertCount(1, $this->sources());
    }

    public function test_a_map_with_the_most_sources_takes_no_more_but_still_answers_for_one_it_has(): void
    {
        for ($i = 1; $i < Download::MAX_DOWNLOADS; $i++) {
            DB::table('map_download_source')->insert([
                'map_id' => self::COMET, 'kind' => 'url', 'value' => "https://maps.example.test/{$i}.sd7", 'filename' => "{$i}.sd7", 'sort_order' => 4 + $i,
            ]);
        }

        $this->add(self::SOURCE)->assertStatus(422)->assertExactJson(['error' => 'A map holds at most 12 download sources.']);
        $this->add(['value' => 'https://maps.example.test/3.sd7'] + self::SOURCE)->assertOk()->assertJsonPath('outcome', 'already_there');
        $this->assertCount(Download::MAX_DOWNLOADS, $this->sources());
    }

    public function test_the_preflight_answers(): void
    {
        $this->call('OPTIONS', '/api/v1/maps/download-sources')->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
    }
}
