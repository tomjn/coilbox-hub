<?php

namespace Tests\Feature;

use App\Domain\Container\Container;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGalleryRows;
use Tests\TestCase;

/** `/publish`, `/item/<id>/edit` and withdrawing, against the database. */
class PublishTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGalleryRows;

    private const ID = '11111111-1111-4111-8111-111111111111';

    private const USER = 'aaaaaaaa-0000-4000-8000-00000000000a';

    private const OTHER = 'bbbbbbbb-0000-4000-8000-00000000000b';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
        $this->withoutMiddleware(ValidateCsrfToken::class);
    }

    private function signedIn(): static
    {
        DB::table('profile')->insertOrIgnore(['user_id' => self::USER, 'display_name' => 'Tom', 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000']);

        return $this->signedInAs(self::USER)->withSession([
            'nav' => ['id' => self::USER, 'name' => 'Tom', 'moderation' => 'none'],
        ]);
    }

    private function presetCode(): string
    {
        return Container::encodeCode('preset', Container::SUPPORTED_KIND_VERSIONS['preset'], (object) [
            'gameName' => 'Beyond All Reason',
            'mapName' => 'Comet Catcher Remake',
            'startPosType' => 2,
            'modOptionValues' => new \stdClass,
            'participants' => [],
        ]);
    }

    /** Adds the item the edit tests change. @param array<string, mixed> $over */
    private function editable(array $over = []): void
    {
        $this->galleryItem($over + ['id' => self::ID, 'title' => 'Old', 'description' => 'Words', 'tags' => ['eco', '8v8'], 'author_id' => self::USER]);
    }

    public function test_a_signed_out_visitor_sees_the_sign_in_panel(): void
    {
        config(['services.discord' => ['client_id' => 'discord-id', 'client_secret' => 'discord-secret']]);

        $this->get('/publish')
            ->assertOk()
            ->assertSee('Sign in to publish')
            ->assertSee('Sign in with Discord')
            ->assertSee('<input type="hidden" name="next" value="/publish">', false)
            ->assertDontSee('name="code"', false);
    }

    public function test_a_signed_in_visitor_sees_the_form_and_their_name(): void
    {
        $this->signedIn()->get('/publish')
            ->assertOk()
            ->assertSee('Publishing as')
            ->assertSee('Tom')
            ->assertSee('name="code"', false)
            ->assertDontSee('Sign in with Discord');
    }

    public function test_a_bad_code_comes_back_with_what_was_typed(): void
    {
        $this->signedIn()->post('/publish', ['code' => 'nonsense', 'title' => 'Mine', 'description' => 'A long description', 'tags' => 'eco'])
            ->assertRedirect('/publish')
            ->assertSessionHas('publish.values.description', 'A long description');
        $this->assertStringContainsString('not something Coilbox made', session('publish.problems.code'));

        $this->get('/publish')
            ->assertSee('<title>Error: Publish', false)
            ->assertSee('There is a problem')
            ->assertSee('href="#code"', false)
            ->assertSee('id="code-error"', false)
            ->assertSee('aria-describedby="code-hint code-error"', false)
            ->assertSee('A long description');
    }

    public function test_a_bad_code_and_no_title_are_both_reported(): void
    {
        $this->signedIn()->post('/publish', ['code' => '', 'title' => ' '])
            ->assertRedirect('/publish')
            ->assertSessionHas('publish.problems', [
                'code' => 'Paste a share link or code first.',
                'title' => 'Give it a title so people know what it is.',
            ]);

        $this->get('/publish')
            ->assertSee('href="#title"', false)
            ->assertSee('id="title-error"', false)
            ->assertSee('aria-describedby="title-error"', false)
            ->assertSee('aria-invalid="true"', false);
    }

    public function test_a_list_sent_as_the_code_is_refused_like_an_empty_box(): void
    {
        $this->signedIn()->post('/publish', ['code' => ['x'], 'title' => ['y'], 'description' => ['z'], 'tags' => ['a']])
            ->assertRedirect('/publish')
            ->assertSessionHas('publish.problems', [
                'code' => 'Paste a share link or code first.',
                'title' => 'Give it a title so people know what it is.',
            ]);
    }

    public function test_publishing_inserts_as_the_user_and_shows_the_share_link(): void
    {
        $this->signedIn()->post('/publish', ['code' => $this->presetCode(), 'title' => 'Mine', 'tags' => ' Eco, ,8V8 '])
            ->assertRedirect('/publish')
            ->assertSessionHas('publish.published.kind', 'Preset');

        $id = session('publish.published.id');
        $this->assertSame('https://hub.test/i/'.$id, session('publish.published.shareUrl'));
        $row = DB::table('item')->where('id', $id)->first();
        $this->assertSame(self::USER, $row->author_id);
        $this->assertSame(['eco', '8v8'], json_decode($row->tags, true));

        $this->get('/publish')
            ->assertSee('<title>Published: Mine', false)
            ->assertSee('Preset published')
            ->assertSee('value="https://hub.test/i/'.$id.'"', false)
            ->assertSee('href="/item/'.$id.'/edit"', false)
            ->assertSee('Publish something else')
            ->assertSee('Copy link');
    }

    public function test_the_edit_page_sends_a_signed_out_visitor_to_sign_in_and_back(): void
    {
        $this->get('/item/'.self::ID.'/edit')->assertRedirect('/sign-in?next='.rawurlencode('/item/'.self::ID.'/edit'));
    }

    public function test_the_edit_page_is_not_found_for_somebody_elses_item(): void
    {
        $this->editable(['author_id' => self::OTHER]);

        $this->signedIn()->get('/item/'.self::ID.'/edit')->assertNotFound();
    }

    public function test_the_edit_page_shows_the_words_and_a_withdraw_button(): void
    {
        $this->editable();

        $this->signedIn()->get('/item/'.self::ID.'/edit')
            ->assertOk()
            ->assertSee('value="Old"', false)
            ->assertSee('value="eco, 8v8"', false)
            ->assertSee('Withdraw it')
            ->assertSee('<input type="hidden" name="withdrawn" value="true">', false);
    }

    public function test_the_edit_title_is_escaped_once(): void
    {
        $this->editable(['title' => "Tom's & co"]);

        $this->signedIn()->get('/item/'.self::ID.'/edit')
            ->assertOk()
            ->assertSee('Edit Tom&#039;s &amp; co</h1>', false);
    }

    public function test_saving_signed_out_sends_the_author_to_sign_in_and_back(): void
    {
        $this->post('/item/'.self::ID.'/edit', ['title' => 'New'])
            ->assertRedirect('/sign-in?next='.rawurlencode('/item/'.self::ID.'/edit'));
    }

    public function test_a_title_of_only_non_breaking_spaces_is_reported_with_a_bad_code(): void
    {
        $this->signedIn()->post('/publish', ['code' => 'nonsense', 'title' => "\u{00A0}\u{FEFF}"])
            ->assertSessionHas('publish.problems.title', 'Give it a title so people know what it is.');
    }

    public function test_a_form_problem_shows_to_a_visitor_who_is_now_signed_out(): void
    {
        $this->withSession(['publish' => ['problems' => ['form' => 'Sign in before publishing.']]])
            ->get('/publish')
            ->assertSee('There is a problem')
            ->assertSee('Sign in before publishing.')
            ->assertSee('Sign in to publish');
    }

    public function test_a_withdrawn_item_offers_to_put_it_back(): void
    {
        $this->editable(['deleted_at' => '2026-11-01 00:00:00.000000']);

        $this->signedIn()->get('/item/'.self::ID.'/edit')
            ->assertOk()
            ->assertSee('Put it back')
            ->assertSee('href="/item/'.self::ID.'/withdrawn"', false);
    }

    public function test_saving_without_a_title_is_refused_before_any_write(): void
    {
        $this->editable();

        $this->signedIn()->post('/item/'.self::ID.'/edit', ['title' => '  '])
            ->assertRedirect('/item/'.self::ID.'/edit')
            ->assertSessionHas('edit.problems', ['title' => 'Give it a title so people know what it is.']);
        $this->assertSame('Old', DB::table('item')->where('id', self::ID)->value('title'));
    }

    public function test_a_refused_save_keeps_what_was_typed(): void
    {
        $this->editable();

        $this->signedIn()->withSession(['edit' => [
            'problems' => ['title' => 'Give it a title so people know what it is.'],
            'values' => ['title' => '', 'description' => 'New words', 'tags' => 'new, tags'],
        ]])->get('/item/'.self::ID.'/edit')
            ->assertOk()
            ->assertSee('<title>Error: ', false)
            ->assertSee('There is a problem')
            ->assertSee('id="title-error"', false)
            ->assertSee('New words')
            ->assertSee('value="new, tags"', false)
            ->assertDontSee('value="Old"', false);
    }

    public function test_saving_updates_the_words_and_goes_to_the_item(): void
    {
        $this->editable();

        $this->signedIn()->post('/item/'.self::ID.'/edit', ['title' => ' New ', 'description' => ' More ', 'tags' => 'A,b,,c,d,e,f,g,h,i'])
            ->assertRedirect('/item/'.self::ID);

        $row = DB::table('item')->where('id', self::ID)->first();
        $this->assertSame('New', $row->title);
        $this->assertSame('More', $row->description);
        $this->assertSame(['a', 'b', 'c', 'd', 'e', 'f', 'g', 'h'], json_decode($row->tags, true));
    }

    public function test_a_save_that_matches_no_item_says_it_was_not_saved(): void
    {
        $this->signedIn()->post('/item/'.self::ID.'/edit', ['title' => 'New', 'description' => 'Kept'])
            ->assertRedirect('/item/'.self::ID.'/edit')
            ->assertSessionHas('edit.problems', ['form' => 'Your changes could not be saved. Try again.'])
            ->assertSessionMissing('itemSaved');
    }

    public function test_withdrawing_sets_deleted_at_and_goes_to_the_withdrawn_page(): void
    {
        $this->editable();

        $this->signedIn()->post('/item/'.self::ID.'/withdraw', ['withdrawn' => 'true'])
            ->assertRedirect('/item/'.self::ID.'/withdrawn');

        $this->assertNotNull(DB::table('item')->where('id', self::ID)->value('deleted_at'));
    }

    public function test_putting_it_back_clears_deleted_at(): void
    {
        $this->editable(['deleted_at' => '2026-11-01 00:00:00.000000']);

        $this->signedIn()->post('/item/'.self::ID.'/withdraw', ['withdrawn' => 'false'])
            ->assertRedirect('/item/'.self::ID);

        $this->assertNull(DB::table('item')->where('id', self::ID)->value('deleted_at'));
    }

    public function test_saving_cleans_tags_as_publishing_does(): void
    {
        $this->editable();

        $this->signedIn()->post('/item/'.self::ID.'/edit', ['title' => 'New', 'tags' => "\u{00A0}Eco\u{00A0}, \u{3000}8v8,\u{FEFF}"])
            ->assertRedirect('/item/'.self::ID);

        $this->assertSame(['eco', '8v8'], json_decode(DB::table('item')->where('id', self::ID)->value('tags'), true));
    }
}
