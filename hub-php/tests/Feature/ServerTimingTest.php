<?php

namespace Tests\Feature;

use App\Support\HubCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** The `Server-Timing` header on every response (#985). */
class ServerTimingTest extends TestCase
{
    private const SHAPE = '/^app;dur=\d+\.\d, db;dur=\d+\.\d;desc="(?<queries>[^"]+)", cache;desc="(?<cache>[^"]+)"$/';

    /** Two queries, one cache miss, then a hit on the same key. */
    private function knownReads(): \Closure
    {
        return function () {
            DB::select('select 1');
            DB::select('select 2');
            HubCache::remember('timing-test', [HubCache::GAMES], HubCache::HOURS, fn () => 'value');
            HubCache::remember('timing-test', [HubCache::GAMES], HubCache::HOURS, fn () => 'value');

            return 'ok';
        };
    }

    public function test_a_web_response_carries_all_three_entries_with_the_counts_of_its_reads(): void
    {
        Route::middleware('web')->get('/_timing/web', $this->knownReads());

        $header = $this->get('/_timing/web')->assertOk()->headers->get('Server-Timing');

        $this->assertMatchesRegularExpression(self::SHAPE, $header);
        preg_match(self::SHAPE, $header, $m);
        $this->assertSame('2 queries', $m['queries']);
        $this->assertSame('1 hit, 1 miss', $m['cache']);
    }

    public function test_an_api_response_carries_the_header(): void
    {
        Route::prefix('api/v1')->middleware('api')->get('/_timing', $this->knownReads());

        $header = $this->get('/api/v1/_timing')->assertOk()->headers->get('Server-Timing');

        $this->assertMatchesRegularExpression(self::SHAPE, $header);
    }

    public function test_counts_start_again_with_each_request(): void
    {
        Route::middleware('web')->get('/_timing/web', $this->knownReads());

        $this->get('/_timing/web');
        $header = $this->get('/_timing/web')->headers->get('Server-Timing');

        preg_match(self::SHAPE, $header, $m);
        $this->assertSame('2 queries', $m['queries']);
        $this->assertSame('2 hits, 0 misses', $m['cache']);
    }

    public function test_a_page_with_no_reads_says_so(): void
    {
        Route::middleware('web')->get('/_timing/none', fn () => 'ok');

        $header = $this->get('/_timing/none')->headers->get('Server-Timing');

        preg_match(self::SHAPE, $header, $m);
        $this->assertSame('0 queries', $m['queries']);
        $this->assertSame('0 hits, 0 misses', $m['cache']);
    }

    public function test_an_error_response_carries_the_header(): void
    {
        $this->assertMatchesRegularExpression(self::SHAPE, $this->get('/no-such-page-anywhere')->assertNotFound()->headers->get('Server-Timing'));
        $this->assertMatchesRegularExpression(self::SHAPE, $this->get('/api/v1/no-such-endpoint')->assertNotFound()->headers->get('Server-Timing'));
    }

    public function test_a_streamed_response_carries_the_header(): void
    {
        Route::middleware('web')->get('/_timing/stream', fn () => response()->streamDownload(fn () => print ('x'), 'x.txt'));

        $this->assertMatchesRegularExpression(self::SHAPE, $this->get('/_timing/stream')->assertOk()->headers->get('Server-Timing'));
    }
}
