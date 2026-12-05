<?php

namespace Tests\Feature\Moderation;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * A signed in session and moderator capability rows for the moderation pages.
 * Tests seed the real tables and assert on the rows the pages leave behind.
 */
abstract class ModerationTestCase extends TestCase
{
    use RefreshDatabase;

    protected const MODERATOR = 'cccccccc-cccc-cccc-cccc-cccccccccccc';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
    }

    /** A signed in session, the way HubSession stores one. */
    protected function signedIn(string $aal = 'aal1'): static
    {
        return $this->signedInAs(self::MODERATOR, $aal, ['email' => 'mod@example.com']);
    }

    /** Gives an account a capability, by default the moderator one. */
    protected function grantCapability(string $capability = 'can_moderate', string $userId = self::MODERATOR): void
    {
        $this->hubToken($userId);
        DB::table('user_capability')->insertOrIgnore([
            'user_id' => $userId,
            'capability' => $capability,
            'granted_at' => '2026-01-01 00:00:00.000000',
        ]);
    }

    /** Makes the moderator an account who must enter a code in each session. */
    protected function requireSecondFactor(string $userId = self::MODERATOR): void
    {
        $this->hubToken($userId);
        DB::table('auth_factor')->insert([
            'id' => 'f0000000-0000-4000-8000-000000000001',
            'user_id' => $userId,
            'friendly_name' => 'Phone',
            'secret' => 'x',
            'status' => 'verified',
            'created_at' => '2026-10-01 10:00:00.000000',
            'updated_at' => '2026-10-01 10:00:00.000000',
        ]);
    }

    /** Row counts of every table, to show that a refused request wrote nothing. @return array<string, int> */
    protected function rowCounts(): array
    {
        $counts = [];
        foreach (Schema::getTableListing() as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }
}
