<?php

namespace Tests;

use App\Auth\HubTokens;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;

abstract class TestCase extends BaseTestCase
{
    /**
     * Every test runs against a made up Supabase project, whatever the local
     * .env holds, and any HTTP call a test did not fake fails. So the suite
     * gives the same answer on a laptop pointed at production and in CI with
     * no settings at all, and can never touch the real database.
     */
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.supabase.url' => 'https://project.supabase.test',
            'hub.supabase.publishable_key' => 'sb_publishable_test',
            'hub.supabase.service_role_key' => 'service-role-test',
            'app.url' => 'http://localhost',
            'cache.default' => 'array',
            'session.driver' => 'array',
            // Tests that read the catalogue from MariaDB say so.
            'hub.games_store' => 'supabase',
            'hub.pictures_store' => 'supabase',
            'hub.maps_store' => 'supabase',
            'hub.mirrors_store' => 'supabase',
            'hub.items_store' => 'supabase',
        ]);
        // url() and Site::url() must agree on the made up origin above.
        URL::forceRootUrl('http://localhost');
        Http::preventStrayRequests();
    }

    /**
     * A hub access token for an account, as Coilbox sends after signing in.
     * Makes the account when the test has not, with the email and
     * `user_metadata` given in `$user`. The test needs the database migrated.
     *
     * @param  array{email?: string, user_metadata?: array<string, mixed>}  $user
     */
    protected function hubToken(string $userId, array $user = []): string
    {
        DB::table('auth_user')->insertOrIgnore([
            'id' => $userId,
            'email' => $user['email'] ?? null,
            'app_metadata' => '{}',
            'user_metadata' => json_encode($user['user_metadata'] ?? new \stdClass),
            'is_anonymous' => false,
            'created_at' => '2026-01-01 00:00:00.000000',
            'copied_at' => '2026-01-01 00:00:00.000000',
            'copy_hash' => '',
        ]);

        return HubTokens::start($userId)['access_token'];
    }

    /**
     * Signs the browser in to an account, as the hub's own sign in leaves
     * the session. Makes the account as {@see hubToken()} does.
     *
     * @param  array{email?: string, user_metadata?: array<string, mixed>}  $user
     */
    protected function signedInAs(string $userId, string $aal = 'aal1', array $user = []): static
    {
        $this->hubToken($userId, $user);

        return $this->withSession(['hub' => ['user_id' => $userId, 'aal' => $aal]]);
    }

    /**
     * Runs `$act` against a database with no tables, so every query fails the
     * way an unreachable MariaDB does. Removing a table instead would commit
     * on MariaDB and outlive the test.
     */
    protected function withBrokenDatabase(callable $act): mixed
    {
        $default = DB::getDefaultConnection();
        config(['database.connections.empty' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::setDefaultConnection('empty');
        try {
            return $act();
        } finally {
            DB::setDefaultConnection($default);
        }
    }
}
