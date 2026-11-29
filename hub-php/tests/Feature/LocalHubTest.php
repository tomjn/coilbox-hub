<?php

namespace Tests\Feature;

use App\Auth\HubSession;
use App\Auth\LocalSignIn;
use App\Supabase\Local\DataMove;
use App\Supabase\Local\GameStore;
use App\Supabase\Local\ItemStore;
use App\Supabase\Local\MapStore;
use App\Supabase\Local\MirrorStore;
use App\Supabase\Local\PictureStore;
use App\Supabase\Local\SignInStore;
use App\Supabase\Local\TokenStore;
use App\Supabase\Supabase;
use App\Supabase\SupabaseException;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** A hub on a developer's machine needs no Supabase (#723). */
class LocalHubTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, class-string<DataMove>> config key to store */
    private const STORES = [
        'hub.games_store' => GameStore::class,
        'hub.pictures_store' => PictureStore::class,
        'hub.maps_store' => MapStore::class,
        'hub.mirrors_store' => MirrorStore::class,
        'hub.items_store' => ItemStore::class,
        'hub.signin_store' => SignInStore::class,
        'hub.tokens_store' => TokenStore::class,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        // `data_move` decides, as it does with a developer's .env and in production.
        config(array_fill_keys(array_keys(self::STORES), null));
        Http::fake(fn () => throw new \RuntimeException('A local hub must not call Supabase.'));
    }

    /** @return array<string, array{string}> */
    public static function environments(): array
    {
        return ['local' => ['local'], 'production' => ['production']];
    }

    public function test_locally_every_area_with_no_data_move_row_is_in_mariadb(): void
    {
        $this->app['env'] = 'local';
        $this->assertSame(0, DB::table('data_move')->count());
        foreach (self::STORES as $store) {
            $this->assertSame(DataMove::MARIADB, $store::fresh(), $store);
        }
    }

    /** @return array<string, array{string}> */
    public static function otherEnvironments(): array
    {
        return ['production' => ['production'], 'testing' => ['testing']];
    }

    #[DataProvider('otherEnvironments')]
    public function test_elsewhere_an_area_with_no_data_move_row_is_still_in_supabase(string $env): void
    {
        $this->app['env'] = $env;
        foreach (self::STORES as $store) {
            $this->assertSame(DataMove::SUPABASE, $store::fresh(), $store);
        }
    }

    #[DataProvider('environments')]
    public function test_a_data_move_row_still_decides(string $env): void
    {
        $this->app['env'] = $env;
        foreach (self::STORES as $store) {
            $store::set(DataMove::SUPABASE);
            $this->assertSame(DataMove::SUPABASE, $store::fresh(), $store);
            $store::set(DataMove::MARIADB);
            $this->assertSame(DataMove::MARIADB, $store::fresh(), $store);
        }
    }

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

    public function test_with_no_supabase_settings_a_local_hub_still_reads_and_writes_its_data(): void
    {
        $this->app['env'] = 'local';
        config(['hub.supabase.url' => '', 'hub.supabase.publishable_key' => '', 'hub.supabase.service_role_key' => '']);
        $this->seed(DatabaseSeeder::class);

        $this->assertFalse(Supabase::configured());
        $this->assertTrue(Supabase::readable());
        $this->get('/games')->assertOk()->assertSee('Sample Skirmish');
        $this->get('/api/v1/games')->assertOk()->assertJsonPath('games.0.shortname', 'sample-conquest');
        $this->assertSame([], Supabase::admin()->from('game')->select('id')->eq('shortname', 'nobody')->get());
    }

    public function test_with_no_supabase_settings_a_profile_page_loads(): void
    {
        $this->registerLocalRoutes('local');
        config(['hub.supabase.url' => '', 'hub.supabase.publishable_key' => '', 'hub.supabase.service_role_key' => '']);
        $this->withoutMiddleware(ValidateCsrfToken::class)->post('/auth/local', ['name' => 'Dev']);
        $userId = HubSession::userId();

        $this->followingRedirects()->get('/profile/'.$userId)->assertOk()->assertSee('Dev');
    }

    public function test_with_no_service_role_key_only_the_admin_client_is_the_service_role(): void
    {
        $this->app['env'] = 'local';
        config(['hub.supabase.url' => '', 'hub.supabase.publishable_key' => '', 'hub.supabase.service_role_key' => '']);
        $userId = '11111111-1111-4111-8111-111111111111';

        $admin = Supabase::admin();
        foreach ([$admin, $admin->remote(), $admin->withTimeout(1)] as $client) {
            $this->assertSame('service_role', $client->role());
        }
        $others = [
            'anon' => [Supabase::anon()],
            'authenticated' => [Supabase::forToken('token', $userId), Supabase::forUser($userId, 'aal2')],
        ];
        foreach ($others as $role => $clients) {
            foreach ($clients as $client) {
                foreach ([$client, $client->remote(), $client->withTimeout(1)] as $copy) {
                    $this->assertSame($role, $copy->role());
                }
                $this->assertThrows(
                    fn () => $client->from('asset_licence')->select('*')->get(),
                    SupabaseException::class,
                    'permission denied for table asset_licence',
                );
            }
        }
        $this->assertIsArray($admin->from('asset_licence')->select('*')->get());
    }

    public function test_elsewhere_no_supabase_settings_still_means_nothing_to_read(): void
    {
        config(['hub.supabase.url' => '', 'hub.supabase.publishable_key' => '', 'hub.supabase.service_role_key' => '']);

        $this->assertFalse(Supabase::readable());
        $this->expectExceptionMessage('SUPABASE_SERVICE_ROLE_KEY is not set');
        Supabase::admin();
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
