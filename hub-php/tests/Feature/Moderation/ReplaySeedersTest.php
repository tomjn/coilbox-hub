<?php

namespace Tests\Feature\Moderation;

use App\Domain\Replays\AutohostKeys;
use App\Domain\Replays\ReplaySeeders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

/** `/moderation/replay-seeders`, who may send replays of matches they were not in, and the profile flag Coilbox reads. */
class ReplaySeedersTest extends ModerationTestCase
{
    use RefreshDatabase;

    private const USER = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';

    private const OTHER = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';

    public function test_a_signed_out_visitor_and_a_stranger_get_404_and_write_nothing(): void
    {
        $this->supabase(moderator: false);

        $this->get('/moderation/replay-seeders')->assertNotFound();
        $this->signedIn()->get('/moderation/replay-seeders')->assertNotFound();
        $this->signedIn()->post('/moderation/replay-seeders/grant', ['user_id' => self::USER]);
        ReplaySeeders::grant(self::OTHER, self::MODERATOR);
        $this->signedIn()->post('/moderation/replay-seeders/revoke', ['user_id' => self::OTHER]);

        $this->assertFalse(ReplaySeeders::has(self::USER));
        $this->assertTrue(ReplaySeeders::has(self::OTHER));
        $this->assertSame([], $this->sentWrites());
    }

    public function test_the_page_lists_grants_with_names_and_who_granted(): void
    {
        $this->supabase();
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
        $this->supabase(['POST /rpc/moderator_accounts' => self::reply([
            ['id' => self::USER, 'display_name' => 'Ada', 'created_at' => '2026-11-01T10:00:00+00:00', 'capabilities' => []],
            ['id' => self::OTHER, 'display_name' => 'Bob', 'created_at' => '2026-11-02T10:00:00+00:00', 'capabilities' => []],
        ])]);
        ReplaySeeders::grant(self::OTHER, self::MODERATOR);

        $this->signedIn()->get('/moderation/replay-seeders?q=a')->assertOk()
            ->assertSeeText('Grant Ada')->assertDontSeeText('Grant Bob');
    }

    public function test_granting_twice_and_revoking_say_what_happened(): void
    {
        $this->supabase();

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
        $this->supabase();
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
        $this->supabase();
        $this->signedIn()->post('/moderation/replay-seeders/keys', ['user_id' => self::USER, 'label' => 'host'])
            ->assertSessionHas('replaySeedersState.ok', false);
        ReplaySeeders::grant(self::USER, self::MODERATOR);
        $this->signedIn()->post('/moderation/replay-seeders/keys', ['user_id' => self::USER, 'label' => ' '])
            ->assertSessionHas('replaySeedersState.ok', false);
        $this->assertSame(0, DB::table('autohost_key')->count());

        $this->supabase(moderator: false);
        $this->signedIn()->post('/moderation/replay-seeders/keys', ['user_id' => self::USER, 'label' => 'host']);
        $this->assertSame(0, DB::table('autohost_key')->count());
    }

    public function test_profile_says_whether_the_caller_can_seed_replays(): void
    {
        $profile = function (bool $moderator) {
            $this->supabase([
                '/auth/v1/user' => self::reply(['id' => self::USER]),
                'POST /rpc/is_moderator' => self::reply($moderator),
            ]);

            return $this->call('GET', '/api/v1/profile', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer tok'])->assertOk()->json('can_seed_replays');
        };

        $this->assertFalse($profile(false));
        ReplaySeeders::grant(self::USER, self::OTHER);
        $this->assertTrue($profile(false));
        ReplaySeeders::revoke(self::USER);
        $this->assertTrue($profile(true));
    }
}
