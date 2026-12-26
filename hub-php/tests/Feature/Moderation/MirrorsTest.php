<?php

namespace Tests\Feature\Moderation;

use App\Domain\Mirrors\B64;
use App\Domain\Mirrors\Identity;
use App\Support\HubCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SeedsModerationRows;
use Tests\Feature\Mirrors\MirrorRequestsTest;

/** `/moderation/mirrors`, listing the hub's mirrors, adding one and removing one. */
class MirrorsTest extends ModerationTestCase
{
    use SeedsModerationRows;

    private const KEY = 'B17CkPdtRVPSfwdwz9CenRCdM6QSUBFMarO-10NppNY';

    protected function setUp(): void
    {
        parent::setUp();
        $this->grantCapability();
    }

    /** A mirror row, with `$copies` archives held and `$uploads` archives it took in. */
    private function mirror(string $id, array $over = [], int $copies = 0, int $uploads = 0): void
    {
        $this->moderationMirror($id, $over + ['name' => $id, 'public_key' => self::KEY]);
        for ($i = 0; $i < $copies; $i++) {
            $this->moderationArchive("copy-{$id}-{$i}");
            $this->moderationCopy("copy-{$id}-{$i}", $id);
        }
        for ($i = 0; $i < $uploads; $i++) {
            $this->moderationArchive("upload-{$id}-{$i}", ['upload_mirror_id' => $id]);
        }
    }

    /** Whether a value cached under the maps tag before $act is still served after it. */
    private function cachedPagesSurvive(callable $act): bool
    {
        HubCache::remember('maps:test', [HubCache::MAPS], 60, fn () => 'before');
        $act();

        return HubCache::remember('maps:test', [HubCache::MAPS], 60, fn () => 'after') === 'before';
    }

    public function test_a_signed_out_visitor_and_a_stranger_get_404_and_change_nothing(): void
    {
        DB::table('user_capability')->delete();
        Http::fake();
        $this->mirror('jj-darkstars', ['name' => 'jj.darkstars.co.uk']);

        $this->get('/moderation/mirrors')->assertNotFound();
        $this->signedIn()->get('/moderation/mirrors')->assertNotFound();
        $this->signedIn()->post('/moderation/mirrors/add', ['id' => 'x', 'name' => 'X', 'base_url' => 'https://x.test', 'public_key' => 'C'.substr(self::KEY, 1)]);
        $this->signedIn()->post('/moderation/mirrors/remove', ['mirror_id' => 'jj-darkstars']);
        $this->signedIn()->post('/moderation/mirrors/enable', ['mirror_id' => 'jj-darkstars']);
        $this->insertRequest();
        $this->signedIn()->post('/moderation/mirrors/requests/approve', ['public_key' => self::KEY]);
        $this->signedIn()->post('/moderation/mirrors/requests/reject', ['public_key' => self::KEY]);
        $this->signedIn()->post('/moderation/mirrors/check', ['mirror_id' => 'jj-darkstars']);

        $this->assertSame(['jj-darkstars'], DB::table('mirror')->pluck('id')->all());
        $this->assertSame(1, DB::table('mirror')->where('enabled', true)->count());
        $this->assertSame(['waiting'], DB::table('mirror_request')->pluck('state')->all());
        Http::assertNothingSent();
    }

