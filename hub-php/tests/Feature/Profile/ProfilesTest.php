<?php

namespace Tests\Feature\Profile;

use App\Data\Data;
use App\Data\DataException;
use App\Domain\Account\Caller;
use App\Domain\Account\NotAllowed;
use App\Domain\Profile\Profiles;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Display names, read and changed with the query builder (#1012). */
class ProfilesTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 'aaaaaaaa-0000-4000-8000-00000000000a';

    private const STRANGER = 'bbbbbbbb-0000-4000-8000-00000000000b';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        foreach ([self::OWNER => 'Owner', self::STRANGER => 'Stranger'] as $id => $name) {
            DB::table('profile')->insert(['user_id' => $id, 'display_name' => $name, 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000']);
        }
    }

    private function nameOf(string $userId): ?string
    {
        return DB::table('profile')->where('user_id', $userId)->value('display_name');
    }

    public function test_an_account_changes_its_own_name(): void
    {
        $this->assertNull(Profiles::rename(Caller::account(self::OWNER, 'aal1'), self::OWNER, 'Owner the Second'));
        $this->assertSame('Owner the Second', $this->nameOf(self::OWNER));
    }

    public function test_nobody_changes_somebody_elses_name(): void
    {
        foreach (['a stranger' => Caller::account(self::STRANGER, 'aal2'), 'a signed out visitor' => Caller::nobody(), 'the admin client' => Caller::server(), 'no session' => null] as $who => $session) {
            try {
                Profiles::rename($session, self::OWNER, 'Taken over');
                $this->fail($who.' changed the name');
            } catch (NotAllowed) {
            }
        }
        $this->assertSame('Owner', $this->nameOf(self::OWNER));
    }

    public function test_a_name_held_in_any_case_is_taken(): void
    {
        $this->assertSame(Profiles::TAKEN, Profiles::rename(Caller::account(self::OWNER, 'aal1'), self::OWNER, 'sTrAnGeR'));
        $this->assertSame('Owner', $this->nameOf(self::OWNER));
    }

    public function test_saving_the_same_name_again_is_saved(): void
    {
        $this->signedInAs(self::OWNER)->post('/account/rename', ['displayName' => 'Owner'])->assertSessionHas('rename.saved', 'Owner');
        $this->signedInAs(self::OWNER)->post('/account/rename', ['displayName' => 'OWNER'])->assertSessionHas('rename.saved', 'OWNER');
        $this->assertSame('OWNER', $this->nameOf(self::OWNER));
    }

    public function test_a_name_outside_2_to_40_characters_once_trimmed_is_refused(): void
    {
        $session = Caller::account(self::OWNER, 'aal1');
        $this->assertSame(Profiles::OUT_OF_RANGE, Profiles::rename($session, self::OWNER, ' x '));
        $this->assertSame(Profiles::OUT_OF_RANGE, Profiles::rename($session, self::OWNER, str_repeat('x', 41)));
        $this->signedInAs(self::OWNER)->post('/account/rename', ['displayName' => 'x'])
            ->assertSessionHas('rename.error', 'Your display name must be at least 2 characters.');
        $this->assertSame('Owner', $this->nameOf(self::OWNER));
    }

    public function test_an_account_with_no_profile_saves_nothing(): void
    {
        $fresh = 'cccccccc-0000-4000-8000-00000000000c';
        $this->assertSame(Profiles::MISSING, Profiles::rename(Caller::account($fresh, 'aal1'), $fresh, 'Newcomer'));
        $this->assertSame(0, DB::table('profile')->where('user_id', $fresh)->count());
    }

    public function test_names_are_read_by_id_and_found_in_any_case(): void
    {
        $this->assertSame('Stranger', Profiles::name(self::STRANGER));
        $this->assertNull(Profiles::name('dddddddd-0000-4000-8000-00000000000d'));
        $this->assertEqualsCanonicalizing([self::OWNER => 'Owner', self::STRANGER => 'Stranger'], Profiles::names([self::OWNER, self::STRANGER, self::OWNER, 'nobody']));
        $this->assertSame([], Profiles::names([]));
        $this->assertSame(self::STRANGER, Profiles::idForName('STRANGER'));
        $this->assertNull(Profiles::idForName('Stran%'));
    }

    public function test_the_data_client_refuses_the_profile_and_capability_tables(): void
    {
        foreach (['profile', 'user_capability'] as $table) {
            foreach ([Data::anon(), Data::forUser(self::OWNER, 'aal1'), Data::admin()] as $client) {
                try {
                    $client->from($table)->select('*')->get();
                    $this->fail($client->role().' read '.$table);
                } catch (DataException $e) {
                    $this->assertSame('PGRST205', $e->errorCode);
                }
            }
        }
    }
}
