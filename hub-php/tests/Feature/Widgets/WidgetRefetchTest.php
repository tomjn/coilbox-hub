<?php

namespace Tests\Feature\Widgets;

use App\Domain\Links\Network;
use App\Domain\Links\Reply;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Feature\Links\FakeNetwork;
use Tests\Feature\Moderation\ModerationTestCase;

/** Fetching a widget listing's address again, on a schedule and when its owner asks (#712). */
class WidgetRefetchTest extends ModerationTestCase
{
    use RefreshDatabase;

    private const WIDGET = 'bbbbbbbb-2222-4000-8000-000000000001';

    private const OTHER = 'bbbbbbbb-2222-4000-8000-000000000002';

    private const OWNER = 'dddddddd-0000-4000-8000-00000000000b';

    private const STRANGER = 'dddddddd-0000-4000-8000-00000000000c';

    private const SOURCE = 'https://widgets.example/unit_stats.lua';

    private const MOVED = 'https://widgets.example/v2/unit_stats.lua';

    private const PAGE = '/widget/'.self::WIDGET;

    private const GIST = 'https://gist.github.com/tomjn/4275c7ddfeaa80accb6e327d86bfd1ad';

    private const GIST_FILE = 'https://gist.githubusercontent.com/tomjn/4275c7ddfeaa80accb6e327d86bfd1ad/raw';

    private const ADDED = '2026-11-20 08:00:00.000000';