    public function test_the_page_shows_each_mirror_with_its_health(): void
    {
        DB::table('catalogue_state')->update(['seq' => 14]);
        $this->mirror('jj-darkstars', ['name' => 'jj.darkstars.co.uk', 'base_url' => 'https://jj.darkstars.co.uk'], copies: 3);
        $this->mirror('new-one', ['name' => 'New One', 'healthy' => false, 'last_report_at' => null, 'last_check_at' => null, 'last_catalogue_seq' => null]);
        $this->mirror('broken', ['name' => 'Broken', 'healthy' => false, 'last_catalogue_seq' => 14], copies: 1);
        $this->mirror('off', ['name' => 'Off', 'enabled' => false], uploads: 2);
        $this->mirror('took-uploads', ['name' => 'Took Uploads'], uploads: 4);

        $response = $this->signedIn()->get('/moderation/mirrors');

        $this->assertMatchesRegularExpression('#href="/moderation/mirrors"\s+aria-current="page"#', $response->getContent());
        $response
            ->assertOk()
            ->assertSee('<title>Mirrors - Moderation - Coilbox Hub</title>', false)
            ->assertSeeInOrder(['jj.darkstars.co.uk', 'Healthy', 'Synced number 12, the hub is on 14', '3 archives', 'Remove jj.darkstars.co.uk'])
            ->assertSeeInOrder(['New One', 'Waiting for its first report', 'Not synced yet', '0 archives'])
            ->assertSeeInOrder(['Broken', 'Failed its last check', 'Up to date, number 14', '1 archive'])
            ->assertSeeInOrder(['Off', 'Switched off', 'Switch Off back on'])
            ->assertSee('Switch off Took Uploads')
            ->assertDontSee('Remove Off')
            ->assertSee('Add the mirror');
    }

    public function test_the_page_shows_the_hub_public_key_and_the_next_one_while_rotating(): void
    {
        $current = sodium_crypto_sign_keypair();
        $next = sodium_crypto_sign_keypair();

        config(['hub.mirrors.secret_key' => '', 'hub.mirrors.next_secret_key' => '']);
        $this->signedIn()->get('/moderation/mirrors')->assertSee('The hub has no valid signing key set');

        config(['hub.mirrors.secret_key' => B64::encode(sodium_crypto_sign_secretkey($current))]);
        $this->signedIn()->get('/moderation/mirrors')
            ->assertSee('value="'.B64::encode(sodium_crypto_sign_publickey($current)).'"', false)
            ->assertDontSee('next public key');

        config(['hub.mirrors.next_secret_key' => B64::encode(sodium_crypto_sign_secretkey($next))]);
        $this->signedIn()->get('/moderation/mirrors')
            ->assertSee('value="'.B64::encode(sodium_crypto_sign_publickey($current)).'"', false)
            ->assertSee('value="'.B64::encode(sodium_crypto_sign_publickey($next)).'"', false);
    }

    public function test_adding_trims_the_fields_and_drops_cached_pages(): void
    {
        $this->assertFalse($this->cachedPagesSurvive(function () {
            $this->signedIn()->from('/moderation/mirrors')
                ->post('/moderation/mirrors/add', ['id' => ' scary ', 'name' => ' Scary ', 'base_url' => ' https://scary.example.org/ ', 'public_key' => ' '.self::KEY.' '])
                ->assertRedirect('/moderation/mirrors')
                ->assertSessionHas('mirrorsState.ok', true);
        }));

        $row = DB::table('mirror')->where('id', 'scary')->first();
        $this->assertSame(['Scary', 'https://scary.example.org', self::KEY], [$row->name, $row->base_url, $row->public_key]);
        $this->assertSame([1, 0], [(int) $row->enabled, (int) $row->healthy], 'a new mirror gets no downloads until its first report passes');
    }

    public function test_a_refused_add_says_why_keeps_what_was_typed_and_keeps_cached_pages(): void
    {
        $this->mirror('jj-darkstars');

        $this->assertTrue($this->cachedPagesSurvive(function () {
            $this->signedIn()->from('/moderation/mirrors')
                ->post('/moderation/mirrors/add', ['id' => 'jj-darkstars', 'name' => 'X', 'base_url' => 'https://x.test', 'public_key' => self::KEY])
                ->assertSessionHas('mirrorsState', ['ok' => false, 'message' => 'Another mirror already has that ID.'])
                ->assertSessionHasInput('name', 'X');
        }));
        $this->assertSame(1, DB::table('mirror')->count());
    }

