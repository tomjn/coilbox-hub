<?php

namespace Tests\Feature\Assets;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Signing out from Coilbox and from the browser. A hub token's session
 * ending is in {@see HubTokensTest}. Since #636 nothing here reaches Supabase.
 */
class AuthLogoutTest extends TestCase
{
    use RefreshDatabase;

    private const USER = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
    }

    private function logout(?string $token)
    {
        return $this->postJson('/api/v1/auth/logout', [], $token === null ? [] : ['Authorization' => 'Bearer '.$token]);
    }

    public function test_a_supabase_token_or_no_token_is_a_401_without_asking_supabase(): void
    {
        foreach ([null, 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiJ1In0.c2lnbmF0dXJl', 'not-a-token', 'a.b.c d'] as $token) {
            $this->logout($token)->assertStatus(401)->assertExactJson(['error' => 'Send an access token as "Authorization: Bearer <token>".']);
        }
        Http::assertNothingSent();
    }

    public function test_a_hub_token_the_hub_does_not_know_is_a_401_asking_for_a_fresh_one(): void
    {
        $this->logout('1|unknown')->assertStatus(401)->assertExactJson(['error' => 'That access token has expired. Refresh it and send the new one.']);
    }

    public function test_the_logout_endpoint_answers_a_preflight_and_is_in_the_auth_document(): void
    {
        $this->call('OPTIONS', '/api/v1/auth/logout')->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
        $this->getJson('/api/v1/auth')->assertOk()
            ->assertJsonPath('version', 1)
            ->assertJsonPath('endpoints.logout', '/api/v1/auth/logout');
    }

    public function test_the_browser_sign_out_ends_the_hub_session(): void
    {
        $this->withoutMiddleware(ValidateCsrfToken::class);

        $this->signedInAs(self::USER)->post('/auth/signout')->assertRedirect('/')->assertSessionMissing('hub');
        Http::assertNothingSent();
    }

    public function test_a_browser_still_holding_supabase_tokens_is_signed_out_without_asking_supabase(): void
    {
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $this->withSession(['supabase' => ['access_token' => 'live', 'refresh_token' => 'r', 'expires_at' => time() + 3600, 'user_id' => self::USER, 'aal' => 'aal1']]);

        $this->get('/account')->assertRedirect('/publish');
        $this->post('/auth/signout')->assertRedirect('/')->assertSessionMissing('supabase');
        Http::assertNothingSent();
    }
}
