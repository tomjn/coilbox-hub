<?php

namespace Tests\Unit\Assets;

use App\Domain\Account\Caller;
use App\Domain\Account\NotAllowed;
use App\Domain\Assets\Staging;
use App\Domain\Promotion\PromotionJob;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Only the hub's own code reads and writes the staged pictures (#1013). */
class StagingTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = 'units/bar/buildpic/abc.webp';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('staged');
    }

    public function test_the_server_writes_and_reads_a_staged_picture(): void
    {
        Staging::put(Caller::server(), '/'.self::PATH, 'bytes', 'image/webp');

        $this->assertSame('bytes', Staging::download(Caller::server(), self::PATH));
    }

    public function test_nobody_else_reads_or_writes_the_staged_pictures(): void
    {
        Staging::put(Caller::server(), self::PATH, 'bytes', 'image/webp');
        $writes = [
            'put' => fn (Caller $c) => Staging::put($c, 'units/bar/buildpic/other.webp', 'bytes', 'image/webp'),
            'putGameImage' => fn (Caller $c) => Staging::putGameImage($c, 'games/bar/logo.webp', 'bytes', 'image/webp'),
            'download' => fn (Caller $c) => Staging::download($c, self::PATH),
            'remove' => fn (Caller $c) => Staging::remove($c, [self::PATH]),
            'promotion' => fn (Caller $c) => new PromotionJob($c),
        ];
        $callers = [
            'nobody' => Caller::nobody(),
            'account' => Caller::account('11111111-1111-4111-8111-111111111111', 'aal2'),
        ];
        foreach ($writes as $name => $write) {
            foreach ($callers as $who => $caller) {
                try {
                    $write($caller);
                    $this->fail("{$name} let {$who} in");
                } catch (NotAllowed) {
                    $this->addToAssertionCount(1);
                }
            }
        }

        $this->assertSame('bytes', Staging::download(Caller::server(), self::PATH));
        $this->assertFalse(Storage::disk('staged')->exists('units/bar/buildpic/other.webp'));
    }
}
