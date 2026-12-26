<?php

namespace Tests\Feature\Widgets;

use App\Domain\Container\Container;
use App\Domain\Links\Network;
use App\Domain\Links\Reply;
use App\Domain\Widgets\WidgetAdd;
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

    private const GIST_PAGE = 'https://gist.github.com/tomjn/'.self::GIST;

    private const GIST_FILE = 'https://gist.githubusercontent.com/tomjn/'.self::GIST.'/raw';

    private const FILE_PAGE = 'https://github.com/someone/widgets/blob/main/LuaUI/Widgets/unit_stats.lua';

    private const FILE_FETCH = 'https://github.com/someone/widgets/raw/main/LuaUI/Widgets/unit_stats.lua';

    private const FILE_RAW = 'https://raw.githubusercontent.com/someone/widgets/main/LuaUI/Widgets/unit_stats.lua';

    private FakeNetwork $network;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'https://hub.test',
        ]);
        foreach ([self::BAR => ['byar', 'Beyond All Reason'], self::ZK => ['zk', 'Zero-K']] as $id => [$shortname, $name]) {
            DB::table('game')->insert([
                'id' => $id, 'shortname' => $shortname, 'display_name' => $name, 'links' => '[]', 'conquest_factions' => '[]',
                'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000',
            ]);
        }
        $this->network = new FakeNetwork(['widgets.example' => [self::PUBLIC_IP], 'inside.example' => ['10.0.0.5'], 'v6.example' => ['fe80::1']]
            + array_fill_keys(['github.com', 'gist.github.com', 'gist.githubusercontent.com', 'raw.githubusercontent.com'], [self::PUBLIC_IP]));
        $this->app->instance(Network::class, $this->network);
    }

    /** A signed in session for the moderator, the way HubSession stores one. */
    private static function widgetFile(string $header = self::SOURCE, string $extra = ''): string
    {
        return "-- @updateURL {$header}\nfunction widget:GetInfo()\n  return {\n    name = \"Unit stats\",\n    desc = \"Shows unit stats on hover\",\n    author = \"Someone\",\n    license = \"GPL-2.0-or-later\",\n  }\nend\n{$extra}";
    }

    private function serve(string $url, string $body, array $headers = [], int $status = 200): void
    {
        $this->network->replies[$url] = new Reply($status, $headers, $body);
    }

    /** @param array<string, mixed> $over */
    private function submit(array $over = []): TestResponse
    {
        return $this->call('POST', '/api/v1/widgets', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->hubToken(self::MODERATOR, ['email' => 'mod@example.com']), 'CONTENT_TYPE' => 'application/json'], json_encode($over + [
            'source_url' => self::SOURCE,
            'games' => ['byar'],
            'title' => 'Unit stats',
            'description' => 'Shows unit stats on hover',
            'author' => 'Someone',
            'licence' => 'GPL-2.0-or-later',
        ]));
    }

    /** A gist's `/raw`, which GitHub redirects to the file. */
    private function serveGist(string $body): void
    {
        $this->serve(self::GIST_PAGE.'/raw', '', ['location' => self::GIST_FILE], 301);
        $this->serve(self::GIST_FILE, $body, ['etag' => '"gist"']);
    }

    /** A file page's `/raw`, which GitHub redirects to the file. */
    private function serveFilePage(string $body): void
    {
        $this->serve(self::FILE_FETCH, '', ['location' => self::FILE_RAW], 302);
        $this->serve(self::FILE_RAW, $body);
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
        $created = $this->call('POST', '/api/v1/widgets', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->hubToken(self::MODERATOR, ['email' => 'mod@example.com']), 'CONTENT_TYPE' => 'application/json'], json_encode($body))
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
            ->assertExactJson(['error' => WidgetAdd::NOT_HTTPS, 'reason' => 'not_https']);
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
            ->assertJsonPath('error', 'The address redirects to https://inside.example/w.lua, which is on a private or local network. The hub cannot read those. Host the file somewhere public, such as a gist or a GitHub repository.');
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

        $this->submit()->assertStatus(422)->assertJsonPath('reason', 'too_large')->assertJsonPath('error', 'The file is larger than 512 KiB. Make it smaller and try again.');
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

        $this->submit()->assertStatus(422)->assertJsonPath('reason', 'not_a_widget')->assertJsonPath('error', 'The file is not UTF-8 text. Save it as UTF-8 text and try again.');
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
            ->assertJsonPath('error', "The file's @updateURL line names https://elsewhere.example/unit_stats.lua, but you gave a different address. Make the line and the address the same.");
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
        $this->call('POST', '/api/v1/widgets', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->hubToken(self::MODERATOR, ['email' => 'mod@example.com']), 'CONTENT_TYPE' => 'application/json'], '[1]')->assertStatus(400);
        $this->assertSame([], $this->network->connections);
    }

    /** @return array<string, array{int, string}> */
    public static function statusAdvice(): array
    {
        return [
            'not found' => [404, 'Nothing was found at that address. Check it opens in your browser and that the gist or repository is public.'],
            'gone' => [410, 'Nothing was found at that address. Check it opens in your browser and that the gist or repository is public.'],
            'unauthorised' => [401, 'The address would not let the hub read it. Check the gist or repository is public and the file does not need a sign in.'],
            'forbidden' => [403, 'The address would not let the hub read it. Check the gist or repository is public and the file does not need a sign in.'],
            'too many requests' => [429, 'The site asked the hub to slow down. Try again in a few minutes.'],
            'server error' => [503, 'The site that holds the file had an error (HTTP 503). Try again later, and check the file opens in your browser.'],
            'another status' => [418, 'The address answered HTTP 418, not the file. Check it opens in your browser and shows the widget file.'],
        ];
    }

    #[DataProvider('statusAdvice')]
    public function test_an_error_status_says_what_to_check(int $status, string $advice): void
    {
        $this->serve(self::SOURCE, 'nope', [], $status);

        $this->submit()->assertStatus(422)->assertExactJson(['error' => $advice, 'reason' => 'unreachable']);
    }

    /** @return array<string, array{string, string}> */
    public static function reasonCodes(): array
    {
        return [
            'not_https' => ['not_https', 'redirect to http'],
            'private_address' => ['private_address', 'redirect to private'],
            'bad_address' => ['bad_address', 'another port'],
            'unreachable by status' => ['unreachable', 'status'],
            'unreachable by no connection' => ['unreachable', 'no answer'],
            'unreachable by redirects' => ['unreachable', 'redirect loop'],
            'too_large' => ['too_large', 'large'],
            'not_a_widget for a web page' => ['not_a_widget', 'web page'],
            'not_a_widget for no GetInfo' => ['not_a_widget', 'no GetInfo'],
            'no_header' => ['no_header', 'no header'],
            'header_mismatch' => ['header_mismatch', 'mismatch'],
        ];
    }

    /** The wording changed in #777. The codes Coilbox acts on did not. */
    #[DataProvider('reasonCodes')]
    public function test_each_refusal_keeps_its_reason_code(string $reason, string $case): void
    {
        $url = self::SOURCE;
        switch ($case) {
            case 'redirect to http':
                $this->serve($url, '', ['location' => 'http://widgets.example/w.lua'], 301);
                break;
            case 'redirect to private':
                $this->serve($url, '', ['location' => 'https://inside.example/w.lua'], 302);
                break;
            case 'another port':
                $url = 'https://widgets.example:8443/w.lua';
                break;
            case 'status':
                $this->serve($url, '', [], 500);
                break;
            case 'no answer':
                break;
            case 'redirect loop':
                $this->serve($url, '', ['location' => $url], 302);
                break;
            case 'large':
                $this->serve($url, self::widgetFile(extra: str_repeat('-', Container::MAX_CONTAINER_BYTES)));
                break;
            case 'web page':
                $this->serve($url, '<html></html>');
                break;
            case 'no GetInfo':
                $this->serve($url, '-- @updateURL '.$url."\nreturn {}\n");
                break;
            case 'no header':
                $this->serve($url, "function widget:GetInfo() end\n");
                break;
            case 'mismatch':
                $this->serve($url, self::widgetFile('https://elsewhere.example/other.lua'));
                break;
        }

        $response = $this->submit(['source_url' => $url])->assertStatus(422)->assertJsonPath('reason', $reason);
        $this->assertNotEmpty($response->json('error'));
    }

    public function test_an_error_status_is_refused(): void
    {
        $this->serve(self::SOURCE, 'gone', [], 404);

        $this->submit()->assertStatus(422)->assertJsonPath('reason', 'unreachable')->assertJsonPath('error', 'Nothing was found at that address. Check it opens in your browser and that the gist or repository is public.');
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
        $this->get('/widget/'.$row->id)->assertOk()->assertSee('Unit stats, fixed')
            ->assertSee('Widget added.')
            ->assertSee('Adding a widget does not make you its owner.')
            ->assertSeeInOrder(['<details open>', 'Ask to own this widget'], false);
        // Only once, straight after adding.
        $this->get('/widget/'.$row->id)->assertOk()->assertDontSee('Widget added.')->assertDontSee('<details open>', false);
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
        $this->get('/widgets/new')->assertOk()->assertSee(WidgetAdd::NOT_HTTPS)
            ->assertSee('value="http://widgets.example/unit_stats.lua"', false)
            ->assertSee('aria-describedby="source-url-hint source-url-error"', false)
            ->assertSee('aria-invalid="true"', false);
        $this->assertSame([], $this->network->connections);
    }

    public function test_a_refused_second_address_clears_the_first_widgets_details(): void
    {
        $this->serve(self::SOURCE, self::widgetFile());

        $this->signedIn()->post('/widgets/new', ['source_url' => self::SOURCE]);
        $this->post('/widgets/new', ['source_url' => 'http://widgets.example/unit_stats.lua']);

        $this->get('/widgets/new')->assertOk()->assertSee(WidgetAdd::NOT_HTTPS)->assertDontSee('value="Unit stats"', false);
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

    /** @return array<string, array{string, string}> */
    public static function gistPages(): array
    {
        $page = self::GIST_PAGE;

        return [
            'plain' => [$page, $page],
            'a trailing slash' => [$page.'/', $page],
            'a file anchor' => [$page.'#file-unit_stats-lua', $page],
            'a slash and a file anchor' => [$page.'/#file-unit_stats-lua', $page],
            'a query' => [$page.'?permalink_comment_id=1', $page],
            'a header with a slash and anchor' => [$page, $page.'/#file-unit_stats-lua'],
        ];
    }

    #[DataProvider('gistPages')]
    public function test_a_gist_address_is_the_listings_address(string $given, string $header): void
    {
        $body = self::widgetFile($header);
        $this->serveGist($body);

        $this->submit(['source_url' => $given])->assertCreated()->assertJsonPath('source_url', self::GIST_PAGE);

        $row = $this->listed(self::GIST_PAGE);
        $this->assertSame(hash('sha256', self::GIST_PAGE), $row->source_key);
        $this->assertSame([hash('sha256', $body), '"gist"'], [$row->sha256, $row->etag]);
        $this->assertSame([self::GIST_PAGE.'/raw', self::GIST_FILE], $this->fetchedUrls());
    }

    public function test_a_gist_address_is_refused_when_the_header_names_the_raw_file(): void
    {
        $raw = self::GIST_FILE.'/unit_stats.lua';
        $this->serveGist(self::widgetFile($raw));

        $this->submit(['source_url' => self::GIST_PAGE])->assertStatus(422)->assertExactJson([
            'error' => 'The file\'s @updateURL line names '.$raw.', but you gave a different address. Make the line and the address the same.',
            'reason' => 'header_mismatch',
        ]);
        $this->assertSame(0, DB::table('widget')->where('source_url', self::GIST_PAGE)->count());
    }

    public function test_a_gists_raw_file_address_is_read_as_it_is(): void
    {
        $raw = self::GIST_FILE.'/unit_stats.lua';
        $this->serve($raw, self::widgetFile($raw));

        $this->submit(['source_url' => $raw])->assertCreated()->assertJsonPath('source_url', $raw);
        $this->assertSame([$raw], $this->fetchedUrls());
    }

    public function test_a_gist_revision_address_is_not_a_gist_address(): void
    {
        $revision = self::GIST_PAGE.'/ccbfbd7831fd14416aba11e87517e429bc118632';
        $this->serve($revision, '<!DOCTYPE html><html></html>');

        $this->submit(['source_url' => $revision])->assertStatus(422)->assertJsonPath('reason', 'not_a_widget');
        $this->assertSame([$revision], $this->fetchedUrls());
    }

    public function test_a_gist_address_already_listed_is_refused_without_fetching(): void
    {
        $this->serveGist(self::widgetFile(self::GIST_PAGE));
        $first = $this->submit(['source_url' => self::GIST_PAGE])->assertCreated()->json('id');

        $this->submit(['source_url' => self::GIST_PAGE.'/#file-unit_stats-lua'])->assertStatus(409)
            ->assertJsonPath('reason', 'duplicate')->assertJsonPath('widget.id', $first);
        $this->assertCount(2, $this->network->connections);
    }

    public function test_a_gist_redirect_to_a_private_address_is_refused(): void
    {
        $this->serve(self::GIST_PAGE.'/raw', '', ['location' => 'https://inside.example/w.lua'], 301);

        $this->submit(['source_url' => self::GIST_PAGE])->assertStatus(422)->assertJsonPath('reason', 'private_address')
            ->assertJsonPath('error', 'The address redirects to https://inside.example/w.lua, which is on a private or local network. The hub cannot read those. Host the file somewhere public, such as a gist or a GitHub repository.');
        $this->assertCount(1, $this->network->connections);
    }

    public function test_an_error_from_a_gist_is_not_called_a_redirect(): void
    {
        $this->serve(self::GIST_PAGE.'/raw', '', [], 404);

        $this->submit(['source_url' => self::GIST_PAGE])->assertStatus(422)->assertExactJson(['error' => 'Nothing was found at that address. Check it opens in your browser and that the gist or repository is public.', 'reason' => 'unreachable']);
    }

    /** @return array<string, array{string}> */
    public static function filePages(): array
    {
        return ['plain' => [''], 'a query and a line' => ['?plain=1#L3']];
    }

    #[DataProvider('filePages')]
    public function test_a_repository_file_page_is_the_listings_address(string $end): void
    {
        $this->serveFilePage(self::widgetFile(self::FILE_PAGE));

        $this->submit(['source_url' => self::FILE_PAGE.$end])->assertCreated()->assertJsonPath('source_url', self::FILE_PAGE);

        $this->assertSame(hash('sha256', self::FILE_PAGE), $this->listed(self::FILE_PAGE)->source_key);
        $this->assertSame([self::FILE_FETCH, self::FILE_RAW], $this->fetchedUrls());
    }

    public function test_a_repository_file_page_is_refused_when_the_header_names_the_raw_file(): void
    {
        $this->serveFilePage(self::widgetFile(self::FILE_RAW));

        $this->submit(['source_url' => self::FILE_PAGE])->assertStatus(422)->assertExactJson([
            'error' => 'The file\'s @updateURL line names '.self::FILE_RAW.', but you gave a different address. Make the line and the address the same.',
            'reason' => 'header_mismatch',
        ]);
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
            'error' => 'That address is a web page, not the widget file. Use the address of the raw file, a gist\'s own address or a GitHub file page.',
            'reason' => 'not_a_widget',
        ]);
    }

    public function test_a_lua_file_served_as_html_is_accepted(): void
    {
        $this->serve(self::SOURCE, self::widgetFile(), ['content-type' => 'text/html']);

        $this->submit()->assertCreated();
    }

    public function test_the_form_shows_the_address_it_will_keep_before_saving(): void
    {
        $this->serveGist(self::widgetFile(self::GIST_PAGE));

        $this->signedIn()->get('/widgets/new')->assertOk()->assertSee('A gist address, a GitHub file page or the raw file address.');
        $this->signedIn()->post('/widgets/new', ['source_url' => self::GIST_PAGE.'/#file-unit_stats-lua'])->assertRedirect('/widgets/new');
        $this->get('/widgets/new')->assertOk()->assertSee('File address')->assertSee(self::GIST_PAGE)->assertDontSee('#file-unit_stats-lua');
        $this->post('/widgets', ['title' => 'Unit stats', 'author' => 'Someone']);

        $this->assertSame(self::GIST_PAGE, DB::table('widget')->value('source_url'));
    }
}
