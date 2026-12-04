<?php

namespace Tests\Feature;

use App\Domain\Points\CommunityPoints;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AccountTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://project.supabase.test';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.supabase.url' => self::URL,
            'hub.supabase.publishable_key' => 'sb_publishable_test',
            'hub.supabase.service_role_key' => 'service-key',
        ]);
        $this->withoutMiddleware(ValidateCsrfToken::class);
    }

    /** A signed in session at the given authenticator level. */
    private function signedIn(string $aal = 'aal1'): static
    {
        return $this->signedInAs('user-1', $aal);
    }

    /**
     * The account with its providers and authenticators on the hub, and its
     * display name from the faked profile store.
     *
     * @param  list<string>  $factors  ids of verified authenticators
     */
    private function fakeUser(array $factors, int $identities = 2): void
    {
        $this->hubToken('user-1');
        $now = '2026-01-01 00:00:00.000000';
        foreach (range(1, $identities) as $i) {
            DB::table('auth_identity')->insert(['id' => "id-$i", 'user_id' => 'user-1', 'provider' => 'discord', 'provider_id' => "d$i", 'identity_data' => '{}', 'created_at' => $now]);
        }
        foreach ($factors as $id) {
            DB::table('auth_factor')->insert(['id' => $id, 'user_id' => 'user-1', 'friendly_name' => 'Phone', 'secret' => 'x', 'status' => 'verified', 'created_at' => $now, 'updated_at' => $now]);
        }
        Http::fake([self::URL.'/rest/v1/*' => Http::response([['display_name' => 'Tom']])]);
    }

    public function test_removing_an_authenticator_needs_a_code_this_session(): void
    {
        $this->fakeUser(['f1']);

        $this->signedIn('aal1')->post('/account/factor/remove', ['factorId' => 'f1'])
            ->assertRedirect('/account#second-factor')
            ->assertSessionHas('remove.error');
        $this->assertSame(1, DB::table('auth_factor')->count());
    }

    public function test_removing_an_authenticator_at_aal2_deletes_it(): void
    {
        $this->fakeUser(['f1']);

        $this->signedIn('aal2')->post('/account/factor/remove', ['factorId' => 'f1'])
            ->assertRedirect('/account#second-factor')
            ->assertSessionMissing('remove');
        $this->assertSame(0, DB::table('auth_factor')->count());
    }

    public function test_cannot_remove_an_authenticator_on_someone_elses_account(): void
    {
        $this->fakeUser(['f1']);

        $this->signedIn('aal2')->post('/account/factor/remove', ['factorId' => 'other'])
            ->assertSessionHas('remove.error', 'That authenticator is not on your account.');
        $this->assertSame(1, DB::table('auth_factor')->count());
    }

    public function test_the_last_sign_in_method_cannot_be_unlinked(): void
    {
        $this->fakeUser([], identities: 1);

        $this->signedIn()->post('/account/unlink', ['identityId' => 'id-1'])
            ->assertSessionHas('unlink.error');
        $this->assertSame(1, DB::table('auth_identity')->count());
    }

    public function test_unlinking_needs_a_code_when_the_account_has_an_authenticator(): void
    {
        $this->fakeUser(['f1']);

        $this->signedIn('aal1')->post('/account/unlink', ['identityId' => 'id-1'])
            ->assertSessionHas('unlink.error', 'Enter a code from your authenticator before changing how you sign in.');
    }

    public function test_deleting_needs_the_exact_display_name(): void
    {
        $this->fakeUser([]);

        $this->signedIn()->post('/account/delete', ['confirm' => 'tom'])
            ->assertSessionHas('delete.error');
        $this->assertSame(1, DB::table('auth_user')->count());
    }

    public function test_deleting_with_the_name_deletes_the_account_without_asking_supabase_auth(): void
    {
        $this->fakeUser([]);

        $this->signedIn()->post('/account/delete', ['confirm' => ' Tom '])->assertRedirect('/?deleted=1');
        $this->assertSame(0, DB::table('auth_user')->count());
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/auth/v1/'));
    }

    public function test_deleting_the_account_removes_its_community_points(): void
    {
        $this->fakeUser([]);
        CommunityPoints::award('user-1', CommunityPoints::ITEM, 'i1');
        CommunityPoints::award('user-2', CommunityPoints::ITEM, 'i2');

        $this->signedIn()->post('/account/delete', ['confirm' => 'Tom'])->assertRedirect('/?deleted=1');

        $this->assertSame(0, CommunityPoints::total('user-1'));
        $this->assertSame(20, CommunityPoints::total('user-2'));
    }

    public function test_the_account_page_links_to_the_persons_mirror_requests(): void
    {
        $this->fakeUser([]);

        $this->signedIn()->get('/account')->assertOk()->assertSee('href="/account/mirror-requests"', false);
    }

    public function test_signed_out_visitors_go_to_publish(): void
    {
        $this->get('/account')->assertRedirect('/publish');
        $this->post('/account/factor/start')->assertRedirect('/publish');
    }
}
