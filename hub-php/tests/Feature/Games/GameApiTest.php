<?php

namespace Tests\Feature\Games;

use App\Domain\Games\GameFacts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\TestCase;

/** `GET /api/v1/games` and `POST /api/v1/games/facts`, over the game tables. */
class GameApiTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameCatalogue;

    private const USER = '11111111-1111-1111-1111-111111111111';

    private function facts(array $overrides = []): array
    {
        return $overrides + ['format' => GameFacts::FORMAT, 'version' => 1, 'shortname' => 'BA', 'release' => '1.9.0', 'units' => [['name' => 'armcom']]];
    }

    private function bearer(): array
    {
        return ['Authorization' => 'Bearer '.$this->hubToken(self::USER)];
    }

    public function test_the_listing_answers_every_game_featured_first(): void
    {
        DB::table('game')->insert([
            $this->gameRow('00000000-0000-4000-8000-000000000001', 'ZZ'),
            $this->gameRow('00000000-0000-4000-8000-000000000002', 'AA', [
                'display_name' => 'Zed', 'description' => 'd', 'featured_at' => '2026-01-01 00:00:00.000000',
                'logo_path' => 'games/AA/logo.png', 'logo_hash' => 'h', 'logo_staged_tier' => 'bucket',
            ]),
        ]);
        DB::table('game_download_source')->insert(['id' => 1, 'game_id' => '00000000-0000-4000-8000-000000000002', 'kind' => 'rapid', 'value' => 'a:b', 'asset' => null, 'filename' => null, 'sort_order' => 0]);
        foreach (['1', '2', '3'] as $n) {
            $this->seedItem('33333333-3333-4333-8333-00000000000'.$n, 'AA');
        }

        $response = $this->getJson('/api/v1/games');

        $response->assertOk()
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertJsonPath('format', 'coilbox-hub-games')
            ->assertJsonPath('games.0.shortname', 'AA')
            ->assertJsonPath('games.0.featured', true)
            ->assertJsonPath('games.0.logo', '/assets/games/AA/logo/h')
            ->assertJsonPath('games.0.downloads', [['kind' => 'rapid', 'value' => 'a:b']])
            ->assertJsonPath('games.1.title', 'ZZ');
        $this->assertStringContainsString('max-age=60', $response->headers->get('Cache-Control'));
    }

    public function test_each_game_lists_the_releases_the_hub_holds_newest_first(): void
    {
        DB::table('game')->insert([
            $this->gameRow('00000000-0000-4000-8000-000000000001', 'BA'),
            $this->gameRow('00000000-0000-4000-8000-000000000002', 'SF'),
        ]);
        DB::table('game_version')->insert([
            ['id' => 1, 'game_id' => '00000000-0000-4000-8000-000000000001', 'version' => '1.9.0', 'first_seen_at' => '2026-11-02 00:00:00.000000', 'last_seen_at' => '2026-11-02 00:00:00.000000', 'reported_in_full' => false],
            ['id' => 2, 'game_id' => '00000000-0000-4000-8000-000000000001', 'version' => '1.8.0', 'first_seen_at' => '2026-10-01 00:00:00.000000', 'last_seen_at' => '2026-10-01 00:00:00.000000', 'reported_in_full' => false],
        ]);

        $this->getJson('/api/v1/games')
            ->assertOk()
            ->assertJsonPath('games.0.shortname', 'BA')
            ->assertJsonPath('games.0.releases', ['1.9.0', '1.8.0'])
            ->assertJsonPath('games.1.releases', []);
    }

    public function test_a_failed_read_is_a_503_not_an_empty_list(): void
    {
        $this->withBrokenDatabase(fn () => $this->getJson('/api/v1/games'))
            ->assertStatus(503)->assertExactJson(['error' => 'The catalog could not be read just now.']);
    }

    public function test_the_preflight_names_the_methods(): void
    {
        $this->options('/api/v1/games/facts')->assertNoContent()->assertHeader('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
    }

    public function test_facts_without_a_token_are_refused_and_nothing_is_written(): void
    {
        $this->postJson('/api/v1/games/facts', $this->facts())->assertStatus(401)->assertJsonPath('error', 'Send an access token as "Authorization: Bearer <token>".');
        $this->assertSame(0, DB::table('game')->count());
    }

    public function test_facts_with_a_bad_token_are_refused(): void
    {
        $this->postJson('/api/v1/games/facts', $this->facts(), ['Authorization' => 'Bearer 1|nope'])->assertStatus(401);
    }

    public function test_a_body_that_is_not_json_or_is_malformed_is_a_400_before_any_write(): void
    {
        $this->call('POST', '/api/v1/games/facts', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->hubToken(self::USER), 'CONTENT_TYPE' => 'application/json'], '{not json')
            ->assertStatus(400)->assertJsonPath('error', 'The request body must be JSON.');
        $this->postJson('/api/v1/games/facts', $this->facts(['slug' => 'x']), ['Authorization' => 'Bearer '.$this->hubToken(self::USER)])
            ->assertStatus(400)->assertJsonPath('error', 'unknown field: slug');

        $this->assertSame(0, DB::table('game')->count());
    }

    public function test_a_body_past_the_byte_cap_is_a_413(): void
    {
        $huge = '{"format":"coilbox-hub-games","pad":"'.str_repeat('x', GameFacts::MAX_BYTES).'"}';

        $this->call('POST', '/api/v1/games/facts', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->hubToken(self::USER), 'CONTENT_TYPE' => 'application/json'], $huge)
            ->assertStatus(413);
    }

    public function test_a_good_submission_writes_once_and_answers_in_request_order(): void
    {
        $this->postJson('/api/v1/games/facts', $this->facts(), $this->bearer())
            ->assertOk()
            ->assertExactJson(['format' => 'coilbox-hub-games', 'version' => 1, 'results' => [['kind' => 'unit', 'name' => 'armcom', 'outcome' => 'accepted']]]);

        // The game is made for the sender, and the digest is the hub's own.
        $this->assertSame(self::USER, DB::table('game')->where('shortname', 'BA')->value('submitted_by'));
        $this->assertSame(1, DB::table('game_unit')->count());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', DB::table('game_unit')->value('facts_digest'));
        $this->assertSame(0, DB::table('game_download_offer')->count());
    }

    public function test_download_sources_are_offered_apart_from_the_facts(): void
    {
        $this->postJson('/api/v1/games/facts', $this->facts(['downloads' => [['kind' => 'rapid', 'value' => 'ba:stable']]]), $this->bearer())->assertOk();

        $offer = DB::table('game_download_offer')->first();
        $this->assertSame(['rapid', 'ba:stable', self::USER, 'held'], [$offer->kind, $offer->value, $offer->offered_by, $offer->state]);
        $this->assertSame(0, DB::table('game_download_source')->count());
    }

    public function test_the_downloaded_ping_is_a_204_and_counts_the_game(): void
    {
        $this->seedCatalogue();

        $this->postJson('/api/v1/games/BA/downloaded')->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
        $this->assertSame(1, (int) DB::table('download_day')->where('kind', 'game')->where('target_id', self::GAME)->value('count'));
    }

    public function test_the_downloaded_ping_is_a_404_for_a_game_that_does_not_exist(): void
    {
        $this->postJson('/api/v1/games/nope/downloaded')
            ->assertNotFound()->assertExactJson(['error' => 'No such game.'])->assertHeader('Access-Control-Allow-Origin', '*');
    }

    public function test_the_downloaded_ping_is_a_404_when_the_database_fails(): void
    {
        $this->withBrokenDatabase(fn () => $this->postJson('/api/v1/games/BA/downloaded'))->assertNotFound()->assertExactJson(['error' => 'No such game.']);
    }

    public function test_the_downloaded_ping_answers_a_preflight(): void
    {
        $this->options('/api/v1/games/BA/downloaded')->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
    }
}
