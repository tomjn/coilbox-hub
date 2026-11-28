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
        $this->network = new FakeNetwork(['widgets.example' => [self::PUBLIC_IP], 'inside.example' => ['10.0.0.5'], 'v6.example' => ['fe80::1']]);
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
}