    private FakeNetwork $network;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.games_store' => 'mariadb',
            'hub.maps_store' => 'mariadb',
            'hub.pictures_store' => 'mariadb',
            'hub.mirrors_store' => 'mariadb',
            'hub.items_store' => 'mariadb',
            'app.url' => 'https://hub.test',
        ]);
        $this->listing(self::WIDGET, self::SOURCE, ['owner_user_id' => self::OWNER]);
        foreach ([self::OWNER => 'Real Author', self::STRANGER => 'Stranger', self::MODERATOR => 'Moddy'] as $id => $name) {
            DB::table('profile')->insert(['user_id' => $id, 'display_name' => $name, 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000']);
        }
        DB::table('user_capability')->insert(['user_id' => self::MODERATOR, 'capability' => 'can_moderate', 'granted_at' => '2026-10-01 10:00:00.000000']);
        $this->network = new FakeNetwork(['inside.example' => ['10.0.0.5']]
            + array_fill_keys(['widgets.example', 'github.com', 'gist.github.com', 'gist.githubusercontent.com', 'raw.githubusercontent.com'], ['93.184.216.34']));
        $this->app->instance(Network::class, $this->network);
        $this->supabase(['/auth/v1/user' => fn (Request $r) => self::reply([
            'id' => substr($r->header('Authorization')[0], strlen('Bearer ')),
            'factors' => [], 'email' => 'x@example.test', 'user_metadata' => [],
        ])]);
        $this->travelTo('2026-11-28 03:00:00');
    }

    private static function widgetFile(string $header = self::SOURCE, string $extra = ''): string
    {
        return "-- @updateURL {$header}\nfunction widget:GetInfo()\n  return { name = \"Renamed in the file\" }\nend\n{$extra}";
    }

    /** @param array<string, mixed> $over */
    private function listing(string $id, string $url, array $over = []): void
    {
        $body = self::widgetFile($url);
        DB::table('widget')->insert($over + [
            'id' => $id, 'source_url' => $url, 'source_key' => hash('sha256', $url),
            'title' => 'Unit stats', 'description' => 'Shows unit stats', 'author' => 'Someone', 'licence' => 'GPL-2.0-or-later',
            'owner_user_id' => null, 'state' => 'listed', 'sha256' => hash('sha256', $body), 'size' => strlen($body), 'etag' => '"v1"',
            'fetched_at' => self::ADDED, 'created_at' => '2026-11-19 10:00:00.000000', 'updated_at' => self::ADDED,
        ]);
    }

    private function serve(string $url, string $body, array $headers = [], int $status = 200): void
    {
        $this->network->replies[$url] = new Reply($status, $headers, $body);
    }

    private function row(string $id = self::WIDGET): object
    {
        return DB::table('widget')->where('id', $id)->first();
    }

    private function run_job(): void
    {
        $this->artisan('widgets:fetch')->assertSuccessful();
    }

    private function as(string $userId): static
    {
        return $this->withSession(['supabase' => [
            'access_token' => $userId, 'refresh_token' => 'refresh', 'expires_at' => time() + 3600, 'user_id' => $userId, 'aal' => 'aal1',
        ]]);
    }

    public function test_a_304_keeps_the_hash_and_counts_as_a_good_fetch(): void
    {
        DB::table('widget')->update(['fetch_error' => 'The address answered HTTP 500.', 'fetch_error_at' => '2026-11-27 03:00:00.000000']);
        $before = $this->row();
        $this->serve(self::SOURCE, '', [], 304);

        $this->run_job();

        $row = $this->row();
        $this->assertSame('"v1"', $this->network->connections[0]['headers']['If-None-Match']);
        $this->assertSame([$before->sha256, $before->size, '"v1"'], [$row->sha256, $row->size, $row->etag]);
        $this->assertStringStartsWith('2026-11-28 03:00:00', $row->fetched_at);
        $this->assertNull($row->fetch_error);
        $this->assertNull($row->fetch_error_at);
    }

    public function test_an_unchanged_file_sent_again_keeps_its_hash(): void
    {
        $before = $this->row();
        $this->serve(self::SOURCE, self::widgetFile(), ['etag' => '"v2"']);

        $this->run_job();

        $row = $this->row();
        $this->assertSame($before->sha256, $row->sha256);
        $this->assertSame('"v2"', $row->etag);
        $this->assertStringStartsWith('2026-11-28 03:00:00', $row->fetched_at);
    }

    public function test_a_changed_file_gets_a_new_hash_and_the_details_stay(): void
    {
        $body = self::widgetFile(extra: "-- new\n");
        $this->serve(self::SOURCE, $body);

        $this->run_job();

        $row = $this->row();
        $this->assertSame(hash('sha256', $body), $row->sha256);
        $this->assertSame(strlen($body), (int) $row->size);
        $this->assertNull($row->etag);
        $this->assertSame(['Unit stats', 'Shows unit stats', 'Someone', 'GPL-2.0-or-later'], [$row->title, $row->description, $row->author, $row->licence]);
        $this->assertSame(self::ADDED, $row->updated_at);
    }

    public function test_no_etag_is_sent_for_a_listing_without_one_and_a_304_is_then_a_failure(): void
    {
        DB::table('widget')->update(['etag' => null]);
        $this->serve(self::SOURCE, '', [], 304);

        $this->run_job();

        $this->assertArrayNotHasKey('If-None-Match', $this->network->connections[0]['headers']);
        $this->assertSame('The address answered HTTP 304, not the file. Check it opens in your browser and shows the widget file.', $this->row()->fetch_error);
        $this->assertSame(self::ADDED, $this->row()->fetched_at);
    }

    public function test_a_failed_fetch_shows_on_the_page_with_the_time_it_began(): void
    {
        $before = $this->row();
        $this->serve(self::SOURCE, 'gone', [], 404);
        $this->run_job();

        $this->travelTo('2026-11-29 03:00:00');
        $this->serve(self::SOURCE, 'broken', [], 500);
        $this->run_job();

        $row = $this->row();
        $this->assertSame('The site that holds the file had an error (HTTP 500). Try again later, and check the file opens in your browser.', $row->fetch_error);
        $this->assertStringStartsWith('2026-11-28 03:00:00', $row->fetch_error_at);
        $this->assertSame([$before->sha256, $before->size, '"v1"', self::ADDED, 'listed'], [$row->sha256, $row->size, $row->etag, $row->fetched_at, $row->state]);
        $this->get(self::PAGE)->assertOk()
            ->assertSee('The hub has not been able to read the widget file since')
            ->assertSee('datetime="2026-11-28T03:00:00Z"', false);

        $this->serve(self::SOURCE, '', [], 304);
        $this->run_job();
        $this->get(self::PAGE)->assertOk()->assertDontSee('has not been able to read');
    }

    public function test_a_failure_after_an_old_error_starts_a_new_since_time(): void
    {
        DB::table('widget')->update(['fetch_error' => 'Old.', 'fetch_error_at' => '2026-11-01 00:00:00.000000']);

        $this->run_job();

        $this->assertSame('The hub could not connect to that address. Check it is spelled correctly and the site is online, then try again.', $this->row()->fetch_error);
        $this->assertStringStartsWith('2026-11-28 03:00:00', $this->row()->fetch_error_at);
    }

    public function test_a_file_that_is_no_longer_a_widget_is_a_failure(): void
    {
        $this->serve(self::SOURCE, '<html>Not found</html>');

        $this->run_job();

        $this->assertSame('That address is a web page, not the widget file. Use the address of the raw file, a gist\'s own address or a GitHub file page.', $this->row()->fetch_error);
        $this->assertSame('"v1"', $this->row()->etag);
    }

    public function test_a_moved_header_switches_the_listing_to_the_new_address(): void
    {
        $body = self::widgetFile(self::MOVED, "-- v2\n");
        $this->serve(self::SOURCE, self::widgetFile(self::MOVED));
        $this->serve(self::MOVED, $body, ['etag' => '"new"']);

        $this->run_job();

        $row = $this->row();
        $this->assertSame(self::MOVED, $row->source_url);
        $this->assertSame(hash('sha256', self::MOVED), $row->source_key);
        $this->assertSame([hash('sha256', $body), strlen($body), '"new"'], [$row->sha256, (int) $row->size, $row->etag]);
        $this->assertStringStartsWith('2026-11-28 03:00:00', $row->fetched_at);
        $this->assertNull($row->fetch_error);
        $this->assertSame('Unit stats', $row->title);
        // The old address's ETag says nothing about the new one.
        $this->assertArrayNotHasKey('If-None-Match', $this->network->connections[1]['headers']);
    }

    public function test_a_move_to_an_address_another_listing_has_is_recorded_as_the_error(): void
    {
        $this->listing(self::OTHER, self::MOVED);
        $this->serve(self::SOURCE, self::widgetFile(self::MOVED));
        $this->serve(self::MOVED, '', [], 304);

        $this->run_job();

        $row = $this->row();
        $this->assertSame(self::SOURCE, $row->source_url);
        $this->assertSame("The file's @updateURL line now names ".self::MOVED.', and the listing cannot move there. Another listing already has that address.', $row->fetch_error);
        $this->assertStringStartsWith('2026-11-28 03:00:00', $row->fetch_error_at);
        $this->assertSame(self::ADDED, $row->fetched_at);
        $this->get(self::PAGE)->assertSee('The hub has not been able to read the widget file since');
    }

    public function test_a_move_onto_a_taken_down_address_is_refused(): void
    {
        $this->listing(self::OTHER, self::MOVED, ['state' => 'removed']);
        $this->serve(self::SOURCE, self::widgetFile(self::MOVED));
        $this->serve(self::MOVED, self::widgetFile(self::MOVED));

        $this->run_job();

        $this->assertSame(self::SOURCE, $this->row()->source_url);
        $this->assertStringEndsWith('A listing with that address was taken down.', $this->row()->fetch_error);
        // The removed listing is left out of the job.
        $this->assertSame([self::SOURCE], array_column($this->network->connections, 'url'));
        $this->assertSame(self::ADDED, $this->row(self::OTHER)->fetched_at);
    }

    public function test_a_move_to_an_address_that_fails_the_checks_keeps_the_old_one(): void
    {
        $this->serve(self::SOURCE, self::widgetFile('https://inside.example/w.lua'));

        $this->run_job();

        $row = $this->row();
        $this->assertSame(self::SOURCE, $row->source_url);
        $this->assertStringEndsWith('The address is on a private or local network. The hub cannot read those. Host the file somewhere public, such as a gist or a GitHub repository.', $row->fetch_error);
        $this->assertSame('"v1"', $row->etag);
        $this->assertCount(1, $this->network->connections);
    }

    public function test_a_new_address_that_names_a_third_one_is_not_followed(): void
    {
        $this->serve(self::SOURCE, self::widgetFile(self::MOVED));
        $this->serve(self::MOVED, self::widgetFile('https://widgets.example/v3.lua'));

        $this->run_job();

        $this->assertSame(self::SOURCE, $this->row()->source_url);
        $this->assertStringEndsWith("The file's @updateURL line names https://widgets.example/v3.lua, but you gave a different address. Make the line and the address the same.", $this->row()->fetch_error);
        $this->assertCount(2, $this->network->connections);
    }

    public function test_a_new_address_longer_than_a_listing_may_have_is_refused(): void
    {
        $this->serve(self::SOURCE, self::widgetFile('https://widgets.example/'.str_repeat('a', 500).'.lua'));

        $this->run_job();

        $this->assertStringEndsWith('An address may be at most 512 characters.', $this->row()->fetch_error);
        $this->assertCount(1, $this->network->connections);
    }

    /** @return array<string, array{string, string, string}> */
    public static function pageListings(): array
    {
        return [
            'a gist' => [self::GIST, self::GIST.'/raw', self::GIST_FILE],
            'a repository file page' => [
                'https://github.com/someone/widgets/blob/main/a.lua',
                'https://github.com/someone/widgets/raw/main/a.lua',
                'https://raw.githubusercontent.com/someone/widgets/main/a.lua',
            ],
        ];
    }

    #[DataProvider('pageListings')]
    public function test_a_page_address_is_fetched_again_from_its_raw_address(string $page, string $fetch, string $file): void
    {
        DB::table('widget')->delete();
        $this->listing(self::WIDGET, $page);
        $body = self::widgetFile($page, "-- new\n");
        $this->serve($fetch, '', ['location' => $file], 301);
        $this->serve($file, $body, ['etag' => '"v2"']);

        $this->run_job();

        $row = $this->row();
        $this->assertSame([$fetch, $file], array_column($this->network->connections, 'url'));
        $this->assertSame('"v1"', $this->network->connections[1]['headers']['If-None-Match']);
        $this->assertSame([$page, hash('sha256', $page), hash('sha256', $body), '"v2"'], [$row->source_url, $row->source_key, $row->sha256, $row->etag]);
        $this->assertNull($row->fetch_error);
    }

    public function test_a_raw_gist_listing_moves_when_its_header_names_the_gist(): void
    {
        $raw = self::GIST_FILE.'/unit_stats.lua';
        DB::table('widget')->delete();
        $this->listing(self::WIDGET, $raw);
        $body = self::widgetFile(self::GIST);
        $this->serve($raw, $body);
        $this->serve(self::GIST.'/raw', '', ['location' => self::GIST_FILE], 301);
        $this->serve(self::GIST_FILE, $body, ['etag' => '"gist"']);

        $this->run_job();

        $row = $this->row();
        $this->assertSame([self::GIST, hash('sha256', self::GIST), '"gist"'], [$row->source_url, $row->source_key, $row->etag]);
        $this->assertNull($row->fetch_error);
    }

    public function test_an_error_on_one_listing_does_not_stop_the_rest(): void
    {
        $this->listing(self::OTHER, self::MOVED);
        $network = Mockery::mock(Network::class);
        $network->shouldReceive('resolve')->andReturn(['93.184.216.34']);
        $network->shouldReceive('get')->once()->ordered()->andThrow(new RuntimeException('boom'));
        $network->shouldReceive('get')->once()->ordered()->andReturn(new Reply(304, [], ''));
        $this->app->instance(Network::class, $network);

        $this->artisan('widgets:fetch')->assertFailed();

        $this->assertStringStartsWith('2026-11-28 03:00:00', $this->row(self::OTHER)->fetched_at);
    }

    public function test_the_dry_run_fetches_and_writes_nothing(): void
    {
        $this->artisan('widgets:fetch --dry-run')->expectsOutputToContain('Would fetch 1 listed widgets.')->assertSuccessful();

        $this->assertSame([], $this->network->connections);
        $this->assertNull($this->row()->fetch_error);
    }

    public function test_the_scheduler_fetches_every_day(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'widgets:fetch'));
        $this->assertCount(1, $events);
        $this->assertSame('0 3 * * *', $events->first()->expression);
    }

    public function test_only_the_owner_and_moderators_are_offered_the_button(): void
    {
        $action = 'action="'.self::PAGE.'/fetch"';
        $this->get(self::PAGE)->assertOk()->assertDontSee($action, false);
        $this->as(self::STRANGER)->get(self::PAGE)->assertDontSee($action, false);
        $this->as(self::OWNER)->get(self::PAGE)->assertSee($action, false)->assertSee('Fetch now');
        $this->as(self::MODERATOR)->get(self::PAGE)->assertSee($action, false);
    }

    public function test_the_owner_asks_for_a_fetch_and_sees_the_answer(): void
    {
        $body = self::widgetFile(extra: "-- new\n");
        $this->serve(self::SOURCE, $body);

        $this->as(self::OWNER)->post(self::PAGE.'/fetch')->assertRedirect(self::PAGE);

        $this->assertSame(hash('sha256', $body), $this->row()->sha256);
        $this->get(self::PAGE)->assertSee('Fetched. The file has changed.');
    }

    public function test_the_owner_sees_why_a_fetch_failed(): void
    {
        $this->serve(self::SOURCE, 'gone', [], 404);

        $this->as(self::OWNER)->post(self::PAGE.'/fetch')->assertRedirect(self::PAGE);

        $this->get(self::PAGE)->assertSee('Nothing was found at that address. Check it opens in your browser and that the gist or repository is public.')->assertSee('The hub has not been able to read the widget file since');
    }

    public function test_only_editors_see_the_recorded_error_and_what_to_do(): void
    {
        $this->serve(self::SOURCE, 'gone', [], 404);
        $this->run_job();

        $this->get(self::PAGE)->assertSee('The hub has not been able to read the widget file since')
            ->assertDontSee('Nothing was found at that address. Check it opens in your browser and that the gist or repository is public.')->assertDontSee('press Fetch now');
        $this->as(self::STRANGER)->get(self::PAGE)->assertDontSee('Nothing was found at that address. Check it opens in your browser and that the gist or repository is public.');
        $this->as(self::OWNER)->get(self::PAGE)->assertSee('The last try said: Nothing was found at that address. Check it opens in your browser and that the gist or repository is public.')->assertSee('Fix the file or its address, then press Fetch now.');
        $this->as(self::MODERATOR)->get(self::PAGE)->assertSee('The last try said: Nothing was found at that address. Check it opens in your browser and that the gist or repository is public.');
    }

    public function test_a_failed_press_shows_its_error_once(): void
    {
        $this->serve(self::SOURCE, 'gone', [], 404);

        $this->as(self::OWNER)->post(self::PAGE.'/fetch');

        $page = $this->get(self::PAGE)->getContent();
        $this->assertSame(1, substr_count($page, 'Nothing was found at that address. Check it opens in your browser and that the gist or repository is public.'));
    }

    public function test_a_second_press_within_a_minute_fetches_nothing(): void
    {
        $this->serve(self::SOURCE, '', [], 304);
        $this->as(self::OWNER)->post(self::PAGE.'/fetch');

        $this->as(self::MODERATOR)->post(self::PAGE.'/fetch')->assertRedirect(self::PAGE);
        $this->get(self::PAGE)->assertSee('This listing was fetched less than a minute ago. Try again shortly.');
        $this->assertCount(1, $this->network->connections);

        $this->travel(61)->seconds();
        $this->as(self::OWNER)->post(self::PAGE.'/fetch');
        $this->assertCount(2, $this->network->connections);
    }

    public function test_nobody_else_can_ask_for_a_fetch(): void
    {
        $this->post(self::PAGE.'/fetch')->assertRedirect('/sign-in?next=%2Fwidget%2F'.self::WIDGET);
        $this->as(self::STRANGER)->post(self::PAGE.'/fetch')->assertForbidden();
        DB::table('widget')->update(['state' => 'removed']);
        $this->as(self::OWNER)->post(self::PAGE.'/fetch')->assertNotFound();

        $this->assertSame([], $this->network->connections);
    }
}
