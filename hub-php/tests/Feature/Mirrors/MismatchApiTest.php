<?php

namespace Tests\Feature\Mirrors;

use App\Domain\Mirrors\Mismatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** `POST /api/v1/archives/mismatch`, against the hub's database. */
class MismatchApiTest extends TestCase
{
    use RefreshDatabase;

    private const ARCHIVE = 'dddddddd-0000-4000-8000-000000000001';

    private const IP = '203.0.113.7';

    private function send(mixed $body): TestResponse
    {
        $raw = is_string($body) ? $body : json_encode($body);

        return $this->call('POST', '/api/v1/archives/mismatch', [], [], [], ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => self::IP], $raw);
    }

    private static function report(): array
    {
        return ['sha256' => str_repeat('ab', 32), 'found' => ['internal_name' => 'Other Map', 'shortname' => null]];
    }

    /** A listed map archive with the hash the report names. */
    private function archive(string $state = 'listed'): void
    {
        DB::table('archive')->insert([
            'id' => self::ARCHIVE, 'sha256' => str_repeat('ab', 32), 'filename' => 'Comet Catcher 1.8.sd7', 'filename_lower' => 'comet catcher 1.8.sd7',
            'kind' => 'map', 'internal_name' => 'Comet Catcher 1.8', 'version' => '', 'shortname' => null, 'author' => null,
            'description' => null, 'size' => 43, 'uploader' => null, 'state' => $state, 'game_id' => null,
            'upload_mirror_id' => null, 'reserved_until' => null, 'listed_at' => '2026-11-18 10:00:00.000000',
            'created_at' => '2026-11-18 09:00:00.000000', 'updated_at' => '2026-11-18 10:00:00.000000',
        ]);
    }

    public function test_a_report_is_recorded_with_the_socket_address_and_answered_202(): void
    {
        $this->archive();

        $response = $this->send(self::report());

        $response->assertStatus(202)->assertExactJson(['outcome' => 'recorded']);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $row = DB::table('archive_mismatch')->first();
        $this->assertSame(self::ARCHIVE, $row->archive_id);
        $this->assertSame(self::IP, $row->ip);
        $this->assertSame(['internal_name' => 'Other Map'], json_decode($row->found, true));
    }

    public function test_the_same_address_reporting_again_gets_already_and_adds_no_row(): void
    {
        $this->archive();
        $this->send(self::report())->assertStatus(202);

        $this->send(['found' => ['version' => '9']] + self::report())->assertStatus(200)->assertExactJson(['outcome' => 'already']);

        $this->assertSame(1, DB::table('archive_mismatch')->count());
    }

    public function test_a_hash_the_hub_does_not_list_is_404(): void
    {
        $this->archive('failed');

        $response = $this->send(self::report())->assertStatus(404);

        $this->assertSame('unknown_archive', $response->json('reason'));
        $this->assertSame(0, DB::table('archive_mismatch')->count());
    }

    public function test_a_report_that_agrees_with_the_hub_is_422(): void
    {
        $this->archive();

        $response = $this->send(['sha256' => str_repeat('ab', 32), 'found' => ['internal_name' => 'Comet Catcher 1.8']])->assertStatus(422);

        $this->assertSame('agrees', $response->json('reason'));
        $this->assertSame(0, DB::table('archive_mismatch')->count());
    }

    public function test_an_address_past_twenty_reports_an_hour_is_429(): void
    {
        $this->archive();
        for ($i = 0; $i < 20; $i++) {
            DB::table('archive_mismatch')->insert([
                'archive_id' => self::ARCHIVE, 'found' => '{"version":"x"}', 'ip' => self::IP, 'created_at' => now()->format('Y-m-d H:i:s.u'),
                'handled_at' => now()->format('Y-m-d H:i:s.u'), 'handled_how' => 'dismissed',
            ]);
        }

        $response = $this->send(self::report())->assertStatus(429);

        $this->assertSame('rate_limited', $response->json('reason'));
        $this->assertSame(20, DB::table('archive_mismatch')->count());
    }

    public function test_the_database_failing_is_503(): void
    {
        $this->withBrokenDatabase(fn () => $this->send(self::report())->assertStatus(503)->assertJson(['reason' => 'unavailable']));
    }

    public function test_a_body_past_the_cap_is_413_and_nothing_is_recorded(): void
    {
        $this->archive();

        $this->send(str_repeat(' ', Mismatch::MAX_BODY_BYTES + 1))->assertStatus(413);

        $this->assertSame(0, DB::table('archive_mismatch')->count());
    }

    /** @return array<string, array{mixed}> */
    public static function broken(): array
    {
        $ok = self::report();

        return [
            'not json' => ['nonsense'],
            'a list' => [[1]],
            'sha256 upper case' => [[...$ok, 'sha256' => str_repeat('AB', 32)]],
            'found missing' => [['sha256' => $ok['sha256']]],
            'found a list' => [[...$ok, 'found' => ['x']]],
            'found empty' => [[...$ok, 'found' => (object) []]],
            'found an unknown field' => [[...$ok, 'found' => ['author' => 'x']]],
            'found kind unknown' => [[...$ok, 'found' => ['kind' => 'mod']]],
            'found version a number' => [[...$ok, 'found' => ['version' => 2]]],
            'found name too long' => [[...$ok, 'found' => ['internal_name' => str_repeat('a', 257)]]],
            'found name null' => [[...$ok, 'found' => ['internal_name' => null]]],
        ];
    }

    #[DataProvider('broken')]
    public function test_a_broken_report_is_400_and_nothing_is_recorded(mixed $body): void
    {
        $this->archive();

        $this->send($body)->assertStatus(400)->assertJson(['reason' => 'bad_request']);

        $this->assertSame(0, DB::table('archive_mismatch')->count());
    }
}
