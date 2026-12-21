<?php

namespace Tests\Feature\Downloads;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** `POST /api/v1/widgets/{id}/installed` and `POST /api/v1/skins/{id}/installed` (#1032). */
class InstalledPingTest extends TestCase
{
    use RefreshDatabase;

    private const LISTED = 'cccccccc-0000-4000-8000-00000000000c';

    private const REMOVED = 'cccccccc-0000-4000-8000-00000000000d';

    private const MISSING = 'cccccccc-0000-4000-8000-00000000000e';

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([self::LISTED => 'listed', self::REMOVED => 'removed'] as $id => $state) {
            DB::table('widget')->insert([
                'id' => $id, 'source_url' => 'https://example.test/'.$id.'.lua', 'title' => 'A widget', 'author' => 'Someone', 'state' => $state,
                'created_at' => '2026-12-01 10:00:00.000000', 'updated_at' => '2026-12-01 10:00:00.000000',
            ]);
            DB::table('skin')->insert([
                'id' => $id, 'source_repo' => 'Someone/'.$id, 'source_key' => hash('sha256', $id), 'title' => 'A skin', 'author' => 'someone', 'state' => $state,
                'created_at' => '2026-12-01 10:00:00.000000', 'updated_at' => '2026-12-01 10:00:00.000000',
            ]);
        }
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function kinds(): array
    {
        return ['widget' => ['widget', 'widgets'], 'skin' => ['skin', 'skins']];
    }

    private function counted(string $kind, string $id): int
    {
        return (int) DB::table('download_day')->where('kind', $kind)->where('target_id', $id)->sum('count');
    }

    #[DataProvider('kinds')]
    public function test_an_install_is_a_204_with_no_body_and_counts(string $kind, string $path): void
    {
        $response = $this->postJson("/api/v1/$path/".self::LISTED.'/installed');

        $response->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
        $this->assertSame('', $response->getContent());
        $this->assertSame(1, $this->counted($kind, self::LISTED));
    }

    #[DataProvider('kinds')]
    public function test_a_missing_or_removed_listing_is_a_404_and_counts_nothing(string $kind, string $path): void
    {
        foreach ([self::MISSING, self::REMOVED, 'not-a-uuid'] as $id) {
            $this->postJson("/api/v1/$path/$id/installed")->assertNotFound()->assertJsonStructure(['error']);
        }
        $this->assertSame(0, DB::table('download_day')->count());
    }

    #[DataProvider('kinds')]
    public function test_the_route_answers_a_preflight(string $kind, string $path): void
    {
        $this->options("/api/v1/$path/".self::LISTED.'/installed')->assertNoContent()->assertHeader('Access-Control-Allow-Origin', '*');
    }

    #[DataProvider('kinds')]
    public function test_one_network_counts_once_a_day_and_another_counts_again(string $kind, string $path): void
    {
        $url = "/api/v1/$path/".self::LISTED.'/installed';
        // Two addresses in one IPv6 /64 are one network.
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::1'])->postJson($url)->assertNoContent();
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::ffff'])->postJson($url)->assertNoContent();
        $this->assertSame(1, $this->counted($kind, self::LISTED));

        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:3::1'])->postJson($url)->assertNoContent();
        $this->assertSame(2, $this->counted($kind, self::LISTED));
    }

    #[DataProvider('kinds')]
    public function test_a_crawler_is_answered_but_not_counted(string $kind, string $path): void
    {
        $this->withHeader('User-Agent', 'GPTBot/1.2')->postJson("/api/v1/$path/".self::LISTED.'/installed')->assertNoContent();

        $this->assertSame(0, DB::table('download_day')->count());
    }

    public function test_a_widget_and_a_skin_with_one_id_count_apart(): void
    {
        $this->postJson('/api/v1/widgets/'.self::LISTED.'/installed')->assertNoContent();
        $this->postJson('/api/v1/skins/'.self::LISTED.'/installed')->assertNoContent();

        $this->assertSame(1, $this->counted('widget', self::LISTED));
        $this->assertSame(1, $this->counted('skin', self::LISTED));
    }
}
