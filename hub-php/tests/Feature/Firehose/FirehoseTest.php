<?php

namespace Tests\Feature\Firehose;

use App\Data\Data;
use App\Domain\Replays\ReplayListing;
use App\Jobs\PostToDiscord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\StartsWithNoPoints;
use Tests\TestCase;

/** New maps, game facts and replays are posted to the Discord firehose channel. */
class FirehoseTest extends TestCase
{
    use RefreshDatabase;
    use StartsWithNoPoints;

    private const HOOK = 'https://discord.test/api/webhooks/1/secret';

    private const FIRST = '11111111-1111-1111-1111-111111111111';

    private const SECOND = '22222222-2222-2222-2222-222222222222';

    private const GAME_ID = '9f2c4b1ad07e5386c1f4a92b6e8d0375';

    /** What Discord answers, when not a plain success. */
    private mixed $answer = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.discord.firehose_webhook' => self::HOOK, 'app.url' => 'https://hub.test']);
        Http::fake([self::HOOK => fn () => $this->answer ?? Http::response(null, 204)]);
        DB::table('profile')->insert([
            'user_id' => self::FIRST, 'display_name' => 'erik_9920',
            'created_at' => '2026-11-26 09:00:00.000000', 'updated_at' => '2026-11-26 09:00:00.000000',
        ]);
    }

    /** @return array<string, mixed> */
    private function map(string $name, string $slug, int $version = 1, string $digest = 'd1'): array
    {
        return ['slug' => $slug, 'slug_alternative' => $slug.'-2', 'facts_digest' => $digest, 'entry' => [
            'map_name' => $name, 'display_name' => $name, 'source_archive' => $name, 'source_hash' => 'src-'.$slug, 'catalog_version' => $version,
            'width_elmos' => 6144, 'height_elmos' => 6144, 'world_height_min' => 0, 'world_height_max' => 100,
        ]];
    }

    /** @param list<array<string, mixed>> $maps */
    private function submitMaps(?string $by, array $maps): void
    {
        Data::admin()->rpc('submit_map_facts', ['p_submitted_by' => $by, 'p_maps' => $maps]);
    }

    private function facts(string $by, string $release, string $digest = 'd1'): void
    {
        Data::admin()->rpc('submit_game_facts', ['p_submitted_by' => $by, 'p_submission' => [
            'shortname' => 'BA', 'display_name' => 'Balanced Annihilation', 'release' => $release,
            'units' => [['unit' => ['name' => 'armcom', 'full_name' => 'Commander', 'faction_key' => null, 'build_options' => [], 'stats' => (object) [], 'morph_targets' => []], 'facts_digest' => $digest]],
        ]]);
    }

    /** @return list<array<string, mixed>> Each embed sent, in order. */
    private function sent(): array
    {
        $embeds = [];
        foreach (Http::recorded() as [$request]) {
            /** @var Request $request */
            array_push($embeds, ...$request->data()['embeds']);
        }

        return $embeds;
    }

    public function test_nothing_is_sent_without_a_webhook(): void
    {
        config(['services.discord.firehose_webhook' => null]);

        $this->submitMaps(self::FIRST, [$this->map('Comet 1.0', 'comet')]);
        $this->facts(self::FIRST, '1.0');

        Http::assertNothingSent();
    }

    public function test_one_batch_of_new_maps_is_one_post_with_its_points(): void
    {
        $this->submitMaps(self::FIRST, [$this->map('Comet 1.0', 'comet'), $this->map('Delta 2', 'delta')]);

        Http::assertSentCount(1);
        [$embed] = $this->sent();
        $this->assertSame('New maps · 2', $embed['title']);
        $this->assertStringContainsString('[Comet 1.0](https://hub.test/map/comet)', $embed['description']);
        $this->assertStringContainsString('[Delta 2](https://hub.test/map/delta)', $embed['description']);
        $this->assertStringContainsString('[erik\_9920](https://hub.test/profile/erik_9920) +10🏅', $embed['description']);
    }

    public function test_maps_sent_again_are_not_posted(): void
    {
        $this->submitMaps(self::FIRST, [$this->map('Comet 1.0', 'comet')]);
        $this->submitMaps(self::SECOND, [$this->map('Comet 1.0', 'comet')]);

        Http::assertSentCount(1);
    }

    public function test_a_newer_catalog_version_that_earns_points_is_posted_as_updated(): void
    {
        $this->submitMaps(self::FIRST, [$this->map('Comet 1.0', 'comet')]);
        $this->submitMaps(self::SECOND, [$this->map('Comet 1.0', 'comet', 2, 'd2')]);

        Http::assertSentCount(2);
        $embed = $this->sent()[1];
        $this->assertSame('New maps · 1', $embed['title']);
        $this->assertStringContainsString('[Comet 1.0](https://hub.test/map/comet) (updated)', $embed['description']);
        $this->assertStringContainsString('+5🏅', $embed['description']);
    }

    public function test_new_game_facts_are_posted_once_per_release(): void
    {
        $this->facts(self::FIRST, '1.0');
        $this->facts(self::FIRST, '1.0');

        Http::assertSentCount(1);
        [$embed] = $this->sent();
        $this->assertSame('New game facts · Balanced Annihilation 1.0', $embed['title']);
        $this->assertSame('https://hub.test/games/BA', $embed['url']);
        $this->assertStringContainsString('+5🏅', $embed['description']);
    }

    public function test_a_listed_replay_is_posted_with_its_sender(): void
    {
        DB::table('replay')->insert([
            'game_id' => self::GAME_ID, 'state' => 'checking', 'uploader' => self::FIRST, 'sha256' => str_repeat('a', 64), 'size' => 684112,
            'upload_mirror_id' => null, 'upload_id' => '33333333-3333-4333-8333-333333333333', 'summary' => '{}',
            'game' => 'Balanced Annihilation', 'game_version' => '1.0', 'map' => 'Comet 1.0',
            'created_at' => '2026-11-26 09:00:00.000000', 'updated_at' => '2026-11-26 09:00:00.000000',
        ]);

        $this->assertTrue(ReplayListing::publish(self::GAME_ID));

        Http::assertSentCount(1);
        [$embed] = $this->sent();
        $this->assertSame('New replay · Comet 1.0', $embed['title']);
        $this->assertSame('https://hub.test/replays/'.self::GAME_ID, $embed['url']);
        $this->assertStringContainsString('Balanced Annihilation 1.0', $embed['description']);
        $this->assertStringContainsString('[erik\_9920](https://hub.test/profile/erik_9920)', $embed['description']);
        $this->assertStringNotContainsString('🏅', $embed['description']);
    }

    public function test_posts_never_mention_anyone(): void
    {
        $this->submitMaps(self::FIRST, [$this->map('Comet 1.0', 'comet')]);

        Http::assertSent(fn (Request $request) => $request['allowed_mentions'] === ['parse' => []]);
    }

    public function test_nothing_is_posted_when_the_submission_fails(): void
    {
        try {
            DB::transaction(function () {
                $this->submitMaps(self::FIRST, [$this->map('Comet 1.0', 'comet')]);
                throw new \RuntimeException('later failure');
            });
        } catch (\RuntimeException) {
        }

        Http::assertNothingSent();
    }

    public function test_a_rate_limited_post_is_tried_again_after_discords_wait(): void
    {
        $this->answer = Http::response(['retry_after' => 2.5], 429);
        $job = (new PostToDiscord(['title' => 'x']))->withFakeQueueInteractions();

        $job->handle();

        $job->assertReleased(3);
    }

    public function test_a_refused_post_is_reported_and_not_tried_again(): void
    {
        $this->answer = Http::response(['message' => 'Unknown Webhook'], 404);
        $job = (new PostToDiscord(['title' => 'x']))->withFakeQueueInteractions();

        $job->handle();

        $job->assertFailed();
    }
}