    public function test_a_public_key_already_on_the_hub_is_refused(): void
    {
        $this->mirror('jj-darkstars');

        $this->signedIn()->from('/moderation/mirrors')
            ->post('/moderation/mirrors/add', ['id' => 'x', 'name' => 'X', 'base_url' => 'https://x.example.org', 'public_key' => self::KEY])
            ->assertSessionHas('mirrorsState', ['ok' => false, 'message' => 'A mirror with that public key is already on the hub.']);

        $this->assertSame(['jj-darkstars'], DB::table('mirror')->pluck('id')->all());
    }

    public function test_an_address_without_https_is_refused(): void
    {
        $this->signedIn()->from('/moderation/mirrors')
            ->post('/moderation/mirrors/add', ['id' => 'x', 'name' => 'X', 'base_url' => 'http://x.example.org', 'public_key' => self::KEY])
            ->assertSessionHas('mirrorsState', ['ok' => false, 'message' => 'The address must start with https:// and have no query string or # part.']);

        $this->assertSame(0, DB::table('mirror')->count());
    }

    public function test_removing_a_mirror_that_took_uploads_switches_it_off_and_counts_as_done(): void
    {
        $this->mirror('jj-darkstars', uploads: 1);

        $this->signedIn()->from('/moderation/mirrors')
            ->post('/moderation/mirrors/remove', ['mirror_id' => 'jj-darkstars'])
            ->assertRedirect('/moderation/mirrors')
            ->assertSessionHas('mirrorsState.ok', true)
            ->assertSessionHas('mirrorsState.message', 'Uploads went through this mirror, so the hub keeps its record and switched it off instead. It gets no downloads or uploads.');

        $this->assertSame(0, (int) DB::table('mirror')->where('id', 'jj-darkstars')->value('enabled'));
    }

    public function test_removing_a_mirror_nothing_was_uploaded_through_deletes_it(): void
    {
        $this->mirror('jj-darkstars', copies: 1);

        $this->signedIn()->from('/moderation/mirrors')
            ->post('/moderation/mirrors/remove', ['mirror_id' => 'jj-darkstars'])
            ->assertSessionHas('mirrorsState.ok', true);

        $this->assertSame(0, DB::table('mirror')->count());
        $this->assertSame(0, DB::table('archive_mirror')->count());
    }

    public function test_switching_on_enables_the_mirror_until_its_next_report(): void
    {
        $this->mirror('off', ['enabled' => false, 'healthy' => true]);

        $this->signedIn()->from('/moderation/mirrors')
            ->post('/moderation/mirrors/enable', ['mirror_id' => 'off'])
            ->assertSessionHas('mirrorsState.ok', true);

        $row = DB::table('mirror')->where('id', 'off')->first();
        $this->assertSame([1, 0], [(int) $row->enabled, (int) $row->healthy]);
    }

    public function test_removing_a_mirror_that_is_gone_says_so(): void
    {
        $this->signedIn()->from('/moderation/mirrors')
            ->post('/moderation/mirrors/remove', ['mirror_id' => 'jj-darkstars'])
            ->assertSessionHas('mirrorsState', ['ok' => false, 'message' => 'That mirror no longer exists.']);
    }

    private function insertRequest(string $key = self::KEY): void
    {
        DB::table('mirror_request')->insert([
            'public_key' => $key, 'mirror_id' => 'new-mirror', 'name' => 'New Mirror', 'base_url' => MirrorRequestsTest::URL,
            'requested_by' => MirrorRequestsTest::USER, 'requested_at' => '2026-11-23 10:00:00', 'checked_at' => '2026-11-23 10:00:00',
        ]);
    }

    public function test_the_page_lists_requests_with_who_asked(): void
    {
        $this->mirror('jj-darkstars', ['name' => 'jj.darkstars.co.uk']);
        $this->insertRequest();
        DB::table('profile')->insert(['user_id' => MirrorRequestsTest::USER, 'display_name' => 'Operator', 'created_at' => now(), 'updated_at' => now()]);

        $this->signedIn()->get('/moderation/mirrors')
            ->assertOk()
            ->assertSeeInOrder(['Requests', 'New Mirror', 'new-mirror', MirrorRequestsTest::URL, self::KEY, 'Operator', 'Approve New Mirror', 'Reject New Mirror'])
            ->assertSee('Check the key<span class="sr-only"> of jj.darkstars.co.uk</span>', false);
    }

