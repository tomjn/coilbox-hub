<?php

namespace Tests\Feature\Mirrors;

use App\Domain\Mirrors\B64;
use App\Domain\Mirrors\Identity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Moderation\ModerationTestCase;

/** `/mirrors/new`, the page a mirror's setup links to. */
class MirrorRequestPageTest extends ModerationTestCase
{
    use RefreshDatabase;

    private string $secret;

    private string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->key = B64::encode(sodium_crypto_sign_publickey_from_secretkey($this->secret));
        $this->app->instance(Identity::class, MirrorRequestsTest::identity());
        $this->supabase([
            'GET /rest/v1/mirror' => self::reply([]),
            'identity.php' => MirrorRequestsTest::identityAnswer($this->secret),
        ]);
    }

    private function fields(array $overrides = []): array
    {
        return $overrides + ['id' => 'my-mirror', 'name' => 'My Mirror', 'url' => MirrorRequestsTest::URL, 'key' => $this->key];
    }

    public function test_a_signed_out_visitor_goes_to_sign_in_and_comes_back_to_the_same_link(): void
    {
        $link = '/mirrors/new?'.http_build_query($this->fields());

        $this->get($link)->assertRedirect('/sign-in?next='.rawurlencode($link));
        $this->post('/mirrors/new', $this->fields())->assertRedirect('/sign-in?next=%2Fmirrors%2Fnew');
        $this->assertSame(0, DB::table('mirror_request')->count());
    }

    public function test_the_link_fills_in_the_form(): void
    {
        $this->signedIn()->get('/mirrors/new?'.http_build_query($this->fields()))
            ->assertOk()
            ->assertSee('value="my-mirror"', false)
            ->assertSee('value="My Mirror"', false)
            ->assertSee('value="'.MirrorRequestsTest::URL.'"', false)
            ->assertSee('>'.$this->key.'</textarea>', false);
    }

    public function test_values_are_escaped(): void
    {
        $name = '"><script>alert(1)</script>';

        $response = $this->signedIn()->get('/mirrors/new?'.http_build_query($this->fields(['name' => $name])).'&id[]=x');

        $response->assertOk()->assertDontSee('<script>alert(1)</script>', false)->assertSee(e($name), false);
    }

    public function test_sending_the_request_stores_it_and_says_so(): void
    {
        $this->signedIn()->post('/mirrors/new', $this->fields())->assertRedirect('/mirrors/new');

        $this->signedIn()->get('/mirrors/new')->assertSee('Your request was sent');
        $this->assertSame(self::MODERATOR, DB::table('mirror_request')->value('requested_by'));
    }

    public function test_a_refused_request_shows_why_and_keeps_the_values(): void
    {
        $this->signedIn()->post('/mirrors/new', $this->fields(['url' => 'http://mirror.example.org']))->assertRedirect('/mirrors/new');

        $this->signedIn()->get('/mirrors/new')
            ->assertSee(Identity::MESSAGES['bad_url'])
            ->assertSee('value="http://mirror.example.org"', false);
        $this->assertSame(0, DB::table('mirror_request')->count());
    }

    public function test_the_form_says_what_happens_after_sending(): void
    {
        $this->signedIn()->get('/mirrors/new')->assertOk()
            ->assertSee('What happens when you send it')
            ->assertSee('not approved by the hub yet')
            ->assertSee('data-busy-label="Checking your mirror…"', false);
    }

    public function test_the_form_says_the_setup_page_filled_it_in_only_when_it_did(): void
    {
        $this->signedIn()->get('/mirrors/new')->assertOk()->assertDontSee('setup page filled these in');
        $this->signedIn()->get('/mirrors/new?'.http_build_query($this->fields()))->assertOk()->assertSee('setup page filled these in');
    }

    public function test_a_refusal_marks_the_field_it_is_about(): void
    {
        $this->signedIn()->post('/mirrors/new', $this->fields(['url' => 'http://mirror.example.org']));

        $this->signedIn()->get('/mirrors/new')
            ->assertSee('Your request was not sent')
            ->assertSee('href="#mirror-url"', false)
            ->assertSee('id="mirror-url-error"', false)
            ->assertSee('aria-describedby="mirror-url-hint mirror-url-error" aria-invalid="true"', false)
            ->assertDontSee('id="mirror-key-error"', false);
    }

    public function test_after_sending_the_form_goes_and_the_next_steps_stay(): void
    {
        $this->signedIn()->post('/mirrors/new', $this->fields());

        $this->signedIn()->get('/mirrors/new')
            ->assertSee('Request sent')
            ->assertSee('What happens now')
            ->assertDontSee('action="/mirrors/new"', false)
            ->assertSee('href="/account/mirror-requests"', false);
    }

    private function request(string $user, string $name, string $state, ?string $reason = null): void
    {
        DB::table('mirror_request')->insert([
            'public_key' => B64::encode(random_bytes(32)), 'mirror_id' => strtolower($name), 'name' => $name, 'base_url' => MirrorRequestsTest::URL,
            'requested_by' => $user, 'requested_at' => now(), 'checked_at' => now(),
            'state' => $state, 'decided_at' => $state === 'waiting' ? null : now(), 'rejection_reason' => $reason,
        ]);
    }

    public function test_a_signed_out_visitor_is_sent_to_sign_in_from_the_requests_page(): void
    {
        $this->get('/account/mirror-requests')->assertRedirect('/sign-in?next=%2Faccount%2Fmirror-requests');
    }

    public function test_the_requests_page_shows_each_state_and_the_reason_for_a_rejection(): void
    {
        $this->request(self::MODERATOR, 'Alpha', 'waiting');
        $this->request(self::MODERATOR, 'Bravo', 'approved');
        $this->request(self::MODERATOR, 'Charlie', 'rejected', 'Your server answered with the wrong ID.');

        $this->signedIn()->get('/account/mirror-requests')->assertOk()
            ->assertSee('Alpha')->assertSee('Waiting')
            ->assertSee('Bravo')->assertSee('Approved')
            ->assertSee('Charlie')->assertSee('Rejected')
            ->assertSee('Your server answered with the wrong ID.');
    }

    public function test_the_requests_page_shows_only_the_signed_in_persons_requests(): void
    {
        $this->request(self::MODERATOR, 'Alpha', 'waiting');
        $this->request('dddddddd-dddd-dddd-dddd-dddddddddddd', 'Somebody Else', 'rejected', 'Private reason.');

        $this->signedIn()->get('/account/mirror-requests')->assertOk()
            ->assertSee('Alpha')
            ->assertDontSee('Somebody Else')
            ->assertDontSee('Private reason.');
    }

    public function test_the_requests_page_says_when_there_are_none_and_the_account_page_links_to_it(): void
    {
        $this->signedIn()->get('/account/mirror-requests')->assertOk()->assertSee('You have not asked for a mirror yet');
    }
}
