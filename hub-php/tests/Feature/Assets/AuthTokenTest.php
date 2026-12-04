<?php

namespace Tests\Feature\Assets;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * The token endpoint's checks and limits, and the auth document. The hub's
 * own sign in and tokens are in {@see HubTokensTest}. Since #636 nothing here
 * reaches Supabase.
 */
class AuthTokenTest extends TestCase
{
    use RefreshDatabase;

    private const NOT_FOUND = ['code' => 400, 'error_code' => 'refresh_token_not_found', 'msg' => 'Invalid Refresh Token: Refresh Token Not Found'];

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
    }

    public function test_a_code_the_hub_never_issued_is_refused_without_asking_supabase(): void
    {
        $this->postJson('/api/v1/auth/token?grant_type=pkce', ['auth_code' => 'supabase-code', 'code_verifier' => 'verifier'])
            ->assertNotFound()
            ->assertExactJson(['code' => 404, 'error_code' => 'flow_state_not_found', 'msg' => 'invalid flow state, no valid flow state found'])
            ->assertHeader('Access-Control-Allow-Origin', '*')
            ->assertHeader('Cache-Control', 'no-store, private');
        Http::assertNothingSent();
    }

    public function test_a_supabase_refresh_token_is_refused_so_coilbox_signs_in_again(): void
    {
        $this->postJson('/api/v1/auth/token', ['grant_type' => 'refresh_token', 'refresh_token' => 'supabase-refresh'])
            ->assertStatus(400)->assertExactJson(self::NOT_FOUND);
        Http::assertNothingSent();
    }

    public function test_a_missing_or_unknown_grant_or_field_is_a_400(): void
    {
        $this->postJson('/api/v1/auth/token', [])->assertStatus(400)->assertExactJson(['error' => 'grant_type must be "pkce" or "refresh_token".']);
        $this->postJson('/api/v1/auth/token?grant_type=password', ['email' => 'a', 'password' => 'b'])->assertStatus(400);
        $this->postJson('/api/v1/auth/token?grant_type=pkce', ['auth_code' => 'code'])
            ->assertStatus(400)->assertExactJson(['error' => '"code_verifier" must be a non-empty string.']);
        $this->postJson('/api/v1/auth/token?grant_type=refresh_token', ['refresh_token' => ['x']])->assertStatus(400);
        Http::assertNothingSent();
    }

    public function test_an_address_is_limited_to_30_code_swaps_in_5_minutes_and_refreshes_count_apart(): void
    {
        $swap = fn () => $this->postJson('/api/v1/auth/token?grant_type=pkce', ['auth_code' => 'c', 'code_verifier' => 'v']);

        for ($i = 0; $i < 30; $i++) {
            $swap()->assertNotFound();
        }
        $swap()->assertStatus(429)->assertHeader('Retry-After')
            ->assertExactJson(['error' => 'Too many sign in requests from this address. Try again in a few minutes.']);
        $this->postJson('/api/v1/auth/token?grant_type=refresh_token', ['refresh_token' => 'r'])->assertStatus(400);

        $this->travel(5)->minutes();
        $swap()->assertNotFound();
    }

    public function test_an_address_is_limited_to_150_refreshes_in_5_minutes(): void
    {
        $refresh = fn () => $this->postJson('/api/v1/auth/token?grant_type=refresh_token', ['refresh_token' => 'r']);

        for ($i = 0; $i < 150; $i++) {
            $refresh()->assertStatus(400);
        }
        $refresh()->assertStatus(429);
    }

    public function test_the_auth_document_lists_the_endpoints_at_version_1_and_names_no_supabase_project(): void
    {
        $this->call('OPTIONS', '/api/v1/auth/token')->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
        $body = $this->getJson('/api/v1/auth')->assertOk()
            ->assertJsonPath('version', 1)
            ->assertJsonPath('endpoints', ['authorize' => '/api/v1/auth/authorize', 'token' => '/api/v1/auth/token', 'logout' => '/api/v1/auth/logout'])
            ->json();
        $this->assertArrayNotHasKey('supabase_url', $body);
        $this->assertArrayNotHasKey('publishable_key', $body);
    }

    public function test_the_auth_document_needs_no_supabase_settings(): void
    {
        config(['hub.supabase.url' => '', 'hub.supabase.publishable_key' => '']);

        $this->getJson('/api/v1/auth')->assertOk()->assertJsonPath('format', 'coilbox-hub-auth');
    }
}
