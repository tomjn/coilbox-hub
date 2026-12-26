<?php

namespace Tests\Feature\Skins;

use App\Domain\Container\Container;
use App\Domain\Links\Network;
use App\Domain\Links\Reply;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Links\FakeNetwork;
use Tests\Feature\Moderation\ModerationTestCase;

/** Adding a skin listing from its GitHub repo, and reading it (#974). */
class SkinAddTest extends ModerationTestCase
{
    use RefreshDatabase;

    private const REPO = 'Someone/Core-Prime';

    private const LATEST = 'https://github.com/Someone/Core-Prime/releases/latest/download/skin.json';

    private const TAGGED = 'https://github.com/Someone/Core-Prime/releases/download/v1/skin.json';

    private const ASSET = 'https://release-assets.githubusercontent.com/skin.json?sig=abc';

    private const PUBLIC_IP = '93.184.216.34';

    private FakeNetwork $network;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
        $this->network = new FakeNetwork(['inside.example' => ['10.0.0.5']]
            + array_fill_keys(['github.com', 'release-assets.githubusercontent.com'], [self::PUBLIC_IP]));
        $this->app->instance(Network::class, $this->network);
    }

    /** @param array<string, mixed> $over */
    private static function skinJson(array $over = []): string
    {
        return json_encode($over + [
            'version' => 1,
            'name' => 'Core Prime',
            'description' => 'A dark red command console.',
            'author' => 'someone',
            'licence' => 'MIT',
        ]);
    }

    private function serve(string $url, string $body, array $headers = [], int $status = 200): void
    {
        $this->network->replies[$url] = new Reply($status, $headers, $body);
    }

    /** The two redirects GitHub takes from the latest release's address to the file. */
    private function serveRelease(string $body): void
    {
        $this->serve(self::LATEST, '', ['location' => self::TAGGED], 302);
        $this->serve(self::TAGGED, '', ['location' => self::ASSET], 302);
        $this->serve(self::ASSET, $body, ['etag' => '"v1"']);
    }

    private function sendBody(string $content, bool $signedIn = true): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json'];
        if ($signedIn) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer '.$this->hubToken(self::MODERATOR, ['email' => 'mod@example.com']);
        }

        return $this->call('POST', '/api/v1/skins', [], [], [], $server, $content);
    }

    private function submit(mixed $repo = self::REPO): TestResponse
    {
        return $this->sendBody(json_encode(['repo' => $repo]));
    }

    private function refused(TestResponse $response, int $status, string $reason): void
    {
        $response->assertStatus($status)->assertJsonPath('reason', $reason);
        $this->assertNotEmpty($response->json('error'));
        $this->assertSame(0, DB::table('skin')->count());
    }

    public function test_the_api_adds_a_listing_and_answers_with_it(): void
    {
        $body = self::skinJson();
        $this->serveRelease($body);

        $response = $this->submit()->assertCreated()->assertHeader('Cache-Control', 'no-store, private');
        $id = $response->json('id');
        $listing = [
            'id' => $id,
            'repo' => self::REPO,
            'title' => 'Core Prime',
            'description' => 'A dark red command console.',
            'author' => 'someone',
            'licence' => 'MIT',
            'image_url' => null,
            'page_url' => 'https://hub.test/skin/'.$id,
        ];
        $response->assertExactJson($listing);
        $this->getJson('/api/v1/skins/'.$id)->assertOk()->assertExactJson($listing);

        $row = DB::table('skin')->first();
        $this->assertNull($row->owner_user_id);
        $this->assertSame('listed', $row->state);
        $this->assertSame(hash('sha256', 'someone/core-prime'), $row->source_key);
        $this->assertSame([hash('sha256', $body), strlen($body), '"v1"'], [$row->sha256, (int) $row->size, $row->etag]);
        $this->assertNotNull($row->fetched_at);
        $this->assertSame([self::LATEST, self::TAGGED, self::ASSET], array_column($this->network->connections, 'url'));
    }

    public function test_the_api_needs_a_signed_in_hub_session(): void
    {
        $this->sendBody('{}', signedIn: false)->assertUnauthorized();
        $this->assertSame([], $this->network->connections);
    }

    public function test_a_missing_listing_is_not_found(): void
    {
        $this->getJson('/api/v1/skins/nope')->assertNotFound()->assertExactJson(['error' => 'Skin not found.']);
    }

    public function test_keys_the_hub_does_not_read_are_ignored_and_optional_text_may_be_left_out(): void
    {
        $this->serveRelease(json_encode([
            'version' => 1, 'name' => '  Bare  ', 'author' => 42, 'description' => '', 'licence' => ['MIT'],
            'css' => 'skin.css', 'welcome' => ['panel' => 'panels/title/index.html'], 'title' => 'Not this',
        ]));

        $this->submit()->assertCreated()
            ->assertJsonPath('title', 'Bare')
            ->assertJsonPath('description', null)
            ->assertJsonPath('author', null)
            ->assertJsonPath('licence', null);
    }

    /** @return array<string, array{mixed}> */
    public static function badRepos(): array
    {
        return [
            'missing' => [null],
            'not text' => [['someone/skin']],
            'empty' => ['   '],
            'one part' => ['someone'],
            'three parts' => ['someone/skin/releases'],
            'a full address' => ['https://github.com/someone/skin'],
            'a query' => ['someone/skin?x=1'],
            'a dot part' => ['someone/.'],
            'a parent part' => ['../skin'],
            'too long' => ['someone/'.str_repeat('a', 512)],
        ];
    }

    #[DataProvider('badRepos')]
    public function test_a_repo_that_is_not_owner_and_name_is_invalid_without_fetching(mixed $repo): void
    {
        $this->refused($this->submit($repo), 400, 'invalid');
        $this->assertSame([], $this->network->connections);
    }

    public function test_a_body_that_is_not_an_object_is_invalid(): void
    {
        $this->refused($this->sendBody('["someone/skin"]'), 400, 'invalid');
        $this->refused($this->sendBody('not json'), 400, 'invalid');
    }

    /** @return array<string, array{string, int}> */
    public static function longFields(): array
    {
        return ['name' => ['name', 120], 'description' => ['description', 2000], 'author' => ['author', 256], 'licence' => ['licence', 256]];
    }

    #[DataProvider('longFields')]
    public function test_a_text_field_that_is_too_long_is_invalid(string $key, int $max): void
    {
        $this->serveRelease(self::skinJson([$key => str_repeat('é', $max + 1)]));

        $this->refused($this->submit(), 400, 'invalid');
    }

    public function test_a_text_field_at_its_longest_is_accepted(): void
    {
        $this->serveRelease(self::skinJson(['name' => str_repeat('é', 120)]));

        $this->submit()->assertCreated();
    }

    public function test_a_description_at_its_longest_counts_a_line_break_once(): void
    {
        $this->serveRelease(self::skinJson(['description' => str_repeat("a\r\n", 999).'zz']));

        $this->submit()->assertCreated();

        $this->assertSame(str_repeat("a\n", 999).'zz', DB::table('skin')->value('description'));
    }

    public function test_a_repo_with_no_release_or_no_skin_json_is_unreachable(): void
    {
        $this->serve(self::LATEST, 'Not Found', [], 404);

        $this->refused($this->submit(), 422, 'unreachable');
    }

    public function test_a_server_error_or_no_answer_is_unreachable(): void
    {
        $this->refused($this->submit(), 422, 'unreachable');
        $this->serve(self::LATEST, '', [], 503);
        $this->refused($this->submit(), 422, 'unreachable');
    }

    public function test_a_redirect_to_a_private_address_is_refused_without_connecting_to_it(): void
    {
        $this->serve(self::LATEST, '', ['location' => 'https://inside.example/skin.json'], 302);

        $this->refused($this->submit(), 422, 'unreachable');
        $this->assertSame([self::PUBLIC_IP], $this->network->connectedIps());
    }

    public function test_a_redirect_to_plain_http_is_refused(): void
    {
        $this->serve(self::LATEST, '', ['location' => 'http://github.com/skin.json'], 302);

        $this->refused($this->submit(), 422, 'unreachable');
        $this->assertCount(1, $this->network->connections);
    }

    public function test_a_file_over_the_container_ceiling_is_too_large(): void
    {
        $this->serveRelease(self::skinJson(['extra' => str_repeat('a', Container::MAX_CONTAINER_BYTES)]));

        $this->refused($this->submit(), 422, 'too_large');
    }

    /** @return array<string, array{string}> */
    public static function notSkins(): array
    {
        return [
            'not JSON' => ['<html></html>'],
            'a list' => ['[1]'],
            'an empty list' => ['[]'],
            'a string' => ['"skin"'],
            'no version' => ['{"name":"A"}'],
            'another version' => ['{"version":2,"name":"A"}'],
            'a version in quotes' => ['{"version":"1","name":"A"}'],
            'no name' => ['{"version":1}'],
            'a blank name' => ['{"version":1,"name":"  "}'],
            'a name that is not text' => ['{"version":1,"name":7}'],
        ];
    }

    #[DataProvider('notSkins')]
    public function test_a_file_that_is_not_a_skin_is_refused(string $body): void
    {
        $this->serveRelease($body);

        $this->refused($this->submit(), 422, 'not_a_skin');
    }

    public function test_a_repo_another_listing_has_in_any_case_is_a_duplicate_without_fetching(): void
    {
        $this->serveRelease(self::skinJson());
        $first = $this->submit()->assertCreated()->json('id');

        $this->submit('someone/CORE-prime')->assertStatus(409)->assertJsonPath('reason', 'duplicate')
            ->assertJsonPath('skin.id', $first)->assertJsonPath('skin.repo', self::REPO)
            ->assertJsonPath('skin.page_url', 'https://hub.test/skin/'.$first);
        $this->assertCount(3, $this->network->connections);
        $this->assertSame(1, DB::table('skin')->count());
    }

    public function test_a_taken_down_repo_cannot_be_added_again_and_is_not_found(): void
    {
        $this->serveRelease(self::skinJson());
        $id = $this->submit()->assertCreated()->json('id');
        DB::table('skin')->update(['state' => 'removed']);

        $this->submit('someone/core-prime')->assertStatus(409)
            ->assertExactJson(['error' => 'A listing with that repo was taken down, so it cannot be added again.', 'reason' => 'taken_down']);
        $this->getJson('/api/v1/skins/'.$id)->assertNotFound();
        $this->getJson('/api/v1/items?kind=skin')->assertOk()->assertJsonPath('total', 0);
    }
}
