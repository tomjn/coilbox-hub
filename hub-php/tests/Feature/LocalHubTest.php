<?php

namespace Tests\Feature;

use App\Auth\HubSession;
use App\Auth\LocalSignIn;
use App\Data\Data;
use App\Data\DataException;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** A hub on a developer's machine: local sign in and the sample catalogue. */
class LocalHubTest extends TestCase
{
    use RefreshDatabase;

    public function test_local_sign_in_does_not_exist_in_testing(): void
    {
        $this->withoutMiddleware(ValidateCsrfToken::class)
            ->post('/auth/local', ['name' => 'dev'])->assertNotFound();
        $this->get('/sign-in')->assertOk()->assertDontSee('Local sign in');
    }

    public function test_local_sign_in_does_not_exist_in_production(): void
    {
        $this->registerLocalRoutes('production');
        $this->withoutMiddleware(ValidateCsrfToken::class)
            ->post('/auth/local', ['name' => 'dev'])->assertNotFound();
        $this->assertFalse(LocalSignIn::allowed('127.0.0.1'));
        $this->get('/sign-in')->assertOk()->assertDontSee('Local sign in');
    }

    public function test_local_sign_in_signs_a_name_in_to_the_same_account_each_time(): void
    {
        $this->registerLocalRoutes('local');
        $this->get('/sign-in')->assertOk()->assertSee('Local sign in');

        $this->withoutMiddleware(ValidateCsrfToken::class)
            ->post('/auth/local', ['name' => 'Dev', 'next' => '/widgets/new'])
            ->assertRedirect('/widgets/new');
        $first = HubSession::userId();
        $this->assertNotNull($first);
        $this->assertSame('Dev', DB::table('profile')->where('user_id', $first)->value('display_name'));

        HubSession::signOut();
        $this->withoutMiddleware(ValidateCsrfToken::class)
            ->post('/auth/local', ['name' => 'dev'])->assertRedirect('/');
        $this->assertSame($first, HubSession::userId());
        $this->assertSame(1, DB::table('auth_identity')->where('provider', LocalSignIn::PROVIDER)->count());
    }

    public function test_local_sign_in_refuses_another_machine(): void
    {
        $this->registerLocalRoutes('local');
        $this->withoutMiddleware(ValidateCsrfToken::class)
            ->withServerVariables(['REMOTE_ADDR' => '203.0.113.7'])
            ->post('/auth/local', ['name' => 'dev'])->assertNotFound();
        $this->assertSame(0, DB::table('auth_identity')->where('provider', LocalSignIn::PROVIDER)->count());
    }

    public function test_local_sign_in_refuses_a_bad_name(): void
    {
        $this->registerLocalRoutes('local');
        $this->withoutMiddleware(ValidateCsrfToken::class)
            ->post('/auth/local', ['name' => '<script>'])->assertRedirect();
        $this->assertNull(HubSession::userId());
        $this->assertSame(0, DB::table('auth_identity')->where('provider', LocalSignIn::PROVIDER)->count());
    }

    public function test_the_seeder_gives_a_catalogue_with_a_logo(): void
    {
        $this->app['env'] = 'local';
        $this->seed(DatabaseSeeder::class);
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(3, DB::table('game')->count());
        $this->get('/games')->assertOk()->assertSee('Sample Skirmish')->assertSee('Sample Conquest');
        $logo = DB::table('game')->where('shortname', 'sample-skirmish')->first();
        $this->get('/assets/games/sample-skirmish/logo/'.$logo->logo_hash)
            ->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_a_local_hub_serves_the_sample_games_from_its_own_database(): void
    {
        $this->app['env'] = 'local';
        $this->seed(DatabaseSeeder::class);

        $this->get('/games')->assertOk()->assertSee('Sample Skirmish');
        $this->get('/api/v1/games')->assertOk()->assertJsonPath('games.0.shortname', 'sample-conquest');
        $this->assertSame([], DB::table('game')->where('shortname', 'nobody')->pluck('id')->all());
    }

    public function test_a_local_profile_page_loads(): void
    {
        $this->registerLocalRoutes('local');
        $this->withoutMiddleware(ValidateCsrfToken::class)->post('/auth/local', ['name' => 'Dev']);
        $userId = HubSession::userId();

        $this->followingRedirects()->get('/profile/'.$userId)->assertOk()->assertSee('Dev');
    }

    public function test_only_the_admin_client_is_the_service_role(): void
    {
        $userId = '11111111-1111-4111-8111-111111111111';

        $admin = Data::admin();
        $this->assertSame('service_role', $admin->role());
        $others = [
            'anon' => [Data::anon()],
            'authenticated' => [Data::forUser($userId, 'aal1'), Data::forUser($userId, 'aal2')],
        ];
        foreach ($others as $role => $clients) {
            foreach ($clients as $client) {
                $this->assertSame($role, $client->role());
                $this->assertThrows(
                    fn () => $client->from('map_source_conflict')->select('*')->get(),
                    DataException::class,
                    'permission denied for table map_source_conflict',
                );
            }
        }
        $this->assertIsArray($admin->from('map_source_conflict')->select('*')->get());
    }

    public function test_the_seeder_refuses_production(): void
    {
        $this->app['env'] = 'production';
        $this->expectException(\RuntimeException::class);
        (new DatabaseSeeder)->run();
    }

    /** Loads `routes/web/local.php` again, as booting in `$env` would. */
    private function registerLocalRoutes(string $env): void
    {
        $this->app['env'] = $env;
        require base_path('routes/web/local.php');
        app('router')->getRoutes()->refreshNameLookups();
    }
}
