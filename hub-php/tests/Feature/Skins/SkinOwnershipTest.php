<?php

namespace Tests\Feature\Skins;

use App\Domain\Moderation\Orphans;
use App\Domain\Skins\SkinEdit;
use App\Support\HubCache;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Moderation\ModerationTestCase;
use Tests\Unit\Assets\ImageAndCapsTest;

/** Claiming a skin listing, a moderator's answer, and the owner's picture (#977). */
class SkinOwnershipTest extends ModerationTestCase
{
    private const SKIN = 'dddddddd-0000-4000-8000-000000000001';

    private const AUTHOR = 'dddddddd-0000-4000-8000-00000000000b';

    private const STRANGER = 'dddddddd-0000-4000-8000-00000000000c';

    /** A 2 by 2 PNG. */
    private const PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAAPoAAAD6AG1e1JrAAAAEklEQVQImWMQqTghUnGCAUIBACJuBVHwJsa1AAAAAElFTkSuQmCC';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
        Storage::fake('staged');
        DB::table('skin')->insert([
            'id' => self::SKIN, 'source_repo' => 'Someone/Core-Prime', 'source_key' => hash('sha256', 'someone/core-prime'),
            'title' => 'Core Prime', 'description' => 'A dark red command console.', 'author' => 'someone', 'licence' => 'MIT',
            'state' => 'listed', 'created_at' => '2026-12-01 10:00:00.000000', 'updated_at' => '2026-12-01 10:00:00.000000',
        ]);
        foreach ([self::AUTHOR => 'Real Author', self::STRANGER => 'Stranger', self::MODERATOR => 'Moddy'] as $id => $name) {
            DB::table('profile')->insert(['user_id' => $id, 'display_name' => $name, 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000']);
        }
        DB::table('user_capability')->insert(['user_id' => self::MODERATOR, 'capability' => 'can_moderate', 'granted_at' => '2026-10-01 10:00:00.000000']);
    }

    private function png(): string
    {
        return base64_decode(self::PNG_BASE64);
    }

    private function row(): object
    {
        return DB::table('skin')->where('id', self::SKIN)->first();
    }

    /** As if a moderator had approved this account's request. */
    private function ownedBy(string $userId): void
    {
        DB::table('skin')->update(['owner_user_id' => $userId]);
    }

    private function ask(string $userId): void
    {
        $this->signedInAs($userId)->post('/skin/'.self::SKIN.'/ownership', ['note' => 'I made it.'])->assertRedirect('/skin/'.self::SKIN);
    }

    private function decide(string $asker, bool $approve, string $as = self::MODERATOR): void
    {
        $id = (string) DB::table('skin_ownership_request')->where('requested_by', $asker)->value('id');
        $this->signedInAs($as)->post('/moderation/ownership/decide', ['kind' => 'skin', 'request_id' => $id, 'approve' => $approve ? 'true' : 'false'])
            ->assertRedirect('/moderation/ownership');
    }

    private function upload(string $userId, string $bytes, string $name = 'a.png'): void
    {
        $this->signedInAs($userId)->post('/skin/'.self::SKIN.'/image', ['image' => UploadedFile::fake()->createWithContent($name, $bytes)])
            ->assertRedirect('/skin/'.self::SKIN.'/edit');
    }

    public function test_the_page_offers_the_request_to_signed_in_visitors_who_do_not_own_it(): void
    {
        $this->get('/skin/'.self::SKIN)->assertOk()->assertDontSee('Ask to own this skin')->assertDontSee('Edit listing');
        $this->signedInAs(self::STRANGER)->get('/skin/'.self::SKIN)->assertSee('Ask to own this skin')->assertDontSee('Edit listing');
        $this->ownedBy(self::AUTHOR);
        $this->signedInAs(self::AUTHOR)->get('/skin/'.self::SKIN)->assertDontSee('Ask to own this skin')->assertSee('Edit listing');
        $this->flushSession()->post('/skin/'.self::SKIN.'/ownership')->assertRedirect('/sign-in?next='.rawurlencode('/skin/'.self::SKIN));
        $this->assertSame(0, DB::table('skin_ownership_request')->count());
    }

    public function test_a_second_open_request_from_the_same_person_is_not_filed(): void
    {
        $this->ask(self::AUTHOR);
        $this->get('/skin/'.self::SKIN)->assertSee('Request sent. A moderator will look at it.');
        $request = DB::table('skin_ownership_request')->first();
        $this->assertSame([self::SKIN, self::AUTHOR, 'Real Author', 'I made it.', 'open'], [$request->skin_id, $request->requested_by, $request->requested_by_name, $request->note, $request->state]);

        $this->ask(self::AUTHOR);

        $this->get('/skin/'.self::SKIN)->assertSee('You have already asked for this skin.')->assertDontSee('Send the request');
        $this->assertSame(1, DB::table('skin_ownership_request')->count());
    }

    public function test_approving_a_request_makes_the_asker_the_owner(): void
    {
        $this->ask(self::AUTHOR);
        $this->signedInAs(self::MODERATOR)->get('/moderation/ownership')->assertOk()->assertSee('Skin: Core Prime')->assertSee('Real Author');
        $read = fn (string $value) => HubCache::remember('probe', [HubCache::skin(self::SKIN)], 60, fn () => $value);
        $read('before');

        $this->decide(self::AUTHOR, true);

        $this->assertSame(self::AUTHOR, $this->row()->owner_user_id);
        $this->assertSame('after', $read('after'));
        $this->assertSame('approved', DB::table('skin_ownership_request')->value('state'));
        $this->signedInAs(self::AUTHOR)->get('/skin/'.self::SKIN.'/edit')->assertOk();
    }

    public function test_refusing_a_request_leaves_the_owner_unchanged(): void
    {
        $this->ownedBy(self::AUTHOR);
        $this->ask(self::STRANGER);

        $this->decide(self::STRANGER, false);

        $this->assertSame(self::AUTHOR, $this->row()->owner_user_id);
        $this->assertSame('declined', DB::table('skin_ownership_request')->value('state'));
        $this->decide(self::STRANGER, true);
        $this->assertSame(self::AUTHOR, $this->row()->owner_user_id);
    }

    public function test_a_removed_skin_and_a_skin_you_own_cannot_be_asked_for(): void
    {
        $ask = fn () => $this->signedInAs(self::AUTHOR)->post('/skin/'.self::SKIN.'/ownership', ['note' => 'I made it.']);
        $this->ownedBy(self::AUTHOR);
        $ask()->assertSessionHas('skinOwnership', 'owner');
        DB::table('skin')->update(['state' => 'removed']);
        $ask()->assertSessionHas('skinOwnership', 'notSent');

        $this->assertSame(0, DB::table('skin_ownership_request')->count());
    }

    public function test_only_approving_marks_the_skin_updated_and_somebody_declined_can_ask_again(): void
    {
        $before = $this->row();
        $this->ask(self::AUTHOR);
        $this->decide(self::AUTHOR, false);
        $this->assertEquals($before, $this->row());

        $this->ask(self::AUTHOR);
        $this->assertSame(['declined', 'open'], DB::table('skin_ownership_request')->orderBy('id')->pluck('state')->all());

        DB::table('skin_ownership_request')->where('state', 'declined')->delete();
        $this->decide(self::AUTHOR, true);
        $this->assertSame(self::AUTHOR, $this->row()->owner_user_id);
        $this->assertGreaterThan($before->updated_at, $this->row()->updated_at);
    }

    public function test_the_owners_picture_shows_on_the_page_card_and_api(): void
    {
        $this->ownedBy(self::AUTHOR);
        // Drawn once before the upload, so the cached card has to be cleared.
        $plain = $this->get('/skin/'.self::SKIN.'/opengraph-image')->assertOk()->getContent();

        $this->upload(self::AUTHOR, $this->png());

        $row = $this->row();
        $url = '/assets/skins/'.self::SKIN.'/'.hash('sha256', $this->png());
        $this->assertSame(['skins/'.self::SKIN.'/image.png', hash('sha256', $this->png()), 'bucket'], [$row->image_path, $row->image_hash, $row->image_staged_tier]);
        $this->get('/skin/'.self::SKIN)->assertSee('src="'.$url.'"', false);
        $this->get('/gallery?kind=skin')->assertSee('src="'.$url.'"', false);
        $this->getJson('/api/v1/skins/'.self::SKIN)->assertJsonPath('image_url', 'https://hub.test'.$url);
        $this->getJson('/api/v1/items?kind=skin')->assertJsonPath('items.0.image_url', 'https://hub.test'.$url);
        $served = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertSame($this->png(), $served->getContent());
        $this->get('/assets/skins/'.self::SKIN.'/'.str_repeat('0', 64))->assertNotFound();
        $this->assertNotSame($plain, $this->get('/skin/'.self::SKIN.'/opengraph-image')->getContent());
        // The daily sweep leaves a skin's picture alone.
        $this->assertSame([], Orphans::unclaimed());
    }

    public function test_replacing_then_removing_the_picture_leaves_no_file(): void
    {
        $this->ownedBy(self::AUTHOR);
        $this->upload(self::AUTHOR, $this->png());
        $this->upload(self::AUTHOR, ImageAndCapsTest::webp(64, 64, true), 'a.webp');
        $this->assertSame(['skins/'.self::SKIN.'/image.webp'], DB::table('staged_object')->pluck('path')->all());
        Storage::disk('staged')->assertMissing('skins/'.self::SKIN.'/image.png');

        $this->post('/skin/'.self::SKIN.'/image/remove')->assertRedirect('/skin/'.self::SKIN.'/edit');

        $this->assertNull($this->row()->image_path);
        $this->assertSame(0, DB::table('staged_object')->count());
        $this->get('/skin/'.self::SKIN)->assertDontSee('/assets/skins/', false);
    }

    public function test_a_picture_whose_path_is_being_deleted_is_refused_and_the_old_one_stays(): void
    {
        $this->ownedBy(self::AUTHOR);
        $this->upload(self::AUTHOR, $this->png());
        $before = $this->row();
        $webp = 'skins/'.self::SKIN.'/image.webp';
        DB::table('staged_object_deletion')->insert(['path' => $webp, 'reserved_at' => '2026-11-20 10:00:00.000000']);

        $this->upload(self::AUTHOR, ImageAndCapsTest::webp(64, 64, true), 'a.webp');

        $this->get('/skin/'.self::SKIN.'/edit')->assertSee(SkinEdit::MESSAGES['imageNotSaved']);
        $this->assertEquals($before, $this->row());
        Storage::disk('staged')->assertExists('skins/'.self::SKIN.'/image.png');

        DB::table('staged_object_deletion')->delete();
        $this->upload(self::AUTHOR, ImageAndCapsTest::webp(64, 64, true), 'a.webp');

        $this->assertSame($webp, $this->row()->image_path);
        Storage::disk('staged')->assertMissing('skins/'.self::SKIN.'/image.png');
    }

    public function test_someone_who_is_not_the_owner_cannot_upload_or_remove(): void
    {
        $this->ownedBy(self::AUTHOR);
        $this->signedInAs(self::STRANGER)->get('/skin/'.self::SKIN.'/edit')->assertForbidden();
        $this->post('/skin/'.self::SKIN.'/image', ['image' => UploadedFile::fake()->createWithContent('a.png', $this->png())])->assertForbidden();
        $this->post('/skin/'.self::SKIN.'/image/remove')->assertForbidden();
        $this->flushSession()->get('/skin/'.self::SKIN.'/edit')->assertRedirect('/sign-in?next='.rawurlencode('/skin/'.self::SKIN.'/edit'));

        $this->assertNull($this->row()->image_path);
        $this->assertSame(0, DB::table('staged_object')->count());
    }

    public function test_a_moderator_can_upload_to_any_listing(): void
    {
        $this->upload(self::MODERATOR, $this->png());

        $this->assertNotNull($this->row()->image_path);
        $this->assertNull($this->row()->owner_user_id);
    }

    public function test_a_file_that_is_not_png_or_webp_is_refused(): void
    {
        $this->ownedBy(self::AUTHOR);
        $this->upload(self::AUTHOR, 'not a picture');

        $this->get('/skin/'.self::SKIN.'/edit')->assertSee('This file is not a PNG or WebP picture.');
        $this->assertNull($this->row()->image_path);
    }
}
