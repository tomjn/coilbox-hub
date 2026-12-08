<?php

namespace Tests\Feature\Skins;

use App\Domain\Links\Network;
use App\Domain\Links\Reply;
use App\Support\HubCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use Tests\Feature\Links\FakeNetwork;
use Tests\Feature\Moderation\ModerationTestCase;

/** A skin's page, its gallery card and the form that adds one (#975). */
class SkinPagesTest extends ModerationTestCase
{
    use RefreshDatabase;

    private const ID = 'dddddddd-0000-4000-8000-000000000001';

    private const FILE = 'https://github.com/Someone/Core-Prime/releases/latest/download/skin.json';

    private FakeNetwork $network;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
        $this->network = new FakeNetwork(['github.com' => ['93.184.216.34']]);
        $this->app->instance(Network::class, $this->network);
    }

    /** @param array<string, mixed> $over */
    private function listing(array $over = []): void
    {
        DB::table('skin')->insert($over + [
            'id' => self::ID, 'source_repo' => 'Someone/Core-Prime', 'source_key' => hash('sha256', 'someone/core-prime'),
            'title' => 'Core Prime', 'description' => 'A dark red command console.', 'author' => 'someone', 'licence' => 'MIT',
            'state' => 'listed', 'created_at' => '2026-12-01 10:00:00.000000', 'updated_at' => '2026-12-01 10:00:00.000000',
        ]);
    }

    private function serveSkinJson(array $over = []): void
    {
        $this->network->replies[self::FILE] = new Reply(200, [], json_encode($over + [
            'version' => 1, 'name' => 'Core Prime', 'description' => 'A dark red command console.', 'author' => 'someone', 'licence' => 'MIT',
        ]));
    }

    public function test_the_page_shows_the_listing_the_repo_and_the_import_link(): void
    {
        $this->listing();
        $share = 'https://hub.test/api/v1/skins/'.self::ID;

        $this->get('/skin/'.self::ID)->assertOk()
            ->assertSee('<title>Core Prime', false)
            ->assertSee('A dark red command console.')
            ->assertSee('>someone</a>', false)
            ->assertSee('MIT')
            ->assertSee('href="https://github.com/Someone/Core-Prime"', false)
            ->assertSee('href="coilbox://import?url='.rawurlencode($share).'"', false)
            ->assertSee('data-share-url="'.$share.'"', false)
            ->assertSee('https://hub.test/skin/'.self::ID.'/opengraph-image', false);
    }

    public function test_the_page_and_card_work_with_only_a_name(): void
    {
        $this->listing(['description' => null, 'author' => null, 'licence' => null]);

        $this->get('/skin/'.self::ID)->assertOk()->assertSee('Not given');
        $this->get('/gallery?kind=skin')->assertOk()->assertSee('Core Prime')->assertDontSee('>by <a', false);
        $this->get('/skin/'.self::ID.'/opengraph-image')->assertOk()->assertHeader('Content-Type', 'image/png');
    }

    public function test_a_missing_or_removed_skin_has_no_page_or_preview_card(): void
    {
        $this->get('/skin/'.self::ID)->assertNotFound();
        $this->listing();
        $this->get('/skin/'.self::ID.'/opengraph-image')->assertOk();

        DB::table('skin')->update(['state' => 'removed']);

        $this->get('/skin/'.self::ID)->assertNotFound();
        $this->get('/skin/'.self::ID.'/opengraph-image')->assertNotFound();
        $this->get('/gallery?kind=skin')->assertOk()->assertDontSee('Core Prime');
    }

    public function test_the_gallery_and_home_page_show_a_skin_card(): void
    {
        $this->listing();

        foreach (['/', '/gallery', '/gallery?kind=skin'] as $page) {
            $this->get($page)->assertOk()->assertSee('href="/skin/'.self::ID.'"', false)->assertSee('Core Prime');
        }
        $this->get('/gallery')->assertSee('href="/gallery?kind=skin"', false)->assertSee('>Skins</a>', false);
        $this->get('/gallery?kind=skin')->assertSee('<title>Skins', false)->assertSee('1 match');
        $this->get('/gallery?kind=widget')->assertDontSee('Core Prime');
    }

    public function test_the_skins_address_goes_to_the_gallerys_skins(): void
    {
        $this->get('/skins')->assertStatus(302)->assertRedirect('/gallery?kind=skin');
    }

    public function test_the_gallery_and_publish_pages_link_to_the_form(): void
    {
        $this->get('/gallery')->assertOk()->assertSee('href="/skins/new"', false);
        $this->get('/publish')->assertOk()->assertSee('href="/skins/new"', false);
    }

    public function test_the_form_needs_sign_in(): void
    {
        $this->get('/skins/new')->assertRedirect('/sign-in?next=%2Fskins%2Fnew');
        $this->post('/skins/new', ['repo' => 'Someone/Core-Prime'])->assertRedirect('/sign-in?next=%2Fskins%2Fnew');
        $this->post('/skins')->assertRedirect('/sign-in?next=%2Fskins%2Fnew');
        $this->assertSame([], $this->network->connections);
    }

    /** @return array<string, array{string}> */
    public static function repoInputs(): array
    {
        return [
            'owner and name' => ['Someone/Core-Prime'],
            'the address' => ['https://github.com/Someone/Core-Prime'],
            'a trailing slash' => ['https://github.com/Someone/Core-Prime/'],
            'a clone address' => ['https://github.com/Someone/Core-Prime.git'],
            'no scheme' => ['github.com/Someone/Core-Prime'],
            'a page in the repo' => [' https://www.github.com/Someone/Core-Prime/releases/tag/v1 '],
        ];
    }

    #[DataProvider('repoInputs')]
    public function test_the_form_shows_what_it_read_then_saves(string $input): void
    {
        $this->serveSkinJson();

        $this->signedIn()->post('/skins/new', ['repo' => $input])->assertRedirect('/skins/new');
        $this->get('/skins/new')->assertOk()
            ->assertSee('Someone/Core-Prime')
            ->assertSee('Core Prime')
            ->assertSee('A dark red command console.')
            ->assertSee('MIT')
            ->assertSee('Add the skin');
        $this->assertSame(0, DB::table('skin')->count());

        $saved = $this->post('/skins');

        $id = DB::table('skin')->value('id');
        $saved->assertRedirect('/skin/'.$id);
        $this->get('/skin/'.$id)->assertOk()->assertSee('Skin added.');
        $this->assertSame('Someone/Core-Prime', DB::table('skin')->value('source_repo'));
        $this->assertCount(1, $this->network->connections);
    }

    public function test_adding_a_listing_clears_its_cache_tag(): void
    {
        $this->serveSkinJson();
        Str::createUuidsUsing(fn () => Uuid::fromString(self::ID));
        $read = fn (string $value) => HubCache::remember('probe', [HubCache::skin(self::ID)], 60, fn () => $value);
        $read('before');

        $this->signedIn()->post('/skins/new', ['repo' => 'Someone/Core-Prime']);
        $this->post('/skins')->assertRedirect('/skin/'.self::ID);
        Str::createUuidsNormally();

        $this->assertSame('after', $read('after'));
    }

    /** @return array<string, array{string}> */
    public static function notRepos(): array
    {
        return [
            'one part' => ['someone'],
            'another site' => ['https://gitlab.com/someone/skin'],
            'only an owner' => ['https://github.com/someone'],
        ];
    }

    #[DataProvider('notRepos')]
    public function test_the_form_refuses_what_is_not_a_repo_without_fetching(string $input): void
    {
        $this->signedIn()->post('/skins/new', ['repo' => $input])->assertRedirect('/skins/new');

        $this->get('/skins/new')->assertOk()
            ->assertSee('Give the skin&#039;s repo as &quot;owner/name&quot; or its address on github.com.', false)
            ->assertSee('value="'.$input.'"', false)
            ->assertSee('aria-invalid="true"', false);
        $this->assertSame([], $this->network->connections);
    }

    public function test_the_form_says_why_github_or_the_file_is_refused(): void
    {
        $this->signedIn()->post('/skins/new', ['repo' => 'Someone/Core-Prime']);
        $this->get('/skins/new')->assertSee('The hub could not read skin.json from GitHub.');

        $this->serveSkinJson(['version' => 2]);
        $this->post('/skins/new', ['repo' => 'Someone/Core-Prime']);
        $this->get('/skins/new')->assertSee('skin.json needs &quot;version&quot;: 1.', false);
        $this->assertSame(0, DB::table('skin')->count());
    }

    public function test_the_form_links_to_the_listing_that_has_the_repo(): void
    {
        $this->listing();

        $this->signedIn()->post('/skins/new', ['repo' => 'someone/core-prime']);

        $this->get('/skins/new')->assertSee('Another listing already has that repo.')
            ->assertSee('href="/skin/'.self::ID.'"', false);
    }

    public function test_a_repo_added_since_the_check_is_refused_on_save(): void
    {
        $this->serveSkinJson();
        $this->signedIn()->post('/skins/new', ['repo' => 'Someone/Core-Prime']);
        $this->listing();

        $this->post('/skins')->assertRedirect('/skins/new');

        $this->get('/skins/new')->assertSee('Another listing already has that repo.')->assertSee('Check the repo');
        $this->assertSame(1, DB::table('skin')->count());
    }

    public function test_saving_without_the_first_step_goes_back_to_it(): void
    {
        $this->signedIn()->post('/skins')->assertRedirect('/skins/new');
        $this->assertSame(0, DB::table('skin')->count());
    }
}
