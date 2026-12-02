<?php

namespace Tests\Feature\Mirrors;

use App\Domain\Mirrors\B64;
use App\Domain\Mirrors\Identity;
use App\Domain\Mirrors\MirrorRequests;
use App\Domain\Mirrors\Signing;
use App\Supabase\Supabase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Moderation\ModerationTestCase;

/** Requests to add a mirror, from asking to approval. */
class MirrorRequestsTest extends ModerationTestCase
{
    use RefreshDatabase;

    public const USER = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';

    public const URL = 'https://mirror.example.org';

    private string $secret;

    public string $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->secret = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->key = B64::encode(sodium_crypto_sign_publickey_from_secretkey($this->secret));
    }

    public static function identity(): Identity
    {
        return new Identity(fn () => ['93.184.215.14']);
    }

    /** `identity.php` on a mirror holding $secret, or failing with $status. */
    public static function identityAnswer(string $secret, string $id = 'my-mirror', int $status = 200): callable
    {
        return function (Request $request) use ($secret, $id, $status) {
            if ($status !== 200) {
                return self::reply(['error' => 'down'], $status);
            }
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $challenge = B64::decode((string) $query['challenge']);

            return self::reply([
                'mirror_id' => $id,
                'base_url' => self::URL,
                'public_key' => B64::encode(sodium_crypto_sign_publickey_from_secretkey($secret)),
                'sig' => B64::encode(Signing::sign(Signing::CTX_IDENTITY, $challenge.self::URL, $secret)),
            ]);
        };
    }

    private function fake(array $mirrors = [], int $identityStatus = 200, array $routes = []): void
    {
        $this->supabase($routes + [
            'GET /rest/v1/mirror' => self::reply($mirrors),
            'identity.php' => self::identityAnswer($this->secret, status: $identityStatus),
        ]);
    }

    private function submit(array $overrides = []): array
    {
        $f = $overrides + ['id' => 'my-mirror', 'name' => 'My Mirror', 'url' => self::URL, 'key' => $this->key];

        return MirrorRequests::submit(self::USER, $f['id'], $f['name'], $f['url'], $f['key'], self::identity());
    }

    public function test_a_proved_request_is_stored(): void
    {
        $this->fake();

        $result = $this->submit();

        $this->assertTrue($result['ok'], $result['message']);
        $row = (array) DB::table('mirror_request')->first();
        $this->assertSame(['my-mirror', 'My Mirror', self::URL, self::USER], [$row['mirror_id'], $row['name'], $row['base_url'], $row['requested_by']]);
    }

    public function test_bad_fields_are_refused_before_any_request(): void
    {
        $this->fake();

        foreach ([
            ['id' => 'Bad_ID'], ['id' => '-x'], ['id' => str_repeat('a', 65)],
            ['name' => ''], ['name' => str_repeat('n', 129)], ['name' => "line\nbreak"], ['name' => "\xff"],
            ['url' => 'http://mirror.example.org'], ['url' => self::URL.'/'],
            ['key' => 'short'], ['key' => str_repeat('!', 43)],
        ] as $overrides) {
            $result = $this->submit($overrides);
            $this->assertFalse($result['ok'], json_encode($overrides));
            $this->assertSame(array_key_first($overrides), $result['field'] ?? null, json_encode($overrides));
        }
        $this->assertSame([], $this->sent);
        $this->assertSame(0, DB::table('mirror_request')->count());
    }

    public function test_an_id_or_key_already_on_the_hub_is_refused(): void
    {
        $this->fake([['id' => 'my-mirror', 'public_key' => 'x']]);
        $this->assertSame('Another mirror already has that ID.', $this->submit()['message']);

        $this->fake([['id' => 'other', 'public_key' => $this->key]]);
        $this->assertSame('A mirror with that public key is already on the hub.', $this->submit()['message']);

        $this->assertSame(0, DB::table('mirror_request')->count());
    }

    public function test_a_failed_identity_check_stores_nothing(): void
    {
        $this->fake(identityStatus: 404);

        $result = $this->submit();

        $this->assertFalse($result['ok']);
        $this->assertSame(Identity::MESSAGES['unreachable'], $result['message']);
        $this->assertSame(0, DB::table('mirror_request')->count());
    }

    public function test_asking_again_replaces_the_earlier_request(): void
    {
        $this->fake();
        $this->submit(['name' => 'First']);
        $this->submit(['name' => 'Second']);

        $this->assertSame(['Second'], DB::table('mirror_request')->pluck('name')->all());
    }

    public function test_asking_again_after_approval_does_not_put_the_request_back_to_waiting(): void
    {
        $this->fake();
        $this->submit();
        $this->fake(routes: ['POST /rpc/moderation_add_mirror' => self::reply('added')]);
        MirrorRequests::approve(Supabase::forToken('access'), self::MODERATOR, $this->key, self::identity());

        $result = $this->submit(['name' => 'Again']);

        $this->assertFalse($result['ok']);
        $row = DB::table('mirror_request')->first();
        $this->assertSame(['approved', self::MODERATOR, 'My Mirror'], [$row->state, $row->decided_by, $row->name]);
        $this->assertSame([], MirrorRequests::pending());
    }

    public function test_pending_names_the_requester(): void
    {
        $this->fake();
        $this->submit();
        DB::table('profile')->insert(['user_id' => self::USER, 'display_name' => 'Operator', 'created_at' => now(), 'updated_at' => now()]);

        $pending = MirrorRequests::pending();

        $this->assertCount(1, $pending);
        $this->assertSame('Operator', $pending[0]['requester']);
    }

    public function test_approve_rechecks_identity(): void
    {
        $this->fake();
        $this->submit();
        $this->fake(identityStatus: 500);

        $result = MirrorRequests::approve(Supabase::forToken('access'), self::MODERATOR, $this->key, self::identity());

        $this->assertFalse($result['ok']);
        $this->assertSame(1, DB::table('mirror_request')->count());
        $this->assertSame([], $this->sentWrites());
    }

    public function test_approve_adds_the_mirror_and_keeps_the_request_as_approved(): void
    {
        $this->fake();
        $this->submit();
        $this->fake(routes: ['POST /rpc/moderation_add_mirror' => self::reply('added')]);

        $result = MirrorRequests::approve(Supabase::forToken('access'), self::MODERATOR, $this->key, self::identity());

        $this->assertTrue($result['ok'], $result['message']);
        $row = DB::table('mirror_request')->first();
        $this->assertSame(['approved', self::MODERATOR, null], [$row->state, $row->decided_by, $row->rejection_reason]);
        $this->assertNotNull($row->decided_at);
        $this->assertSame([], MirrorRequests::pending());
        $this->assertFalse(MirrorRequests::approve(Supabase::forToken('access'), self::MODERATOR, $this->key, self::identity())['ok']);
        $add = collect($this->sent)->first(fn (Request $r) => str_contains($r->url(), 'moderation_add_mirror'));
        $this->assertSame(['p_id' => 'my-mirror', 'p_name' => 'My Mirror', 'p_base_url' => self::URL, 'p_public_key' => $this->key], $add->data());
    }

    public function test_approve_keeps_the_request_when_the_hub_refuses_the_mirror(): void
    {
        $this->fake();
        $this->submit();
        $this->fake(routes: ['POST /rpc/moderation_add_mirror' => self::reply('id_taken')]);

        $result = MirrorRequests::approve(Supabase::forToken('access'), self::MODERATOR, $this->key, self::identity());

        $this->assertSame(['ok' => false, 'message' => 'Another mirror already has that ID.'], $result);
        $this->assertSame('waiting', DB::table('mirror_request')->value('state'));
    }

    public function test_reject_keeps_the_request_with_its_reason(): void
    {
        $this->fake();
        $this->submit();

        $this->assertTrue(MirrorRequests::reject(self::MODERATOR, $this->key, '  Your server did not answer.  ')['ok']);
        $row = DB::table('mirror_request')->first();
        $this->assertSame(['rejected', self::MODERATOR, 'Your server did not answer.'], [$row->state, $row->decided_by, $row->rejection_reason]);
        $this->assertNotNull($row->decided_at);
        $this->assertSame([], MirrorRequests::pending());
        $this->assertFalse(MirrorRequests::reject(self::MODERATOR, $this->key, 'Again')['ok']);
    }

    public function test_reject_needs_a_reason_of_a_sensible_length(): void
    {
        $this->fake();
        $this->submit();

        foreach (['', '   ', str_repeat('a', MirrorRequests::REASON_MAX + 1)] as $reason) {
            $this->assertFalse(MirrorRequests::reject(self::MODERATOR, $this->key, $reason)['ok']);
        }
        $this->assertSame('waiting', DB::table('mirror_request')->value('state'));
    }

    public function test_asking_again_after_a_rejection_puts_the_request_back_to_waiting(): void
    {
        $this->fake();
        $this->submit();
        MirrorRequests::reject(self::MODERATOR, $this->key, 'No.');

        $this->submit(['name' => 'Second try']);

        $row = DB::table('mirror_request')->first();
        $this->assertSame(['waiting', null, null, null, 'Second try'], [$row->state, $row->decided_at, $row->decided_by, $row->rejection_reason, $row->name]);
        $this->assertCount(1, MirrorRequests::pending());
    }

    public function test_mine_lists_only_the_persons_own_requests_in_every_state(): void
    {
        foreach ([
            ['mine-waiting', self::USER, 'waiting', '2026-12-03 10:00:00', null],
            ['mine-approved', self::USER, 'approved', '2026-12-02 10:00:00', null],
            ['mine-rejected', self::USER, 'rejected', '2026-12-01 10:00:00', 'No.'],
            ['theirs', self::MODERATOR, 'waiting', '2026-12-04 10:00:00', null],
        ] as [$id, $user, $state, $at, $reason]) {
            DB::table('mirror_request')->insert([
                'public_key' => B64::encode(random_bytes(32)), 'mirror_id' => $id, 'name' => $id, 'base_url' => self::URL,
                'requested_by' => $user, 'requested_at' => $at, 'checked_at' => $at,
                'state' => $state, 'decided_at' => $state === 'waiting' ? null : $at, 'rejection_reason' => $reason,
            ]);
        }

        $mine = MirrorRequests::mine(self::USER);

        $this->assertSame(['mine-waiting', 'mine-approved', 'mine-rejected'], array_column($mine, 'mirror_id'));
        $this->assertSame(['waiting', 'approved', 'rejected'], array_column($mine, 'state'));
        $this->assertSame('No.', $mine[2]['rejection_reason']);
    }

    public function test_approve_adds_nothing_when_the_request_was_decided_or_changed_first(): void
    {
        $this->fake();
        $this->submit();
        MirrorRequests::reject(self::MODERATOR, $this->key, 'No.');
        $this->fake(routes: ['POST /rpc/moderation_add_mirror' => self::reply('added')]);

        $result = MirrorRequests::approve(Supabase::forToken('access'), self::MODERATOR, $this->key, self::identity());

        $this->assertFalse($result['ok']);
        $this->assertSame('rejected', DB::table('mirror_request')->value('state'));
        $this->assertFalse(collect($this->sent)->contains(fn (Request $r) => str_contains($r->url(), 'moderation_add_mirror')));
    }

    public function test_check_mirror_reports_whether_the_key_is_proved(): void
    {
        $this->fake();
        $mirror = ['id' => 'my-mirror', 'base_url' => self::URL, 'public_key' => $this->key];
        $this->assertTrue(MirrorRequests::checkMirror($mirror, self::identity())['ok']);

        $this->fake(identityStatus: 404);
        $this->assertFalse(MirrorRequests::checkMirror($mirror, self::identity())['ok']);
    }
}