    public function test_the_page_says_when_there_are_no_requests(): void
    {

        $this->signedIn()->get('/moderation/mirrors')->assertSee('No mirrors are waiting to be added.');
    }

    public function test_approving_proves_the_key_then_adds_the_mirror(): void
    {
        $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $key = B64::encode(sodium_crypto_sign_publickey_from_secretkey($secret));
        $this->app->instance(Identity::class, MirrorRequestsTest::identity());
        Http::fake(['*identity.php*' => MirrorRequestsTest::identityAnswer($secret, 'new-mirror')]);
        $this->insertRequest($key);

        $this->signedIn()->from('/moderation/mirrors')
            ->post('/moderation/mirrors/requests/approve', ['public_key' => $key])
            ->assertRedirect('/moderation/mirrors')
            ->assertSessionHas('mirrorsState.ok', true);

        $this->assertSame($key, DB::table('mirror')->where('id', 'new-mirror')->value('public_key'));
        $row = DB::table('mirror_request')->first();
        $this->assertSame(['approved', self::MODERATOR], [$row->state, $row->decided_by]);
    }

    public function test_rejecting_keeps_the_request_with_the_reason(): void
    {
        $this->insertRequest();

        $this->signedIn()->from('/moderation/mirrors')
            ->post('/moderation/mirrors/requests/reject', ['public_key' => self::KEY, 'reason' => 'The mirror is not reachable from outside.'])
            ->assertSessionHas('mirrorsState', ['ok' => true, 'message' => 'Request rejected.']);

        $row = DB::table('mirror_request')->first();
        $this->assertSame(['rejected', self::MODERATOR, 'The mirror is not reachable from outside.'], [$row->state, $row->decided_by, $row->rejection_reason]);
    }

    public function test_rejecting_without_a_reason_changes_nothing(): void
    {
        $this->insertRequest();

        $this->signedIn()->from('/moderation/mirrors')
            ->post('/moderation/mirrors/requests/reject', ['public_key' => self::KEY, 'reason' => ' '])
            ->assertSessionHas('mirrorsState.ok', false);

        $row = DB::table('mirror_request')->first();
        $this->assertSame(['waiting', null, null, null], [$row->state, $row->decided_at, $row->decided_by, $row->rejection_reason]);
    }

    public function test_the_queue_lists_only_waiting_requests_and_the_form_asks_for_a_reason(): void
    {
        $this->insertRequest();
        $this->insertRequest('C'.substr(self::KEY, 1));
        DB::table('mirror_request')->where('public_key', 'C'.substr(self::KEY, 1))->update(['name' => 'Decided Mirror', 'state' => 'rejected', 'rejection_reason' => 'x']);

        $this->signedIn()->get('/moderation/mirrors')
            ->assertSee('Reject New Mirror')
            ->assertSee('name="reason" required', false)
            ->assertDontSee('Decided Mirror');
    }

    public function test_checking_a_key_reports_the_result(): void
    {
        $secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->app->instance(Identity::class, MirrorRequestsTest::identity());
        $this->mirror('jj-darkstars', ['base_url' => MirrorRequestsTest::URL, 'public_key' => B64::encode(sodium_crypto_sign_publickey_from_secretkey($secret))]);
        Http::fake(['*identity.php*' => MirrorRequestsTest::identityAnswer($secret, 'jj-darkstars')]);

        $this->signedIn()->from('/moderation/mirrors')
            ->post('/moderation/mirrors/check', ['mirror_id' => 'jj-darkstars'])
            ->assertSessionHas('mirrorsState', ['ok' => true, 'message' => 'The mirror proved it holds the key the hub has for it.']);

        $this->signedIn()->from('/moderation/mirrors')
            ->post('/moderation/mirrors/check', ['mirror_id' => 'gone'])
            ->assertSessionHas('mirrorsState.ok', false);
    }
}
