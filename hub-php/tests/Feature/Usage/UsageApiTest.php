<?php

namespace Tests\Feature\Usage;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** `POST /api/v1/usage`, the app's daily anonymous usage report. */
class UsageApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('usage|127.0.0.1');
    }

    public function test_a_report_returns_204_and_counts(): void
    {
        $response = $this->postJson('/api/v1/usage', ['version' => '1.35.0', 'first_this_week' => true]);

        $response->assertNoContent();
        $this->assertSame('', $response->getContent());
        $this->assertSame(1, DB::table('app_usage')->where('period', 'day')->where('version', '1.35.0')->value('count'));
        $this->assertSame(1, DB::table('app_usage')->where('period', 'week')->where('version', '1.35.0')->value('count'));
    }

    public function test_first_this_week_defaults_to_false(): void
    {
        $this->postJson('/api/v1/usage', ['version' => '1.35.0'])->assertNoContent();

        $this->assertSame(1, DB::table('app_usage')->where('period', 'day')->count());
        $this->assertSame(0, DB::table('app_usage')->where('period', 'week')->count());
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function badVersions(): array
    {
        return [
            'missing' => [[]],
            'empty' => [['version' => '']],
            'two parts' => [['version' => '1.35']],
            'v prefix' => [['version' => 'v1.35.0']],
            'suffix' => [['version' => '1.35.0-beta']],
            'too long' => [['version' => '1234567.1234567.12345']],
            'number' => [['version' => 135]],
        ];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('badVersions')]
    public function test_a_bad_version_is_refused(array $body): void
    {
        $this->postJson('/api/v1/usage', $body)
            ->assertStatus(422)
            ->assertJsonStructure(['error']);

        $this->assertSame(0, DB::table('app_usage')->count());
    }

    public function test_a_long_but_valid_version_is_counted(): void
    {
        $this->postJson('/api/v1/usage', ['version' => '10.200.3000'])->assertNoContent();

        $this->assertSame(1, DB::table('app_usage')->where('version', '10.200.3000')->count());
    }

    public function test_a_trailing_newline_is_trimmed_and_counted(): void
    {
        $this->postJson('/api/v1/usage', ['version' => "1.35.0\n"])->assertNoContent();

        $this->assertSame(1, DB::table('app_usage')->where('version', '1.35.0')->count());
        $this->assertSame(1, DB::table('app_usage')->count());
    }

    public function test_first_this_week_must_be_a_boolean(): void
    {
        $this->postJson('/api/v1/usage', ['version' => '1.35.0', 'first_this_week' => 'yes'])->assertStatus(422);
        $this->assertSame(0, DB::table('app_usage')->count());

        $this->postJson('/api/v1/usage', ['version' => '1.35.0', 'first_this_week' => 1])->assertNoContent();
        $this->postJson('/api/v1/usage', ['version' => '1.36.0', 'first_this_week' => '1'])->assertNoContent();

        $this->assertSame(1, DB::table('app_usage')->where('period', 'week')->where('version', '1.35.0')->count());
        $this->assertSame(1, DB::table('app_usage')->where('period', 'week')->where('version', '1.36.0')->count());
    }

    public function test_the_31st_report_in_five_minutes_is_refused(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->postJson('/api/v1/usage', ['version' => '1.35.0'])->assertNoContent();
        }

        $this->postJson('/api/v1/usage', ['version' => '1.35.0'])
            ->assertStatus(429)
            ->assertJsonStructure(['error']);
    }

    public function test_preflight_answers_with_cors_headers(): void
    {
        $this->call('OPTIONS', '/api/v1/usage')
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', '*');
    }

    public function test_no_table_holds_the_address(): void
    {
        $ip = '203.0.113.7';
        $this->call('POST', '/api/v1/usage', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => $ip,
        ], json_encode(['version' => '1.35.0', 'first_this_week' => true]))->assertNoContent();

        $this->assertSame(1, DB::table('app_usage')->where('period', 'day')->count());

        foreach (Schema::getTableListing() as $listed) {
            $table = str_contains($listed, '.') ? substr($listed, strrpos($listed, '.') + 1) : $listed;
            foreach (DB::table($table)->get() as $row) {
                $this->assertStringNotContainsString($ip, json_encode($row), "Table $table holds the address");
            }
        }
    }
}
