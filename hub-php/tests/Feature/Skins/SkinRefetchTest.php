<?php

namespace Tests\Feature\Skins;

use App\Domain\Links\Network;
use App\Domain\Links\Reply;
use App\Support\HubCache;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Mockery;
use RuntimeException;
use Tests\Feature\Links\FakeNetwork;
use Tests\Feature\Moderation\ModerationTestCase;

/** Fetching a skin listing's `skin.json` again, on a schedule and from its page (#976). */
class SkinRefetchTest extends ModerationTestCase
{
    use RefreshDatabase;

    private const SKIN = 'dddddddd-0000-4000-8000-000000000001';

    private const OTHER = 'dddddddd-0000-4000-8000-000000000002';

    private const OWNER = 'dddddddd-0000-4000-8000-00000000000b';

    private const STRANGER = 'dddddddd-0000-4000-8000-00000000000c';

    private const FILE = 'https://github.com/Someone/Core-Prime/releases/latest/download/skin.json';

    private const PAGE = '/skin/'.self::SKIN;

    private const ADDED = '2026-12-01 10:00:00.000000';

    private const MISSING = 'There is no skin.json to read.';

    private FakeNetwork $network;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
        $this->listing(self::SKIN, 'Someone/Core-Prime');
        foreach ([self::OWNER => 'Real Author', self::STRANGER => 'Stranger', self::MODERATOR => 'Moddy'] as $id => $name) {
            DB::table('profile')->insert(['user_id' => $id, 'display_name' => $name, 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000']);
        }
        DB::table('user_capability')->insert(['user_id' => self::MODERATOR, 'capability' => 'can_moderate', 'granted_at' => '2026-10-01 10:00:00.000000']);
        $this->network = new FakeNetwork(['github.com' => ['93.184.216.34']]);
        $this->app->instance(Network::class, $this->network);
        $this->travelTo('2026-12-08 03:00:00');
    }

    private static function skinJson(array $over = []): string
    {
        return json_encode($over + [
            'version' => 1, 'name' => 'Core Prime', 'description' => 'A dark red command console.', 'author' => 'someone', 'licence' => 'MIT',
        ]);
    }

    private function listing(string $id, string $repo, array $over = []): void
    {
        $body = self::skinJson();
        DB::table('skin')->insert($over + [
            'id' => $id, 'source_repo' => $repo, 'source_key' => hash('sha256', strtolower($repo)),
            'title' => 'Core Prime', 'description' => 'A dark red command console.', 'author' => 'someone', 'licence' => 'MIT',
            'state' => 'listed', 'sha256' => hash('sha256', $body), 'size' => strlen($body), 'etag' => '"v1"',
            'fetched_at' => self::ADDED, 'created_at' => self::ADDED, 'updated_at' => self::ADDED,
        ]);
    }

    private function serve(string $body, array $headers = [], int $status = 200): void
    {
        $this->network->replies[self::FILE] = new Reply($status, $headers, $body);
    }

    private function row(string $id = self::SKIN): object
    {
        return DB::table('skin')->where('id', $id)->first();
    }

    /** The listing's text and what was last read of the file. */
    private static function kept(object $row): array
    {
        return [$row->title, $row->description, $row->author, $row->licence, $row->sha256, (int) $row->size, $row->etag, $row->fetched_at, $row->updated_at, $row->state];
    }

    private function runFetch(): void
    {
        $this->artisan('skins:fetch')->assertSuccessful();
    }

    public function test_a_changed_file_replaces_the_text_and_what_was_read(): void
    {
        DB::table('skin')->update(['fetch_error' => 'Old.', 'fetch_error_at' => '2026-12-07 03:00:00.000000']);
        $body = self::skinJson(['name' => 'Core Prime II', 'description' => 'Now blue.', 'author' => null, 'licence' => 'GPL-3.0']);
        $this->serve($body, ['etag' => '"v2"']);

        $this->runFetch();

        $row = $this->row();
        $this->assertSame('"v1"', $this->network->connections[0]['headers']['If-None-Match']);
        $this->assertSame(['Core Prime II', 'Now blue.', null, 'GPL-3.0'], [$row->title, $row->description, $row->author, $row->licence]);
        $this->assertSame([hash('sha256', $body), strlen($body), '"v2"'], [$row->sha256, (int) $row->size, $row->etag]);
        $this->assertStringStartsWith('2026-12-08 03:00:00', $row->fetched_at);
        $this->assertStringStartsWith('2026-12-08 03:00:00', $row->updated_at);
        $this->assertNull($row->fetch_error);
        $this->assertNull($row->fetch_error_at);
    }

    public function test_an_unchanged_file_answered_from_the_etag_changes_nothing(): void
    {
        $before = self::kept($this->row());
        $this->serve('', [], 304);

        $this->runFetch();

        $this->assertSame('"v1"', $this->network->connections[0]['headers']['If-None-Match']);
        $after = self::kept($this->row());
        $this->assertStringStartsWith('2026-12-08 03:00:00', $after[7]);
        // Only the time it was read moves.
        $after[7] = $before[7];
        $this->assertSame($before, $after);
        $this->assertNull($this->row()->fetch_error);
    }

    public function test_the_same_file_sent_again_does_not_move_updated_at(): void
    {
        $this->serve(self::skinJson(), ['etag' => '"v2"']);

        $this->runFetch();

        $this->assertSame([self::ADDED, '"v2"'], [$this->row()->updated_at, $this->row()->etag]);
    }

    public function test_no_etag_is_sent_for_a_listing_without_one(): void
    {
        DB::table('skin')->update(['etag' => null]);
        $this->serve(self::skinJson());

        $this->runFetch();

        $this->assertArrayNotHasKey('If-None-Match', $this->network->connections[0]['headers']);
    }

    public function test_a_release_that_lost_its_skin_json_keeps_the_text_and_records_since_when(): void
    {
        $before = self::kept($this->row());
        $this->serve('Not Found', [], 404);
        $this->runFetch();
        $this->travelTo('2026-12-09 03:00:00');
        $this->runFetch();

        $row = $this->row();
        $this->assertSame($before, self::kept($row));
        $this->assertStringStartsWith(self::MISSING, $row->fetch_error);
        $this->assertStringStartsWith('2026-12-08 03:00:00', $row->fetch_error_at);

        $this->serve('', [], 304);
        $this->runFetch();
        $this->assertNull($this->row()->fetch_error);
        $this->assertNull($this->row()->fetch_error_at);
    }

    public function test_a_skin_json_that_is_now_refused_keeps_the_last_good_text(): void
    {
        $before = self::kept($this->row());
        $this->serve(self::skinJson(['version' => 2, 'name' => 'Broken']), ['etag' => '"v2"']);

        $this->runFetch();

        $row = $this->row();
        $this->assertSame($before, self::kept($row));
        $this->assertSame('skin.json needs "version": 1.', $row->fetch_error);
        $this->assertStringStartsWith('2026-12-08 03:00:00', $row->fetch_error_at);
    }

    public function test_a_fetch_clears_the_listings_cache_tag(): void
    {
        $read = fn (string $value) => HubCache::remember('probe', [HubCache::skin(self::SKIN)], 60, fn () => $value);
        $read('before');
        $this->serve(self::skinJson(['name' => 'Core Prime II']));

        $this->runFetch();

        $this->assertSame('after', $read('after'));
    }

    public function test_a_removed_listing_is_not_fetched(): void
    {
        DB::table('skin')->update(['state' => 'removed']);

        $this->runFetch();

        $this->assertSame([], $this->network->connections);
    }

    public function test_an_error_on_one_listing_does_not_stop_the_rest(): void
    {
        $this->listing(self::OTHER, 'someone/other');
        $network = Mockery::mock(Network::class);
        $network->shouldReceive('resolve')->andReturn(['93.184.216.34']);
        $network->shouldReceive('get')->once()->ordered()->andThrow(new RuntimeException('boom'));
        $network->shouldReceive('get')->once()->ordered()->andReturn(new Reply(304, [], ''));
        $this->app->instance(Network::class, $network);

        $this->artisan('skins:fetch')->assertFailed();

        $this->assertStringStartsWith('2026-12-08 03:00:00', $this->row(self::OTHER)->fetched_at);
    }

    public function test_the_dry_run_fetches_and_writes_nothing(): void
    {
        $this->artisan('skins:fetch --dry-run')->expectsOutputToContain('Would fetch 1 listed skins.')->assertSuccessful();

        $this->assertSame([], $this->network->connections);
        $this->assertSame(self::ADDED, $this->row()->fetched_at);
    }

    public function test_the_scheduler_fetches_every_day(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'skins:fetch'));
        $this->assertCount(1, $events);
        $this->assertSame('0 3 * * *', $events->first()->expression);
    }

    public function test_only_the_owner_and_moderators_see_the_error_and_the_button(): void
    {
        $this->serve('Not Found', [], 404);
        $this->runFetch();
        $action = 'action="'.self::PAGE.'/fetch"';

        $this->get(self::PAGE)->assertOk()->assertDontSee(self::MISSING)->assertDontSee('last fetch failed')->assertDontSee($action, false);
        $this->signedInAs(self::STRANGER)->get(self::PAGE)->assertDontSee(self::MISSING)->assertDontSee($action, false);
        $this->signedInAs(self::MODERATOR)->get(self::PAGE)->assertSee('The last fetch failed')
            ->assertSee(self::MISSING)->assertSee('datetime="2026-12-08T03:00:00Z"', false)->assertSee($action, false);
        DB::table('skin')->update(['owner_user_id' => self::OWNER]);
        $this->signedInAs(self::OWNER)->get(self::PAGE)->assertSee(self::MISSING)->assertSee($action, false);
    }

    public function test_a_moderator_asks_for_a_fetch_and_sees_the_answer(): void
    {
        $this->serve(self::skinJson(['name' => 'Core Prime II']));

        $this->signedInAs(self::MODERATOR)->post(self::PAGE.'/fetch')->assertRedirect(self::PAGE);

        $this->get(self::PAGE)->assertSee('Fetched. skin.json has changed.')->assertSee('Core Prime II');
    }

    public function test_a_failed_press_shows_its_error_once(): void
    {
        $this->serve('Not Found', [], 404);

        $this->signedInAs(self::MODERATOR)->post(self::PAGE.'/fetch');

        $this->assertSame(1, substr_count($this->get(self::PAGE)->getContent(), self::MISSING));
    }

    public function test_a_second_press_within_a_minute_fetches_nothing(): void
    {
        DB::table('skin')->update(['owner_user_id' => self::OWNER]);
        $this->serve('', [], 304);
        $this->signedInAs(self::OWNER)->post(self::PAGE.'/fetch');

        $this->signedInAs(self::MODERATOR)->post(self::PAGE.'/fetch')->assertRedirect(self::PAGE);
        $this->get(self::PAGE)->assertSee('This listing was fetched less than a minute ago. Try again shortly.');
        $this->assertCount(1, $this->network->connections);

        $this->travel(61)->seconds();
        $this->signedInAs(self::OWNER)->post(self::PAGE.'/fetch');
        $this->assertCount(2, $this->network->connections);
    }

    public function test_nobody_else_can_ask_for_a_fetch(): void
    {
        $this->post(self::PAGE.'/fetch')->assertRedirect('/sign-in?next=%2Fskin%2F'.self::SKIN);
        $this->signedInAs(self::STRANGER)->post(self::PAGE.'/fetch')->assertForbidden();
        DB::table('skin')->update(['state' => 'removed']);
        $this->signedInAs(self::MODERATOR)->post(self::PAGE.'/fetch')->assertNotFound();

        $this->assertSame([], $this->network->connections);
    }
}
