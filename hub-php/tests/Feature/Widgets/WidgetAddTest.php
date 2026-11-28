<?php

namespace Tests\Feature\Widgets;

use App\Domain\Container\Container;
use App\Domain\Links\Network;
use App\Domain\Links\Reply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Links\FakeNetwork;
use Tests\Feature\Moderation\ModerationTestCase;

/** Adding a widget listing from its `@updateURL` address (#711), from the API and the web form. */
class WidgetAddTest extends ModerationTestCase
{
    use RefreshDatabase;

    private const BAR = 'aaaaaaaa-1111-4000-8000-000000000001';

    private const ZK = 'aaaaaaaa-1111-4000-8000-000000000002';

    private const SOURCE = 'https://widgets.example/unit_stats.lua';

    private const PUBLIC_IP = '93.184.216.34';

    private const GIST = '4275c7ddfeaa80accb6e327d86bfd1ad';

    private const GIST_API = 'https://api.github.com/gists/'.self::GIST;

    private const GIST_RAW = 'https://gist.githubusercontent.com/tomjn/'.self::GIST.'/raw/';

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
        foreach ([self::BAR => ['byar', 'Beyond All Reason'], self::ZK => ['zk', 'Zero-K']] as $id => [$shortname, $name]) {
            DB::table('game')->insert([
                'id' => $id, 'shortname' => $shortname, 'display_name' => $name, 'links' => '[]', 'conquest_factions' => '[]',
                'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000',
            ]);
        }
        $this->network = new FakeNetwork(['widgets.example' => [self::PUBLIC_IP], 'inside.example' => ['10.0.0.5'], 'v6.example' => ['fe80::1']]
            + array_fill_keys(['github.com', 'gist.github.com', 'api.github.com', 'gist.githubusercontent.com', 'raw.githubusercontent.com'], [self::PUBLIC_IP]));
        $this->app->instance(Network::class, $this->network);
        $this->supabase(['GET /auth/v1/user' => self::reply(['id' => self::MODERATOR, 'email' => 'mod@example.com'])]);
    }

    private static function widgetFile(string $header = self::SOURCE, string $extra = ''): string
    {
        return "-- @updateURL {$header}\nfunction widget:GetInfo()\n  return {\n    name = \"Unit stats\",\n    desc = \"Shows unit stats on hover\",\n    author = \"Someone\",\n    license = \"GPL-2.0-or-later\",\n  }\nend\n{$extra}";
    }

    private function serve(string $url, string $body, array $headers = [], int $status = 200): void
    {
        $this->network->replies[$url] = new Reply($status, $headers, $body);
    }

    /** @param array<string, mixed> $over */
    private function submit(array $over = [], string $token = 'access'): TestResponse
    {
        return $this->call('POST', '/api/v1/widgets', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$token, 'CONTENT_TYPE' => 'application/json'], json_encode($over + [
            'source_url' => self::SOURCE,
            'games' => ['byar'],
            'title' => 'Unit stats',
            'description' => 'Shows unit stats on hover',
            'author' => 'Someone',
            'licence' => 'GPL-2.0-or-later',
        ]));
    }

    /** @param array<string, string> $files Contents by file name. */
    private function serveGist(array $files, string $owner = 'tomjn'): void
    {
        $listing = [];
        foreach ($files as $name => $content) {
            $listing[$name] = ['filename' => $name, 'content' => $content, 'truncated' => false];
        }
        $this->serve(self::GIST_API, json_encode(['id' => self::GIST, 'owner' => ['login' => $owner], 'files' => $listing]), ['content-type' => 'application/json; charset=utf-8']);
    }

    /** @return list<string> */
    private function fetchedUrls(): array
    {
        return array_column($this->network->connections, 'url');
    }

    private function listed(string $url = self::SOURCE): ?object
    {
        return DB::table('widget')->where('source_url', $url)->first();
    }

    public function test_the_api_adds_a_listing_and_answers_with_it(): void
    {
        $body = self::widgetFile();
        $this->serve(self::SOURCE, $body, ['etag' => '"v1"']);

        $response = $this->submit(['games' => ['byar', 'zk', 'byar']])->assertCreated()->assertHeader('Cache-Control', 'no-store, private');
        $id = $response->json('id');
        $response->assertExactJson([
            'id' => $id,
            'source_url' => self::SOURCE,
            'title' => 'Unit stats',
            'description' => 'Shows unit stats on hover',
            'author' => 'Someone',
            'licence' => 'GPL-2.0-or-later',
            'games' => ['byar', 'zk'],
            'sha256' => hash('sha256', $body),
            'size' => strlen($body),
            'fetched_at' => $response->json('fetched_at'),
            'page_url' => 'https://hub.test/widget/'.$id,
        ]);

        $row = $this->listed();
        $this->assertNull($row->owner_user_id);
        $this->assertSame('"v1"', $row->etag);
        $this->assertSame('listed', $row->state);
        $this->assertCount(1, $this->network->connections);
        $this->assertSame(self::PUBLIC_IP, $this->network->connections[0]['ip']);
        $this->getJson('/api/v1/widgets/'.$id)->assertOk()->assertJsonPath('title', 'Unit stats');
    }

    public function test_the_api_adds_a_listing_with_missing_or_empty_games(): void
    {
        $this->serve(self::SOURCE, self::widgetFile());
        $other = 'https://widgets.example/clock.lua';
        $this->serve($other, self::widgetFile($other));

        $body = ['source_url' => self::SOURCE, 'title' => 'Unit stats', 'author' => 'Someone'];
        $created = $this->call('POST', '/api/v1/widgets', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer access', 'CONTENT_TYPE' => 'application/json'], json_encode($body))
            ->assertCreated()->assertJsonPath('games', []);
        $this->submit(['source_url' => $other, 'games' => []])->assertCreated()->assertJsonPath('games', []);

        $this->assertSame(0, DB::table('widget_game')->count());
        $this->getJson('/api/v1/widgets/'.$created->json('id'))->assertOk()->assertJsonPath('games', []);
    }

    public function test_the_api_needs_a_signed_in_hub_session(): void
    {
        $this->call('POST', '/api/v1/widgets', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}')->assertUnauthorized();
        $this->assertSame([], $this->network->connections);
    }

    public function test_an_address_that_is_not_https_is_refused_without_fetching(): void
    {
        $this->submit(['source_url' => 'http://widgets.example/unit_stats.lua'])->assertStatus(422)
            ->assertExactJson(['error' => 'The address must start with https://.', 'reason' => 'not_https']);
        $this->assertSame([], $this->network->connections);
        $this->assertSame(0, DB::table('widget')->count());
    }

    /** @return array<string, array{string, string}> */
    public static function privateAddresses(): array
    {
        return [
            'private IPv4 by DNS' => ['https://inside.example/w.lua', 'private_address'],
            'link local IPv6 by DNS' => ['https://v6.example/w.lua', 'private_address'],
            'loopback literal' => ['https://127.0.0.1/w.lua', 'private_address'],
            'IPv6 loopback literal' => ['https://[::1]/w.lua', 'private_address'],
            'link local IPv4 literal' => ['https://169.254.169.254/w.lua', 'private_address'],
            'another port' => ['https://widgets.example:8443/w.lua', 'bad_address'],
            'a user name' => ['https://me@widgets.example/w.lua', 'bad_address'],
        ];
    }

    #[DataProvider('privateAddresses')]
    public function test_a_private_address_is_refused_without_connecting(string $url, string $reason): void
    {
        $this->submit(['source_url' => $url])->assertStatus(422)->assertJsonPath('reason', $reason);
        $this->assertSame([], $this->network->connections);
    }

    public function test_a_redirect_to_a_private_address_is_refused(): void
    {
        $this->serve(self::SOURCE, '', ['location' => 'https://inside.example/w.lua'], 302);

        $this->submit()->assertStatus(422)->assertJsonPath('reason', 'private_address')
            ->assertJsonPath('error', 'The address redirects to https://inside.example/w.lua, which points at a private, loopback or link local network address.');
        $this->assertSame([self::PUBLIC_IP], $this->network->connectedIps());
    }

    public function test_a_redirect_to_plain_http_is_refused(): void
    {
        $this->serve(self::SOURCE, '', ['location' => 'http://widgets.example/w.lua'], 301);

        $this->submit()->assertStatus(422)->assertJsonPath('reason', 'not_https');
        $this->assertCount(1, $this->network->connections);
    }

    public function test_a_public_redirect_is_followed(): void
    {
        $this->serve(self::SOURCE, '', ['location' => 'https://widgets.example/v2.lua'], 302);
        $this->serve('https://widgets.example/v2.lua', self::widgetFile());

        $this->submit()->assertCreated();
        $this->assertCount(2, $this->network->connections);
    }

    public function test_a_file_over_the_container_ceiling_is_refused(): void
    {
        $this->serve(self::SOURCE, self::widgetFile(extra: str_repeat('-', Container::MAX_CONTAINER_BYTES)));

        $this->submit()->assertStatus(422)->assertJsonPath('reason', 'too_large')->assertJsonPath('error', 'The file is larger than 512 KiB.');
    }

    public function test_a_file_at_the_ceiling_is_accepted(): void
    {
        $file = self::widgetFile();
        $this->serve(self::SOURCE, $file.str_repeat('-', Container::MAX_CONTAINER_BYTES - strlen($file)));

        $this->submit()->assertCreated()->assertJsonPath('size', Container::MAX_CONTAINER_BYTES);
    }

    public function test_a_file_that_is_not_utf8_text_is_refused(): void
    {
        $this->serve(self::SOURCE, self::widgetFile(extra: "\xff\xfe\0"));

        $this->submit()->assertStatus(422)->assertJsonPath('reason', 'not_a_widget')->assertJsonPath('error', 'The file is not UTF-8 text.');
    }

    public function test_a_file_with_no_get_info_is_refused(): void
    {
        $this->serve(self::SOURCE, '-- @updateURL '.self::SOURCE."\nreturn {}\n");

        $this->submit()->assertStatus(422)->assertJsonPath('reason', 'not_a_widget');
    }

    public function test_a_file_with_no_header_is_refused(): void
    {
        $this->serve(self::SOURCE, "function widget:GetInfo() return {} end\n");

        $this->submit()->assertStatus(422)->assertJsonPath('reason', 'no_header');
    }

    public function test_a_header_naming_another_address_is_refused(): void
    {
        $this->serve(self::SOURCE, self::widgetFile('https://elsewhere.example/unit_stats.lua'));

        $this->submit()->assertStatus(422)->assertJsonPath('reason', 'header_mismatch')
            ->assertJsonPath('error', "The file's @updateURL line names https://elsewhere.example/unit_stats.lua, not this address.");
        $this->assertSame(0, DB::table('widget')->count());
    }

    public function test_an_address_another_listing_has_is_refused_with_that_listing(): void
    {
        $this->serve(self::SOURCE, self::widgetFile());
        $first = $this->submit()->assertCreated()->json('id');

        $this->submit()->assertStatus(409)->assertJsonPath('reason', 'duplicate')
            ->assertJsonPath('widget.id', $first)->assertJsonPath('widget.page_url', 'https://hub.test/widget/'.$first);
        $this->assertCount(1, $this->network->connections);
    }

    public function test_a_taken_down_address_cannot_be_added_again(): void
    {
        $this->serve(self::SOURCE, self::widgetFile());
        $this->submit()->assertCreated();
        DB::table('widget')->update(['state' => 'removed']);

        $this->submit()->assertStatus(409)->assertExactJson(['error' => 'A listing with that address was taken down, so it cannot be added again.', 'reason' => 'taken_down']);
    }

    public function test_the_api_checks_games_and_details_before_fetching(): void
    {
        $this->submit(['games' => ['nope']])->assertStatus(422)->assertJsonPath('reason', 'unknown_game');
        $this->submit(['games' => ['byar', 42]])->assertStatus(400)->assertJsonPath('reason', 'invalid');
        $this->submit(['games' => 'byar'])->assertStatus(400);
        $this->submit(['title' => '  '])->assertStatus(400)->assertJsonPath('error', "Give the widget's title.");
        $this->submit(['author' => null])->assertStatus(400);
        $this->submit(['title' => str_repeat('a', 121)])->assertStatus(400);
        $this->submit(['source_url' => 42])->assertStatus(400);
        $this->call('POST', '/api/v1/widgets', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer access', 'CONTENT_TYPE' => 'application/json'], '[1]')->assertStatus(400);
        $this->assertSame([], $this->network->connections);
    }

    public function test_an_error_status_is_refused(): void
    {
        $this->serve(self::SOURCE, 'gone', [], 404);

        $this->submit()->assertStatus(422)->assertJsonPath('reason', 'unreachable')->assertJsonPath('error', 'The address answered HTTP 404.');
    }

    public function test_the_form_needs_sign_in(): void
    {
        $this->get('/widgets/new')->assertRedirect('/sign-in?next=%2Fwidgets%2Fnew');
    }

    public function test_the_form_fills_in_the_details_then_saves(): void
    {
        $body = self::widgetFile();
        $this->serve(self::SOURCE, $body);

        $this->signedIn()->get('/widgets/new')->assertOk()->assertSee('Add a widget')->assertSee('Zero-K')->assertSee('name="games[]"', false);
        $this->signedIn()->post('/widgets/new', ['source_url' => self::SOURCE, 'games' => ['zk']])->assertRedirect('/widgets/new');
        $this->get('/widgets/new')->assertOk()
            ->assertSee('Made for')
            ->assertSee('Zero-K')
            ->assertSee('value="Unit stats"', false)
            ->assertSee('Shows unit stats on hover')
            ->assertSee('value="Someone"', false)
            ->assertSee('value="GPL-2.0-or-later"', false);

        $saved = $this->post('/widgets', ['title' => 'Unit stats, fixed', 'description' => '', 'author' => 'Someone', 'licence' => 'MIT']);
        $row = $this->listed();
        $saved->assertRedirect('/widget/'.$row->id);
        $this->assertSame('Unit stats, fixed', $row->title);
        $this->assertNull($row->description);
        $this->assertSame('MIT', $row->licence);
        $this->assertSame(hash('sha256', $body), $row->sha256);
        $this->assertSame([self::ZK], DB::table('widget_game')->where('widget_id', $row->id)->pluck('game_id')->all());
        // Fetched once, at the first step.
        $this->assertCount(1, $this->network->connections);
        $this->get('/widget/'.$row->id)->assertOk()->assertSee('Unit stats, fixed');
    }

    public function test_the_form_asks_about_games_only_inside_a_closed_section(): void
    {
        $this->signedIn()->get('/widgets/new')->assertOk()
            ->assertSeeInOrder(['<details', '<summary', 'Does this widget need a specific game?', '</summary>', 'name="games[]"', '</details>'], false)
            ->assertDontSee('<details open', false)
            ->assertSee('Check the file')
            ->assertDontSee('Read the widget')
            ->assertDontSee('Games it is for')
            ->assertDontSee('at least one game');
    }

    public function test_the_form_adds_a_widget_with_no_game(): void
    {
        $this->serve(self::SOURCE, self::widgetFile());

        $this->signedIn()->post('/widgets/new', ['source_url' => self::SOURCE])->assertRedirect('/widgets/new');
        $this->get('/widgets/new')->assertOk()->assertSee('value="Unit stats"', false)->assertDontSee('Made for')->assertSee('Add the widget');
        $this->post('/widgets', ['title' => 'Unit stats', 'author' => 'Someone']);

        $row = $this->listed();
        $this->assertNotNull($row);
        $this->assertSame(0, DB::table('widget_game')->count());
        $this->get('/widget/'.$row->id)->assertOk()->assertDontSee('Made for')->assertDontSee('Zero-K');
    }

    public function test_a_refused_check_keeps_the_picked_games_open(): void
    {
        $this->signedIn()->post('/widgets/new', ['source_url' => 'http://widgets.example/unit_stats.lua', 'games' => ['zk']]);
        $this->get('/widgets/new')->assertOk()->assertSee('<details open', false)->assertSee('value="zk" checked', false);
    }

    public function test_the_form_shows_why_an_address_is_refused(): void
    {
        $this->signedIn()->post('/widgets/new', ['source_url' => 'http://widgets.example/unit_stats.lua', 'games' => ['byar']])
            ->assertRedirect('/widgets/new');
        $this->get('/widgets/new')->assertOk()->assertSee('The address must start with https://.')
            ->assertSee('value="http://widgets.example/unit_stats.lua"', false);
        $this->assertSame([], $this->network->connections);
    }

    public function test_saving_without_the_first_step_goes_back_to_it(): void
    {
        $this->signedIn()->post('/widgets', ['title' => 'X', 'author' => 'Y'])->assertRedirect('/widgets/new');
        $this->assertSame(0, DB::table('widget')->count());
    }

    public function test_the_gallery_links_to_the_form(): void
    {
        $this->get('/gallery')->assertOk()->assertSee('href="/widgets/new"', false);
    }

    public function test_the_widgets_address_goes_to_the_gallerys_widgets(): void
    {
        $this->get('/widgets')->assertStatus(302)->assertRedirect('/gallery?kind=widget');
        $this->get('/widgets/')->assertStatus(302)->assertRedirect('/gallery?kind=widget');
    }

    public function test_publish_links_to_the_form(): void
    {
        $this->get('/publish')->assertOk()->assertSee('href="/widgets/new"', false);
    }

    /** @return array<string, array{string}> */
    public static function gistPages(): array
    {
        $page = 'https://gist.github.com/tomjn/'.self::GIST;

        return [
            'plain' => [$page],
            'a trailing slash' => [$page.'/'],
            'a file anchor' => [$page.'#file-unit_stats-lua'],
            'a revision' => [$page.'/ccbfbd7831fd14416aba11e87517e429bc118632'],
            'the owner in another case' => ['https://gist.github.com/TomJN/'.self::GIST],
        ];
    }

    #[DataProvider('gistPages')]
    public function test_a_gist_page_address_lists_the_file_at_its_raw_address(string $page): void
    {
        $raw = self::GIST_RAW.'unit_stats.lua';
        $this->serveGist(['unit_stats.lua' => self::widgetFile($raw)]);
        $this->serve($raw, self::widgetFile($raw));

        $this->submit(['source_url' => $page])->assertCreated()->assertJsonPath('source_url', $raw);

        $this->assertSame(hash('sha256', $raw), $this->listed($raw)->source_key);
        $this->assertSame([self::GIST_API, $raw], $this->fetchedUrls());
        $this->assertStringStartsWith('CoilboxHub/', $this->network->connections[0]['headers']['User-Agent']);
        $this->assertArrayNotHasKey('Authorization', $this->network->connections[0]['headers']);
    }

    public function test_a_gist_of_several_files_uses_the_one_that_names_its_own_address(): void
    {
        $raw = self::GIST_RAW.'unit_stats.lua';
        $this->serveGist([
            'README.md' => '-- @updateURL '.self::GIST_RAW."README.md\n",
            'helper.lua' => "return {}\n",
            'old.lua' => self::widgetFile($raw),
            'unit_stats.lua' => self::widgetFile($raw),
        ]);
        $this->serve($raw, self::widgetFile($raw));

        $this->submit(['source_url' => 'https://gist.github.com/tomjn/'.self::GIST])->assertCreated()->assertJsonPath('source_url', $raw);
    }

    /** @return array<string, array{list<string>}> */
    public static function gistsWithNoOneWidget(): array
    {
        return ['none names itself' => [[]], 'two name themselves' => [['a.lua', 'b.lua']]];
    }

    /** @param list<string> $own */
    #[DataProvider('gistsWithNoOneWidget')]
    public function test_a_gist_of_several_files_without_exactly_one_such_file_is_refused(array $own): void
    {
        $files = [];
        foreach (['a.lua', 'b.lua'] as $name) {
            $files[$name] = in_array($name, $own, true) ? self::widgetFile(self::GIST_RAW.$name) : "return {}\n";
        }
        $this->serveGist($files);

        $this->submit(['source_url' => 'https://gist.github.com/tomjn/'.self::GIST])->assertStatus(422)->assertExactJson([
            'error' => 'The gist holds more than one file, and the hub needs exactly one .lua file whose @updateURL line names its own raw address. Give the raw address of the widget file instead.',
            'reason' => 'bad_address',
        ]);
        $this->assertSame([self::GIST_API], $this->fetchedUrls());
        $this->assertSame(0, DB::table('widget')->count());
    }

    /** @return array<string, array{int, string, string}> */
    public static function gistListingFailures(): array
    {
        return [
            'not found' => [404, '{}', 'GitHub has no gist at that address (HTTP 404).'],
            'rate limited' => [403, '{}', 'GitHub would not list the gist\'s files (HTTP 403). It may be limiting how often the hub asks. Try again later, or give the raw address of the widget file.'],
            'too many requests' => [429, '{}', 'GitHub would not list the gist\'s files (HTTP 429). It may be limiting how often the hub asks. Try again later, or give the raw address of the widget file.'],
            'a server error' => [502, '', 'The hub could not list the gist\'s files on GitHub (HTTP 502). Try again later, or give the raw address of the widget file.'],
            'not a listing' => [200, '<html></html>', 'GitHub did not answer with a list of the gist\'s files. Give the raw address of the widget file.'],
        ];
    }

    #[DataProvider('gistListingFailures')]
    public function test_a_gist_github_will_not_list_is_refused(int $status, string $body, string $message): void
    {
        $this->serve(self::GIST_API, $body, [], $status);

        $this->submit(['source_url' => 'https://gist.github.com/tomjn/'.self::GIST])->assertStatus(422)
            ->assertExactJson(['error' => $message, 'reason' => 'unreachable']);
    }

    public function test_a_gist_page_for_an_address_already_listed_is_refused_with_that_listing(): void
    {
        $raw = self::GIST_RAW.'unit_stats.lua';
        $this->serveGist(['unit_stats.lua' => self::widgetFile($raw)]);
        $this->serve($raw, self::widgetFile($raw));
        $first = $this->submit(['source_url' => $raw])->assertCreated()->json('id');

        $this->submit(['source_url' => 'https://gist.github.com/tomjn/'.self::GIST])->assertStatus(409)
            ->assertJsonPath('reason', 'duplicate')->assertJsonPath('widget.id', $first);
        $this->assertSame([$raw, self::GIST_API], $this->fetchedUrls());
    }

    public function test_a_gist_page_is_not_looked_up_when_the_games_are_wrong(): void
    {
        $this->submit(['source_url' => 'https://gist.github.com/tomjn/'.self::GIST, 'games' => ['nope']])
            ->assertStatus(422)->assertJsonPath('reason', 'unknown_game');
        $this->assertSame([], $this->network->connections);
    }

    public function test_a_repository_file_page_lists_the_raw_file(): void
    {
        $raw = 'https://raw.githubusercontent.com/someone/widgets/main/LuaUI/Widgets/unit_stats.lua';
        $this->serve($raw, self::widgetFile($raw));

        $this->submit(['source_url' => 'https://github.com/someone/widgets/blob/main/LuaUI/Widgets/unit_stats.lua?plain=1#L3'])
            ->assertCreated()->assertJsonPath('source_url', $raw);
        $this->assertSame([$raw], $this->fetchedUrls());
    }

    public function test_a_refusal_of_a_found_file_says_which_address_was_read(): void
    {
        $raw = 'https://raw.githubusercontent.com/someone/widgets/abc123/unit_stats.lua';
        $this->serve($raw, self::widgetFile());

        $this->submit(['source_url' => 'https://github.com/someone/widgets/blob/abc123/unit_stats.lua'])->assertStatus(422)->assertExactJson([
            'error' => 'The hub read '.$raw.'. The file\'s @updateURL line names '.self::SOURCE.', not this address.',
            'reason' => 'header_mismatch',
        ]);
    }

    public function test_a_found_address_over_the_limit_is_refused(): void
    {
        $start = 'https://github.com/someone/widgets/blob/main/';
        $page = $start.str_repeat('a', 512 - strlen($start));

        $this->submit(['source_url' => $page])->assertStatus(400)->assertJsonPath('error', 'The address may be at most 512 characters.');
        $this->assertSame([], $this->network->connections);
    }

    /** @return array<string, array{array<string, string>, string}> */
    public static function webPages(): array
    {
        return [
            'a page' => [['content-type' => 'text/html; charset=utf-8'], "<!DOCTYPE html>\n<html><body>function widget:GetInfo() end</body></html>"],
            'a byte order mark and blank lines first' => [[], "\u{FEFF}\n  <html></html>"],
            'a large page' => [[], '<html>'.str_repeat('a', Container::MAX_CONTAINER_BYTES)],
            'a page that is not UTF-8' => [[], "<html>\xff</html>"],
        ];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('webPages')]
    public function test_a_web_page_is_refused_as_one(array $headers, string $body): void
    {
        $this->serve('https://github.com/', $body, $headers);

        $this->submit(['source_url' => 'https://github.com/'])->assertStatus(422)->assertExactJson([
            'error' => 'That address is a web page, not the widget file. Give the raw address of the widget file.',
            'reason' => 'not_a_widget',
        ]);
    }

    public function test_a_lua_file_served_as_html_is_accepted(): void
    {
        $this->serve(self::SOURCE, self::widgetFile(), ['content-type' => 'text/html']);

        $this->submit()->assertCreated();
    }

    public function test_the_form_shows_the_found_address_before_saving(): void
    {
        $raw = self::GIST_RAW.'unit_stats.lua';
        $page = 'https://gist.github.com/tomjn/'.self::GIST;
        $this->serveGist(['unit_stats.lua' => self::widgetFile($raw)]);
        $this->serve($raw, self::widgetFile($raw));

        $this->signedIn()->get('/widgets/new')->assertOk()->assertSee('A gist page or a GitHub file page works too.');
        $this->signedIn()->post('/widgets/new', ['source_url' => $page])->assertRedirect('/widgets/new');
        $this->get('/widgets/new')->assertOk()->assertSee('File address')->assertSee($raw);
        $this->post('/widgets', ['title' => 'Unit stats', 'author' => 'Someone']);

        $this->assertSame($raw, DB::table('widget')->value('source_url'));
    }
}
