<?php

namespace Tests\Feature\Assets;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Signing out from Coilbox. A hub token's session ending is in
 * {@see HubTokensTest}.
 */
class AuthLogoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake();
    }

    private function logout(?string $token)
    {
        return $this->postJson('/api/v1/auth/logout', [], $token === null ? [] : ['Authorization' => 'Bearer '.$token]);
    }

    public function test_a_supabase_token_or_no_token_is_a_401(): void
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

    public function test_the_logout_endpoint_answers_a_preflight(): void
    {
        $this->call('OPTIONS', '/api/v1/auth/logout')->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
    }
}
