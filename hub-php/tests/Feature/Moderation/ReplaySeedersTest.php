<?php

namespace Tests\Feature\Moderation;

use App\Domain\Replays\AutohostKeys;
use App\Domain\Replays\ReplaySeeders;
use Illuminate\Support\Facades\DB;

/** `/moderation/replay-seeders`, who may send replays of matches they were not in, and the profile flag Coilbox reads. */
class ReplaySeedersTest extends ModerationTestCase
{
    private const USER = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';

    private const OTHER = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';

    protected function setUp(): void
    {
        parent::setUp();
        $this->grantCapability();
    }

    public function test_a_signed_out_visitor_and_a_stranger_get_404_and_change_nothing(): void
    {
        DB::table('user_capability')->delete();

        $this->get('/moderation/replay-seeders')->assertNotFound();
        $this->signedIn()->get('/moderation/replay-seeders')->assertNotFound();
        $this->signedIn()->post('/moderation/replay-seeders/grant', ['user_id' => self::USER]);
        ReplaySeeders::grant(self::OTHER, self::MODERATOR);
        $this->signedIn()->post('/moderation/replay-seeders/revoke', ['user_id' => self::OTHER]);

        $this->assertFalse(ReplaySeeders::has(self::USER));
        $this->assertTrue(ReplaySeeders::has(self::OTHER));
    }

    public function test_the_page_lists_grants_with_names_and_who_granted(): void
    {
        DB::table('profile')->insert([
            ['user_id' => self::USER, 'display_name' => 'Ada', 'created_at' => now(), 'updated_at' => now()],
            ['user_id' => self::MODERATOR, 'display_name' => 'Moddy', 'created_at' => now(), 'updated_at' => now()],
        ]);
        ReplaySeeders::grant(self::USER, self::MODERATOR);

        $this->signedIn()->get('/moderation/replay-seeders')->assertOk()
            ->assertSeeText('Replay seeders')->assertSeeText('Ada')->assertSeeText('Moddy')
            ->assertSee('href="/moderation/replay-seeders"', false)
            ->assertSee('name="user_id" value="'.self::USER.'"', false);
    }

    public function test_searching_lists_matching_accounts_with_a_grant_button(): void
    {
        foreach ([[self::USER, 'Ada', '2026-11-01 10:00:00.000000'], [self::OTHER, 'Abe', '2026-11-02 10:00:00.000000']] as [$id, $name, $at]) {
            DB::table('auth_user')->insert([
                'id' => $id, 'email' => null, 'app_metadata' => '{}', 'user_metadata' => '{}', 'is_anonymous' => false,
                'created_at' => $at, 'copied_at' => '2026-01-01 00:00:00.000000', 'copy_hash' => '',
            ]);
            DB::table('profile')->insert(['user_id' => $id, 'display_name' => $name, 'created_at' => now(), 'updated_at' => now()]);
        }
        ReplaySeeders::grant(self::OTHER, self::MODERATOR);

        $this->signedIn()->get('/moderation/replay-seeders?q=a')->assertOk()
            ->assertSeeText('Grant Ada')->assertDontSeeText('Grant Abe');
    }

    public function test_granting_twice_and_revoking_say_what_happened(): void
    {

        $this->signedIn()->post('/moderation/replay-seeders/grant', ['user_id' => self::USER])
            ->assertSessionHas('replaySeedersState.ok', true);
        $this->assertSame(self::MODERATOR, DB::table('replay_seeder')->value('granted_by'));
        $this->signedIn()->post('/moderation/replay-seeders/grant', ['user_id' => self::USER])
            ->assertSessionHas('replaySeedersState.ok', false);
        $this->signedIn()->post('/moderation/replay-seeders/grant', ['user_id' => ''])
            ->assertSessionHas('replaySeedersState.ok', false);
        $this->assertSame(1, DB::table('replay_seeder')->count());

        $this->signedIn()->post('/moderation/replay-seeders/revoke', ['user_id' => self::USER])
            ->assertSessionHas('replaySeedersState.ok', true);
        $this->signedIn()->post('/moderation/replay-seeders/revoke', ['user_id' => self::USER])
            ->assertSessionHas('replaySeedersState.ok', false);
        $this->assertFalse(ReplaySeeders::has(self::USER));
    }

    public function test_a_moderator_makes_a_key_shown_once_and_revokes_it(): void
    {
        ReplaySeeders::grant(self::USER, self::MODERATOR);

        $key = $this->signedIn()->post('/moderation/replay-seeders/keys', ['user_id' => self::USER, 'label' => 'SF autohost 1'])
            ->assertSessionHas('replaySeedersState.ok', true)->getSession()->get('replaySeedersState')['key'];
        $this->assertStringStartsWith(AutohostKeys::PREFIX, $key);
        $row = DB::table('autohost_key')->first();
        $this->assertSame([self::USER, 'SF autohost 1', self::MODERATOR, hash('sha256', $key)], [$row->user_id, $row->label, $row->created_by, $row->key_hash]);

        $this->signedIn()->get('/moderation/replay-seeders')->assertOk()->assertSee($key);
        $this->signedIn()->get('/moderation/replay-seeders')->assertOk()
            ->assertSeeText('SF autohost 1')->assertSeeText('Not used yet.')->assertDontSee($key);

        $this->signedIn()->post('/moderation/replay-seeders/keys/revoke', ['id' => $row->id])->assertSessionHas('replaySeedersState.ok', true);
        $this->signedIn()->post('/moderation/replay-seeders/keys/revoke', ['id' => $row->id])->assertSessionHas('replaySeedersState.ok', false);
        $this->assertSame(0, DB::table('autohost_key')->count());
    }

    public function test_keys_need_a_grant_and_a_name_and_only_moderators_make_them(): void
    {
        $this->signedIn()->post('/moderation/replay-seeders/keys', ['user_id' => self::USER, 'label' => 'host'])
            ->assertSessionHas('replaySeedersState.ok', false);
        ReplaySeeders::grant(self::USER, self::MODERATOR);
        $this->signedIn()->post('/moderation/replay-seeders/keys', ['user_id' => self::USER, 'label' => ' '])
            ->assertSessionHas('replaySeedersState.ok', false);
        $this->assertSame(0, DB::table('autohost_key')->count());

        DB::table('user_capability')->delete();
        $this->signedIn()->post('/moderation/replay-seeders/keys', ['user_id' => self::USER, 'label' => 'host']);
        $this->assertSame(0, DB::table('autohost_key')->count());
    }

    public function test_profile_says_whether_the_caller_can_seed_replays(): void
    {
        $profile = fn () => $this->call('GET', '/api/v1/profile', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->hubToken(self::USER)])->assertOk()->json('can_seed_replays');

        $this->assertFalse($profile());
        ReplaySeeders::grant(self::USER, self::OTHER);
        $this->assertTrue($profile());
        ReplaySeeders::revoke(self::USER);
        $this->assertFalse($profile());
        $this->grantCapability('can_moderate', self::USER);
        $this->assertTrue($profile());
    }
}
