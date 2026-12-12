<?php

namespace Tests\Feature\Firehose;

use App\Domain\Assets\AssetWrites;
use App\Domain\Assets\Bucket;
use App\Domain\Firehose\Firehose;
use App\Domain\Games\FactsWriter;
use App\Domain\Maps\Submit;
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

    private const MESSAGE = '1448712093318299688';

    /** What Discord answers, when not a plain success. */
    private mixed $answer = null;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.discord.firehose_webhook' => self::HOOK, 'app.url' => 'https://hub.test']);
        Http::fake([self::HOOK.'*' => fn (Request $request) => $this->answer ?? (str_contains($request->url(), 'wait=true')
            ? Http::response(['id' => self::MESSAGE])
            : Http::response(null, 204))]);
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

    /** Stores one picture of a map, as an upload from Coilbox does, and answers its id. */
    private function minimap(string $mapName, string $moderation, string $variant = 'minimap'): string
    {
        return AssetWrites::insert([
            'map_name' => $mapName, 'variant' => $variant, 'source_hash' => 'raw', 'hash' => str_repeat('f', 64),
            'encode_profile' => 'webp-lossless-256', 'path' => 'maps/comet/'.$variant.'.webp', 'origin' => 'extracted', 'tier' => 'bucket',
            'mime' => 'image/webp', 'bytes' => 4, 'width' => 128, 'height' => 128, 'source_archive' => $mapName,
            'uploaded_by' => self::FIRST, 'moderation' => $moderation,
        ], null);
    }

    /** @param list<array<string, mixed>> $maps */
    private function submitMaps(?string $by, array $maps): void
    {
        Submit::submit($maps, $by);
    }

    private function facts(string $by, string $release, string $digest = 'd1'): void
    {
        FactsWriter::write([
            'shortname' => 'BA', 'display_name' => 'Balanced Annihilation', 'release' => $release,
            'units' => [['unit' => ['name' => 'armcom', 'full_name' => 'Commander', 'faction_key' => null, 'build_options' => [], 'stats' => (object) [], 'morph_targets' => []], 'facts_digest' => $digest]],
        ], $by);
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

    public function test_a_map_post_names_the_map_with_its_version(): void
    {
        $persepolis = $this->map('Persepolis', 'persepolis');
        $persepolis['entry']['map_version'] = 'v1.3';
        $comet = $this->map('Comet 1.0', 'comet');
        $comet['entry']['map_version'] = '1.0';

        $this->submitMaps(self::FIRST, [$persepolis, $comet]);

        [$embed] = $this->sent();
        $this->assertStringContainsString('[Persepolis v1.3](https://hub.test/map/persepolis)', $embed['description']);
        $this->assertStringContainsString('[Comet 1.0](https://hub.test/map/comet)', $embed['description']);
    }

    public function test_a_batch_of_maps_shows_no_minimap(): void
    {
        $this->minimap('Comet 1.0', 'approved');

        $this->submitMaps(self::FIRST, [$this->map('Comet 1.0', 'comet'), $this->map('Delta 2', 'delta')]);

        [$embed] = $this->sent();
        $this->assertArrayNotHasKey('image', $embed);
        $this->assertSame(0, DB::table('firehose_map_post')->count());
    }

    public function test_a_map_whose_minimap_is_already_held_is_posted_with_it(): void
    {
        $this->minimap('Comet 1.0', 'approved');

        $this->submitMaps(self::FIRST, [$this->map('Comet 1.0', 'comet')]);

        Http::assertSentCount(1);
        [$embed] = $this->sent();
        $this->assertSame('New map', $embed['title']);
        $this->assertSame(['url' => Bucket::tierUrl('maps/comet/minimap.webp')], $embed['image']);
        $this->assertSame(0, DB::table('firehose_map_post')->count());
    }

    public function test_a_minimap_sent_after_the_map_is_added_to_its_post(): void
    {
        $this->submitMaps(self::FIRST, [$this->map('Comet 1.0', 'comet')]);
        [$posted] = $this->sent();
        $this->assertArrayNotHasKey('image', $posted);
        $this->assertSame(self::MESSAGE, DB::table('firehose_map_post')->value('message_id'));

        $this->minimap('Comet 1.0', 'approved');

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->method() === 'PATCH'
            && $request->url() === self::HOOK.'/messages/'.self::MESSAGE
            && $request['embeds'][0]['title'] === $posted['title']
            && $request['embeds'][0]['description'] === $posted['description']
            && $request['embeds'][0]['image'] === ['url' => Bucket::tierUrl('maps/comet/minimap.webp')]);
        $this->assertSame(0, DB::table('firehose_map_post')->count());
    }

    public function test_a_minimap_waiting_for_a_moderator_is_added_when_approved(): void
    {
        $this->submitMaps(self::FIRST, [$this->map('Comet 1.0', 'comet')]);
        $id = $this->minimap('Comet 1.0', 'pending');

        Http::assertSentCount(1);

        AssetWrites::change(fn ($query) => $query->where('id', $id), ['moderation' => 'approved'], null);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->method() === 'PATCH');
        $this->assertSame(0, DB::table('firehose_map_post')->count());
    }

    public function test_a_minimap_approved_while_the_post_went_out_is_still_added(): void
    {
        $this->submitMaps(self::FIRST, [$this->map('Comet 1.0', 'comet')]);
        DB::table('firehose_map_post')->delete();
        // Approved before the post's row was written, so its own edit found nothing to edit.
        $this->minimap('Comet 1.0', 'approved');
        Http::assertSentCount(1);

        Firehose::awaitMinimap((string) DB::table('map')->value('id'), self::MESSAGE, $this->sent()[0]);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request) => $request->method() === 'PATCH');
        $this->assertSame(0, DB::table('firehose_map_post')->count());
    }

    public function test_other_pictures_of_the_map_do_not_edit_its_post(): void
    {
        $this->submitMaps(self::FIRST, [$this->map('Comet 1.0', 'comet')]);

        $this->minimap('Comet 1.0', 'approved', 'overlay:height');

        Http::assertSentCount(1);
        $this->assertSame(1, DB::table('firehose_map_post')->count());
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
        $this->assertSame('New map', $embed['title']);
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
