<?php

namespace Tests\Feature\Widgets;

use App\Domain\Moderation\Orphans;
use App\Domain\Widgets\WidgetEdit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Moderation\ModerationTestCase;
use Tests\Unit\Assets\ImageAndCapsTest;

/** Claiming a widget listing, a moderator's answer, and the owner's edits and image (#713). */
class WidgetOwnershipTest extends ModerationTestCase
{
    private const WIDGET = 'bbbbbbbb-2222-4000-8000-000000000001';

    private const BAR = 'aaaaaaaa-1111-4000-8000-000000000001';

    private const ZK = 'aaaaaaaa-1111-4000-8000-000000000002';

    /** Added the listing, which gives them no ownership. */
    private const ADDER = 'dddddddd-0000-4000-8000-00000000000a';

    /** The widget's real author. */
    private const AUTHOR = 'dddddddd-0000-4000-8000-00000000000b';

    private const STRANGER = 'dddddddd-0000-4000-8000-00000000000c';

    private const SOURCE = 'https://gist.githubusercontent.com/someone/abc/raw/unit_stats.lua';

    /** A 2 by 2 PNG. */
    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAAPoAAAD6AG1e1JrAAAAEklEQVQImWMQqTghUnGCAUIBACJuBVHwJsa1AAAAAElFTkSuQmCC';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.url' => 'https://hub.test',
        ]);
        Storage::fake('staged');
        foreach ([self::BAR => ['byar', 'Beyond All Reason'], self::ZK => ['zk', 'Zero-K']] as $id => [$shortname, $name]) {
            DB::table('game')->insert([
                'id' => $id, 'shortname' => $shortname, 'display_name' => $name, 'links' => '[]', 'conquest_factions' => '[]',
                'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000',
            ]);
        }
        DB::table('widget')->insert([
            'id' => self::WIDGET, 'source_url' => self::SOURCE, 'source_key' => hash('sha256', self::SOURCE),
            'title' => 'Unit stats', 'description' => 'Shows unit stats', 'author' => 'Someone', 'licence' => 'GPL-2.0-or-later',
            'owner_user_id' => null, 'state' => 'listed', 'sha256' => str_repeat('ab', 32), 'size' => 100,
            'fetched_at' => '2026-11-20 08:00:00.000000', 'created_at' => '2026-11-19 10:00:00.000000', 'updated_at' => '2026-11-20 08:00:00.000000',
        ]);
        DB::table('widget_game')->insert(['widget_id' => self::WIDGET, 'game_id' => self::BAR]);
        foreach ([self::ADDER => 'Adder', self::AUTHOR => 'Real Author', self::STRANGER => 'Stranger', self::MODERATOR => 'Moddy'] as $id => $name) {
            DB::table('profile')->insert(['user_id' => $id, 'display_name' => $name, 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000']);
        }
        DB::table('user_capability')->insert(['user_id' => self::MODERATOR, 'capability' => 'can_moderate', 'granted_at' => '2026-10-01 10:00:00.000000']);
    }

    private function png(): string
    {
        return base64_decode(self::PNG_BASE64);
    }

    /** As if a moderator had approved this account's request. */
    private function ownedBy(string $userId): void
    {
        DB::table('widget')->where('id', self::WIDGET)->update(['owner_user_id' => $userId]);
    }

    private function row(): object
    {
        return DB::table('widget')->where('id', self::WIDGET)->first();
    }

    private function ask(string $userId, string $note = 'I wrote it.'): void
    {
        $this->signedInAs($userId)->post('/widget/'.self::WIDGET.'/ownership', ['note' => $note])->assertRedirect('/widget/'.self::WIDGET);
    }

    private function requestId(string $userId): int
    {
        return (int) DB::table('widget_ownership_request')->where('requested_by', $userId)->value('id');
    }

    private function decide(int $id, bool $approve, string $as = self::MODERATOR): void
    {
        $this->signedInAs($as)->post('/moderation/ownership/decide', ['kind' => 'widget', 'request_id' => (string) $id, 'approve' => $approve ? 'true' : 'false'])
            ->assertRedirect('/moderation/ownership');
    }

    public function test_the_page_offers_the_request_to_signed_in_visitors_who_do_not_own_it(): void
    {
        $this->get('/widget/'.self::WIDGET)->assertOk()->assertDontSee('Ask to own this widget')->assertDontSee('Edit listing');
        // Adding a listing gives no ownership, so the adder asks like anyone else.
        $this->signedInAs(self::ADDER)->get('/widget/'.self::WIDGET)->assertOk()->assertSee('Ask to own this widget')->assertDontSee('Edit listing');
        $this->ownedBy(self::AUTHOR);
        $this->signedInAs(self::AUTHOR)->get('/widget/'.self::WIDGET)->assertOk()->assertDontSee('Ask to own this widget')->assertSee('Edit listing');
        $this->signedInAs(self::ADDER)->get('/widget/'.self::WIDGET)->assertOk()->assertSee('Ask to own this widget')->assertDontSee('Edit listing');
    }

    public function test_a_request_is_filed_once(): void
    {
        $this->ask(self::AUTHOR);
        $this->get('/widget/'.self::WIDGET)->assertSee('Request sent. A moderator will look at it.');
        $request = DB::table('widget_ownership_request')->first();
        $this->assertSame([self::WIDGET, self::AUTHOR, 'Real Author', 'I wrote it.', 'open'], [$request->widget_id, $request->requested_by, $request->requested_by_name, $request->note, $request->state]);

        $this->ask(self::AUTHOR);
        $this->get('/widget/'.self::WIDGET)->assertSee('You have already asked for this widget.')->assertDontSee('Send the request');
        $this->assertSame(1, DB::table('widget_ownership_request')->count());
    }

    public function test_the_owner_cannot_ask_and_signed_out_visitors_are_sent_to_sign_in(): void
    {
        $this->ownedBy(self::AUTHOR);
        $this->ask(self::AUTHOR);
        $this->assertSame(0, DB::table('widget_ownership_request')->count());
        $this->flushSession()->post('/widget/'.self::WIDGET.'/ownership', ['note' => 'x'])->assertRedirect('/sign-in?next='.rawurlencode('/widget/'.self::WIDGET));
    }

    public function test_the_queue_lists_the_request_and_approving_moves_ownership(): void
    {
        $this->ask(self::AUTHOR);
        $this->signedInAs(self::MODERATOR)->get('/moderation/ownership')->assertOk()->assertSee('Widget: Unit stats')->assertSee('Real Author')->assertSee('/moderation/ownership/decide', false);

        $this->decide($this->requestId(self::AUTHOR), true);

        $this->assertSame(self::AUTHOR, $this->row()->owner_user_id);
        $request = DB::table('widget_ownership_request')->first();
        $this->assertSame(['approved', self::MODERATOR], [$request->state, $request->decided_by]);
        $this->signedInAs(self::MODERATOR)->get('/moderation/ownership')->assertDontSee('Widget: Unit stats');
        $this->signedInAs(self::AUTHOR)->get('/widget/'.self::WIDGET.'/edit')->assertOk();
        $this->signedInAs(self::ADDER)->get('/widget/'.self::WIDGET.'/edit')->assertForbidden();
    }

    public function test_declining_a_second_request_leaves_the_owner_unchanged(): void
    {
        $this->ask(self::AUTHOR);
        $this->decide($this->requestId(self::AUTHOR), true);
        $this->ask(self::STRANGER);

        $this->decide($this->requestId(self::STRANGER), false);

        $this->assertSame(self::AUTHOR, $this->row()->owner_user_id);
        $this->assertSame('declined', DB::table('widget_ownership_request')->where('requested_by', self::STRANGER)->value('state'));
        // A decided request cannot be decided again.
        $this->decide($this->requestId(self::STRANGER), true);
        $this->assertSame(self::AUTHOR, $this->row()->owner_user_id);
    }

    public function test_a_removed_widget_cannot_be_asked_for(): void
    {
        DB::table('widget')->where('id', self::WIDGET)->update(['state' => 'removed']);

        $this->signedInAs(self::AUTHOR)->post('/widget/'.self::WIDGET.'/ownership', ['note' => 'I wrote it.'])->assertSessionHas('widgetOwnership', 'notSent');

        $this->assertSame(0, DB::table('widget_ownership_request')->count());
    }

    public function test_only_approving_marks_the_widget_updated_and_somebody_declined_can_ask_again(): void
    {
        $before = $this->row();
        $this->ask(self::AUTHOR);
        $this->decide($this->requestId(self::AUTHOR), false);
        $this->assertEquals($before, $this->row());

        $this->ask(self::AUTHOR);
        $this->assertSame(['declined', 'open'], DB::table('widget_ownership_request')->orderBy('id')->pluck('state')->all());

        $this->decide((int) DB::table('widget_ownership_request')->max('id'), true);
        $this->assertSame(self::AUTHOR, $this->row()->owner_user_id);
        $this->assertGreaterThan($before->updated_at, $this->row()->updated_at);
    }

    public function test_a_non_owner_is_refused_an_edit(): void
    {
        $this->ownedBy(self::AUTHOR);
        $this->signedInAs(self::ADDER)->get('/widget/'.self::WIDGET.'/edit')->assertForbidden();
        $this->signedInAs(self::ADDER)->post('/widget/'.self::WIDGET.'/edit', ['title' => 'Mine now', 'author' => 'Me', 'games' => ['zk']])->assertForbidden();
        $this->signedInAs(self::STRANGER)->get('/widget/'.self::WIDGET.'/edit')->assertForbidden();
        $this->signedInAs(self::STRANGER)->post('/widget/'.self::WIDGET.'/edit', ['title' => 'Mine now', 'author' => 'Me', 'games' => ['zk']])->assertForbidden();
        $this->signedInAs(self::STRANGER)->post('/widget/'.self::WIDGET.'/image', ['image' => UploadedFile::fake()->createWithContent('a.png', $this->png())])->assertForbidden();
        $this->signedInAs(self::STRANGER)->post('/widget/'.self::WIDGET.'/image/remove')->assertForbidden();
        $this->flushSession()->get('/widget/'.self::WIDGET.'/edit')->assertRedirect('/sign-in?next='.rawurlencode('/widget/'.self::WIDGET.'/edit'));

        $row = $this->row();
        $this->assertSame(['Unit stats', 'Someone', null], [$row->title, $row->author, $row->image_path]);
    }

    public function test_an_owner_edit_saves_the_details_and_games_and_never_the_source_address(): void
    {
        $this->ownedBy(self::AUTHOR);
        $this->signedInAs(self::AUTHOR)->post('/widget/'.self::WIDGET.'/edit', [
            'title' => ' Unit stats 2 ', 'description' => '', 'author' => 'Real Author', 'games' => ['zk', 'byar'],
            'source_url' => 'https://evil.example/other.lua', 'source_key' => str_repeat('0', 64), 'licence' => 'None', 'owner_user_id' => self::STRANGER,
        ])->assertRedirect('/widget/'.self::WIDGET.'/edit');

        $row = $this->row();
        $this->assertSame(['Unit stats 2', null, 'Real Author'], [$row->title, $row->description, $row->author]);
        $this->assertSame([self::SOURCE, hash('sha256', self::SOURCE), 'GPL-2.0-or-later', self::AUTHOR], [$row->source_url, $row->source_key, $row->licence, $row->owner_user_id]);
        $this->assertEqualsCanonicalizing([self::BAR, self::ZK], DB::table('widget_game')->where('widget_id', self::WIDGET)->pluck('game_id')->all());
        $this->signedInAs(self::AUTHOR)->get('/widget/'.self::WIDGET.'/edit')->assertSee('Listing saved.');
    }

    public function test_an_edit_needs_a_title_and_known_games(): void
    {
        $this->ownedBy(self::AUTHOR);
        $this->signedInAs(self::AUTHOR)->post('/widget/'.self::WIDGET.'/edit', ['title' => '', 'author' => 'X', 'games' => ['byar']]);
        $this->signedInAs(self::AUTHOR)->get('/widget/'.self::WIDGET.'/edit')->assertSee('Give the widget&#039;s title.', false);
        $this->signedInAs(self::AUTHOR)->post('/widget/'.self::WIDGET.'/edit', ['title' => 'T', 'author' => 'X', 'games' => ['nope']]);

        $this->assertSame('Unit stats', $this->row()->title);
        $this->assertSame([self::BAR], DB::table('widget_game')->where('widget_id', self::WIDGET)->pluck('game_id')->all());
    }

    public function test_an_edit_with_no_games_says_the_widget_is_for_no_particular_game(): void
    {
        $this->ownedBy(self::AUTHOR);
        $this->signedInAs(self::AUTHOR)->get('/widget/'.self::WIDGET.'/edit')
            ->assertSee('Does this widget need a specific game?')
            ->assertSee('<details open', false);
        $this->signedInAs(self::AUTHOR)->post('/widget/'.self::WIDGET.'/edit', ['title' => 'T', 'author' => 'X'])
            ->assertRedirect('/widget/'.self::WIDGET.'/edit');

        $this->assertSame(0, DB::table('widget_game')->where('widget_id', self::WIDGET)->count());
        $this->signedInAs(self::AUTHOR)->get('/widget/'.self::WIDGET.'/edit')->assertSee('Listing saved.')->assertDontSee('<details open', false);
        $this->signedInAs(self::AUTHOR)->get('/widget/'.self::WIDGET)->assertDontSee('Made for');
    }

    public function test_an_edit_keeps_the_link_to_a_hidden_game(): void
    {
        $this->ownedBy(self::AUTHOR);
        DB::table('game')->where('id', self::BAR)->update(['hidden_at' => '2026-11-21 10:00:00.000000']);
        foreach ([self::AUTHOR, self::MODERATOR] as $editor) {
            // The form does not offer a hidden game, so it posts none.
            $this->signedInAs($editor)->get('/widget/'.self::WIDGET.'/edit')->assertDontSee('value="byar"', false);
            $this->signedInAs($editor)->post('/widget/'.self::WIDGET.'/edit', ['title' => 'T', 'author' => 'X'])
                ->assertRedirect('/widget/'.self::WIDGET.'/edit');

            $this->assertSame([self::BAR], DB::table('widget_game')->where('widget_id', self::WIDGET)->pluck('game_id')->all());
        }

        // A game the form does offer is still added and removed beside it.
        $this->signedInAs(self::AUTHOR)->post('/widget/'.self::WIDGET.'/edit', ['title' => 'T', 'author' => 'X', 'games' => ['zk']]);
        $this->assertEqualsCanonicalizing([self::BAR, self::ZK], DB::table('widget_game')->where('widget_id', self::WIDGET)->pluck('game_id')->all());
        $this->signedInAs(self::AUTHOR)->post('/widget/'.self::WIDGET.'/edit', ['title' => 'T', 'author' => 'X']);
        $this->assertSame([self::BAR], DB::table('widget_game')->where('widget_id', self::WIDGET)->pluck('game_id')->all());
    }

    public function test_a_moderator_can_edit_any_listing(): void
    {
        $this->signedInAs(self::MODERATOR)->get('/widget/'.self::WIDGET)->assertSee('Edit listing');
        $this->signedInAs(self::MODERATOR)->post('/widget/'.self::WIDGET.'/edit', ['title' => 'Tidied', 'author' => 'Someone', 'games' => ['byar']])
            ->assertRedirect('/widget/'.self::WIDGET.'/edit');

        $this->assertSame(['Tidied', null, self::SOURCE], [$this->row()->title, $this->row()->owner_user_id, $this->row()->source_url]);
    }

    public function test_an_owner_adds_an_image_that_the_page_and_gallery_card_show(): void
    {
        $this->ownedBy(self::AUTHOR);
        $this->signedInAs(self::AUTHOR)->post('/widget/'.self::WIDGET.'/image', ['image' => UploadedFile::fake()->createWithContent('a.png', $this->png())])
            ->assertRedirect('/widget/'.self::WIDGET.'/edit');

        $row = $this->row();
        $url = '/assets/widgets/'.self::WIDGET.'/'.hash('sha256', $this->png());
        $this->assertSame(['widgets/'.self::WIDGET.'/image.png', hash('sha256', $this->png()), 'bucket'], [$row->image_path, $row->image_hash, $row->image_staged_tier]);
        $this->get('/widget/'.self::WIDGET)->assertOk()->assertSee($url, false);
        $this->get('/gallery?kind=widget')->assertOk()->assertSee($url, false);
        $served = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame($this->png(), $served->getContent());
        $this->get('/assets/widgets/'.self::WIDGET.'/'.str_repeat('0', 64))->assertNotFound();
        // The daily sweep leaves a widget's image alone.
        $this->assertSame([], Orphans::unclaimed());
    }

    public function test_replacing_the_image_with_another_type_removes_the_old_file(): void
    {
        $this->ownedBy(self::AUTHOR);
        $this->signedInAs(self::AUTHOR)->post('/widget/'.self::WIDGET.'/image', ['image' => UploadedFile::fake()->createWithContent('a.png', $this->png())]);
        $webp = ImageAndCapsTest::webp(64, 64, true);
        $this->signedInAs(self::AUTHOR)->post('/widget/'.self::WIDGET.'/image', ['image' => UploadedFile::fake()->createWithContent('a.webp', $webp)]);

        $this->assertSame('widgets/'.self::WIDGET.'/image.webp', $this->row()->image_path);
        Storage::disk('staged')->assertMissing('widgets/'.self::WIDGET.'/image.png');
        $this->assertSame(['widgets/'.self::WIDGET.'/image.webp'], DB::table('staged_object')->pluck('path')->all());
    }

    public function test_an_image_whose_path_is_being_deleted_is_refused_and_the_old_one_stays(): void
    {
        $this->ownedBy(self::AUTHOR);
        $upload = fn (string $name, string $bytes) => $this->signedInAs(self::AUTHOR)
            ->post('/widget/'.self::WIDGET.'/image', ['image' => UploadedFile::fake()->createWithContent($name, $bytes)]);
        $upload('a.png', $this->png());
        $before = $this->row();
        $webp = 'widgets/'.self::WIDGET.'/image.webp';
        DB::table('staged_object_deletion')->insert(['path' => $webp, 'reserved_at' => '2026-11-20 10:00:00.000000']);

        $upload('a.webp', ImageAndCapsTest::webp(64, 64, true));

        $this->get('/widget/'.self::WIDGET.'/edit')->assertSee(WidgetEdit::MESSAGES['imageNotSaved']);
        $this->assertEquals($before, $this->row());
        Storage::disk('staged')->assertExists('widgets/'.self::WIDGET.'/image.png');

        DB::table('staged_object_deletion')->delete();
        $upload('a.webp', ImageAndCapsTest::webp(64, 64, true));

        $this->assertSame($webp, $this->row()->image_path);
        Storage::disk('staged')->assertMissing('widgets/'.self::WIDGET.'/image.png');
    }

    public function test_a_file_that_is_not_png_or_webp_is_refused(): void
    {
        $this->ownedBy(self::AUTHOR);
        $this->signedInAs(self::AUTHOR)->post('/widget/'.self::WIDGET.'/image', ['image' => UploadedFile::fake()->createWithContent('a.png', 'not a picture')]);

        $this->signedInAs(self::AUTHOR)->get('/widget/'.self::WIDGET.'/edit')->assertSee('This file is not a PNG or WebP picture.');
        $this->assertNull($this->row()->image_path);
    }

    public function test_the_owner_removes_the_image(): void
    {
        $this->ownedBy(self::AUTHOR);
        $this->signedInAs(self::AUTHOR)->post('/widget/'.self::WIDGET.'/image', ['image' => UploadedFile::fake()->createWithContent('a.png', $this->png())]);
        $this->signedInAs(self::AUTHOR)->post('/widget/'.self::WIDGET.'/image/remove')->assertRedirect('/widget/'.self::WIDGET.'/edit');

        $this->assertNull($this->row()->image_path);
        $this->assertSame(0, DB::table('staged_object')->count());
        $this->get('/assets/widgets/'.self::WIDGET.'/'.hash('sha256', $this->png()))->assertNotFound();
    }
}
