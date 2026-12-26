<?php

namespace Tests\Feature\Games;

use App\Domain\Games\GameEdits;
use App\Domain\Games\ImageUpload;
use App\Domain\Moderation\GameDecisions;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\TestCase;

/**
 * A game's edit page and the writes behind it. The owner or a moderator gets
 * through, anybody else gets a 404 or a refusal and nothing is written. The
 * game is BA, owned by `OWNER`. `MODERATOR` holds the moderator capability.
 */
class GameEditTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameCatalogue;

    private const MODERATOR = 'cccccccc-cccc-cccc-cccc-cccccccccccc';

    /** 2x2, 8 bit RGB, the frozen PNG the Next tests use. */
    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAIAAAACCAIAAAD91JpzAAAACXBIWXMAAAPoAAAD6AG1e1JrAAAAEklEQVQImWMQqTghUnGCAUIBACJuBVHwJsa1AAAAAElFTkSuQmCC';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        Storage::fake('staged');
        DB::table('game')->insert($this->gameRow(self::GAME, 'BA', [
            'display_name' => 'Balanced Annihilation', 'conquest_factions' => '[{"name":"Arm"}]', 'owner_user_id' => self::OWNER,
            'logo_path' => 'games/BA/logo.png', 'logo_hash' => 'h', 'logo_staged_tier' => 'bucket',
        ]));
        DB::table('game_faction')->insert(['id' => 1, 'game_id' => self::GAME, 'key' => 'arm', 'name' => 'Arm', 'logo_path' => null, 'logo_hash' => null]);
        DB::table('game_download_source')->insert(['id' => 1, 'game_id' => self::GAME, 'kind' => 'rapid', 'value' => 'ba:stable', 'asset' => null, 'filename' => null, 'sort_order' => 0]);
        DB::table('user_capability')->insert(['user_id' => self::MODERATOR, 'capability' => 'can_moderate', 'granted_at' => '2026-10-01 10:00:00.000000']);
    }

    private function as(string $userId): static
    {
        return $this->signedInAs($userId, 'aal2');
    }

    private function game(): object
    {
        return DB::table('game')->where('id', self::GAME)->first();
    }

    private function unit(): void
    {
        DB::table('game_unit')->insert($this->unitRow(1, self::GAME, 'armcom', ['faction_key' => 'arm']));
    }

    /** What the page header holds about a signed in account. */
    private static function nav(string $id, string $moderation): array
    {
        return ['id' => $id, 'name' => 'Visitor', 'moderation' => $moderation];
    }

    private static function png(string $name = 'banner.png'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, base64_decode(self::PNG));
    }

    // The edit page.

    public function test_a_signed_out_visitor_is_sent_to_sign_in_and_back(): void
    {
        $this->get('/games/BA/edit')->assertRedirect('/sign-in?next=%2Fgames%2FBA%2Fedit');
    }

    public function test_a_signed_in_account_that_is_neither_owner_nor_moderator_gets_404_on_the_edit_page(): void
    {
        $this->as(self::STRANGER)->get('/games/BA/edit')->assertNotFound();
    }

    public function test_a_moderator_who_does_not_own_the_game_gets_the_edit_page_with_offers_and_releases(): void
    {
        DB::table('game')->insert($this->gameRow('00000000-0000-4000-8000-0000000000cc', 'XX'));
        $offer = ['kind' => 'github', 'asset' => null, 'filename' => null, 'offered_by' => self::OWNER, 'state' => 'held', 'created_at' => '2026-01-01 00:00:00.000000'];
        DB::table('game_download_offer')->insert([
            ['id' => 9, 'game_id' => self::GAME, 'value' => 'beyond/ba', 'asset' => 'BA_v2'] + $offer,
            ['id' => 10, 'game_id' => '00000000-0000-4000-8000-0000000000cc', 'value' => 'other/game'] + $offer,
        ]);
        DB::table('game_version')->insert([
            ['id' => 1, 'game_id' => self::GAME, 'version' => '1.2', 'first_seen_at' => '2026-02-01 00:00:00.000000', 'last_seen_at' => '2026-02-01 00:00:00.000000', 'reported_in_full' => false, 'hidden_at' => null],
            ['id' => 2, 'game_id' => self::GAME, 'version' => '1.1', 'first_seen_at' => '2026-01-01 00:00:00.000000', 'last_seen_at' => '2026-01-01 00:00:00.000000', 'reported_in_full' => false, 'hidden_at' => '2026-01-01 00:00:00.000000'],
        ]);

        $this->as(self::MODERATOR)->get('/games/BA/edit')->assertOk()
            ->assertSee('Edit Balanced Annihilation')
            ->assertSee('Coilbox has offered a place to fetch BA from.')
            ->assertSee('beyond/ba, picking BA_v2')
            ->assertDontSee('other/game')
            ->assertSeeInOrder(['1.2', 'Hide release 1.2', '1.1', 'Hidden', 'Show release 1.1'])
            ->assertSee('Remove logo')
            ->assertDontSee('Remove banner');
    }

    public function test_the_edit_page_shows_each_current_picture_and_says_which_are_missing(): void
    {
        $this->as(self::OWNER)->get('/games/BA/edit')->assertOk()
            ->assertSee('alt="Current logo"', false)
            ->assertSee('src="/assets/games/BA/logo/h"', false)
            ->assertSee('No banner yet')
            ->assertSee('No card art yet')
            ->assertSee('Choose a new logo')
            ->assertSee('Choose a banner')
            ->assertSee('Save downloads');
    }

    public function test_a_save_sent_from_another_page_goes_back_there_without_an_anchor(): void
    {
        $this->as(self::OWNER)->from('/games/BA/edit?visibility=game-hidden')->post('/games/BA/edit/details', ['_form' => 'details'])
            ->assertRedirect('/games/BA/edit?visibility=game-hidden#details');
        $this->as(self::OWNER)->from('/games/BA/edit')->post('/games/BA/edit/image/remove', ['kind' => 'banner', '_form' => 'remove-banner'])
            ->assertRedirect('/games/BA/edit#picture-banner');
        // A section name ending in a line break gets no anchor. The trimming
        // middleware would remove the line break before the controller saw it.
        $this->withoutMiddleware(TrimStrings::class)->as(self::OWNER)->from('/games/BA/edit')->post('/games/BA/edit/image/remove', ['kind' => "banner\n", '_form' => 'remove-banner'])
            ->assertRedirect('/games/BA/edit');
        $this->as(self::OWNER)->from('/games/BA/units/armcom')->post('/games/BA/edit/details', ['_form' => 'details'])
            ->assertRedirect('/games/BA/units/armcom');
    }

    public function test_a_save_on_a_game_with_a_space_in_its_short_name_returns_to_its_section(): void
    {
        DB::table('game')->where('id', self::GAME)->update(['shortname' => 'Mod X']);

        $this->as(self::OWNER)->from('/games/Mod%20X/edit')->post('/games/Mod%20X/edit/details', ['_form' => 'details'])
            ->assertRedirect('/games/Mod%20X/edit#details');
    }

    public function test_the_owner_still_gets_the_edit_page(): void
    {
        $this->as(self::OWNER)->get('/games/BA/edit')->assertOk()->assertSee('Save downloads');
    }

    public function test_a_flash_key_nobody_wrote_puts_no_words_on_the_edit_page(): void
    {
        $this->as(self::OWNER)->get('/games/BA/edit?visibility=game-hidden')->assertSee('Game hidden.');
        $this->as(self::OWNER)->get('/games/BA/edit?visibility=Hacked')->assertDontSee('Hacked');
    }

    // Details.

    public function test_a_saved_edit_tells_the_form(): void
    {
        $this->as(self::OWNER)->from('/games/BA/edit')->post('/games/BA/edit/details', [
            '_form' => 'details', 'display_name' => ' Blood Angels ', 'description' => '', 'label' => ['Home', ''], 'url' => ['https://ba.test', 'x'],
        ])->assertRedirect('/games/BA/edit#details')->assertSessionHas('toggle.message', GameEdits::EDIT_MESSAGES['saved']);

        $game = $this->game();
        $this->assertSame('Blood Angels', $game->display_name);
        $this->assertNull($game->description);
        $this->assertEquals([['label' => 'Home', 'url' => 'https://ba.test']], json_decode($game->links, true));
    }

    public function test_a_signed_out_edit_says_so_and_writes_nothing(): void
    {
        $this->from('/games/BA/edit')->post('/games/BA/edit/details', ['display_name' => 'x'])
            ->assertSessionHas('toggle.message', GameEdits::EDIT_MESSAGES['signedOut']);
        $this->assertSame('Balanced Annihilation', $this->game()->display_name);
    }

    public function test_a_stranger_edit_is_refused_before_any_write(): void
    {
        $this->as(self::STRANGER)->from('/games/BA/edit')->post('/games/BA/edit/details', ['display_name' => 'x'])
            ->assertSessionHas('toggle.message', GameEdits::EDIT_MESSAGES['notAllowed'])
            ->assertSessionHasInput('display_name', 'x');
        $this->assertSame('Balanced Annihilation', $this->game()->display_name);
    }

    // Conquest factions.

    public function test_a_saved_faction_list_keeps_its_order(): void
    {
        $this->as(self::OWNER)->from('/games/BA/edit')->post('/games/BA/edit/factions', ['factions' => '[{"name":"Core","color":"#aa0000"},{"name":"Arm"}]'])
            ->assertSessionHas('toggle.message', GameEdits::CONQUEST_FACTIONS_MESSAGES['saved']);
        $this->assertSame([['name' => 'Core', 'color' => '#aa0000'], ['name' => 'Arm']], json_decode($this->game()->conquest_factions, true));
    }

    public function test_factions_that_fail_to_parse_are_saved_as_an_empty_list_rather_than_a_crash(): void
    {
        $this->as(self::OWNER)->from('/games/BA/edit')->post('/games/BA/edit/factions', ['factions' => 'not json'])
            ->assertSessionHas('toggle.message', GameEdits::CONQUEST_FACTIONS_MESSAGES['saved']);
        $this->assertSame([], json_decode($this->game()->conquest_factions, true));
    }

    // Download sources.

    public function test_a_saved_download_list_replaces_the_old_rows_in_order(): void
    {
        DB::table('game_download_source')->insert(['id' => 2, 'game_id' => self::GAME, 'kind' => 'url', 'value' => 'https://old.test/ba.sdz', 'asset' => null, 'filename' => 'ba.sdz', 'sort_order' => 1]);

        $this->as(self::OWNER)->from('/games/BA/edit')->post('/games/BA/edit/downloads', [
            'downloads' => '[{"kind":"github","value":"beyond/ba","asset":"BA","filename":""},{"kind":"rapid","value":"ba:test","asset":"","filename":""}]',
        ])->assertSessionHas('toggle.message', GameEdits::DOWNLOADS_MESSAGES['saved']);

        $rows = DB::table('game_download_source')->where('game_id', self::GAME)->orderBy('sort_order')->get(['kind', 'value', 'asset', 'filename', 'sort_order']);
        $this->assertSame([
            ['kind' => 'github', 'value' => 'beyond/ba', 'asset' => 'BA', 'filename' => null, 'sort_order' => 0],
            ['kind' => 'rapid', 'value' => 'ba:test', 'asset' => null, 'filename' => null, 'sort_order' => 1],
        ], array_map(fn ($row) => (array) $row, $rows->all()));
    }

    public function test_a_bad_download_row_is_named_and_nothing_is_written(): void
    {
        $this->as(self::OWNER)->from('/games/BA/edit')->post('/games/BA/edit/downloads', ['downloads' => '[{"kind":"rapid","value":"no colon"}]'])
            ->assertSessionHas('toggle.ok', false)
            ->assertSessionHas('toggle.message', fn (string $m) => str_starts_with($m, 'Source 1: '));
        $this->assertSame(['ba:stable'], DB::table('game_download_source')->pluck('value')->all());
    }

    public function test_a_stranger_cannot_empty_a_download_list(): void
    {
        $this->as(self::STRANGER)->from('/games/BA/edit')->post('/games/BA/edit/downloads', ['downloads' => '[]'])
            ->assertSessionHas('toggle.message', GameEdits::DOWNLOADS_MESSAGES['notAllowed']);
        $this->assertSame(['ba:stable'], DB::table('game_download_source')->pluck('value')->all());
    }

    // Snippets.

    public function test_a_saved_snippet_tells_the_form(): void
    {
        $this->unit();
        $this->as(self::OWNER)->from('/games/BA/units/armcom')->post('/games/BA/edit/snippet', ['unit_name' => 'armcom', 'snippet' => ' Elite. '])
            ->assertRedirect('/games/BA/units/armcom')
            ->assertSessionHas('toggle.message', GameEdits::SNIPPET_MESSAGES['saved']);
        $this->assertSame('Elite.', DB::table('game_unit')->where('unit_name', 'armcom')->value('snippet'));
    }

    public function test_a_snippet_for_a_game_nobody_may_change_is_refused(): void
    {
        $this->unit();
        $this->as(self::STRANGER)->from('/games/BA/units/armcom')->post('/games/BA/edit/snippet', ['unit_name' => 'armcom', 'snippet' => 'Mine'])
            ->assertSessionHas('toggle.message', GameEdits::SNIPPET_MESSAGES['notAllowed']);
        $this->assertNull(DB::table('game_unit')->where('unit_name', 'armcom')->value('snippet'));
    }

    public function test_a_snippet_for_a_unit_the_game_does_not_have_is_refused_and_one_missing_the_unit_never_writes(): void
    {
        $this->as(self::OWNER)->from('/games/BA')->post('/games/BA/edit/snippet', ['unit_name' => 'armcom'])
            ->assertSessionHas('toggle.message', GameEdits::SNIPPET_MESSAGES['notAllowed']);
        $this->as(self::OWNER)->from('/games/BA')->post('/games/BA/edit/snippet', [])
            ->assertSessionHas('toggle.message', GameEdits::SNIPPET_MESSAGES['notSent']);
    }

    // Pictures.

    public function test_a_strangers_banner_upload_writes_nothing_and_says_why(): void
    {
        $this->as(self::STRANGER)->from('/games/BA/edit')->post('/games/BA/edit/image', ['kind' => 'banner', 'image' => self::png()])
            ->assertSessionHas('toggle.message', ImageUpload::UPLOAD_MESSAGES['notAllowed']);
        $this->assertSame([], Storage::disk('staged')->allFiles());
        $this->assertNull($this->game()->banner_path);
    }

    public function test_a_moderators_banner_upload_lands_in_the_bucket_and_marks_the_row_staged_there(): void
    {
        $this->as(self::MODERATOR)->from('/games/BA/edit')->post('/games/BA/edit/image', [
            '_form' => 'image-banner', 'kind' => 'banner', 'image' => self::png(), 'note' => 'Shrunk from 704 KB to 1 KB.',
        ])->assertSessionHas('toggle', ['form' => 'image-banner', 'ok' => true, 'message' => 'Shrunk from 704 KB to 1 KB. Banner uploaded.']);

        $this->assertSame(base64_decode(self::PNG), Storage::disk('staged')->get('games/BA/banner.png'));
        $game = $this->game();
        $this->assertSame(['games/BA/banner.png', hash('sha256', base64_decode(self::PNG)), 'bucket'], [$game->banner_path, $game->banner_hash, $game->banner_staged_tier]);
    }

    public function test_a_note_that_is_not_the_browsers_own_sentence_is_dropped(): void
    {
        $this->as(self::OWNER)->from('/games/BA/edit')->post('/games/BA/edit/image', ['kind' => 'logo', 'image' => self::png('logo.png'), 'note' => 'You have been hacked.'])
            ->assertSessionHas('toggle.message', 'Logo uploaded.');
    }

    public function test_an_upload_with_no_file_asks_for_one_and_a_jpeg_is_refused(): void
    {
        $this->as(self::OWNER)->from('/games/BA/edit')->post('/games/BA/edit/image', ['kind' => 'banner'])
            ->assertSessionHas('toggle.message', ImageUpload::UPLOAD_MESSAGES['noFile']);
        $jpeg = UploadedFile::fake()->createWithContent('photo.jpg', "\xFF\xD8\xFF\xE0".str_repeat("\0", 60));
        $this->as(self::OWNER)->from('/games/BA/edit')->post('/games/BA/edit/image', ['kind' => 'banner', 'image' => $jpeg])
            ->assertSessionHas('toggle.message', ImageUpload::UPLOAD_MESSAGES['wrongType']);
        $this->assertSame([], Storage::disk('staged')->allFiles());
        $this->assertNull($this->game()->banner_path);
    }

    public function test_a_file_over_512_kb_is_refused_with_its_size_before_anything_is_written(): void
    {
        $big = UploadedFile::fake()->createWithContent('big.png', str_repeat("\0", 720_583));
        $this->as(self::OWNER)->from('/games/BA/edit')->post('/games/BA/edit/image', ['kind' => 'banner', 'image' => $big])
            ->assertSessionHas('toggle.message', 'This file is 704 KB. The largest picture you can upload is 512 KB. Make it smaller and try again.');
        $this->assertSame([], Storage::disk('staged')->allFiles());
    }

    public function test_a_signed_out_upload_asks_the_visitor_to_sign_in(): void
    {
        $this->from('/games/BA/edit')->post('/games/BA/edit/image', ['kind' => 'banner', 'image' => self::png()])
            ->assertSessionHas('toggle.message', ImageUpload::UPLOAD_MESSAGES['signedOut']);
    }

    public function test_a_moderator_removes_a_banner_by_clearing_all_three_columns(): void
    {
        DB::table('game')->where('id', self::GAME)->update(['banner_path' => 'games/BA/banner.png', 'banner_hash' => 'bh', 'banner_staged_tier' => 'bucket']);
        Storage::disk('staged')->put('games/BA/banner.png', 'bytes');

        $this->as(self::MODERATOR)->from('/games/BA/edit')->post('/games/BA/edit/image/remove', ['kind' => 'banner'])
            ->assertSessionHas('toggle.message', 'Banner removed.');
        $game = $this->game();
        $this->assertSame([null, null, null], [$game->banner_path, $game->banner_hash, $game->banner_staged_tier]);
        // The staged file stays, so a game that lost its banner can have it back.
        $this->assertTrue(Storage::disk('staged')->exists('games/BA/banner.png'));
    }

    public function test_a_stranger_cannot_remove_a_logo_and_a_removal_naming_no_kind_writes_nothing(): void
    {
        $this->as(self::STRANGER)->from('/games/BA/edit')->post('/games/BA/edit/image/remove', ['kind' => 'logo'])
            ->assertSessionHas('toggle.message', ImageUpload::REMOVE_MESSAGES['notAllowed']);
        $this->as(self::OWNER)->from('/games/BA/edit')->post('/games/BA/edit/image/remove', ['kind' => 'faction_logo'])
            ->assertSessionHas('toggle.message', ImageUpload::REMOVE_MESSAGES['notSent']);
        $this->assertSame('games/BA/logo.png', $this->game()->logo_path);
    }

    // Visibility and offers, through GameDecisions.

    public function test_hiding_a_game_from_its_own_page_redirects_to_its_edit_page_with_the_key(): void
    {
        $this->as(self::OWNER)->from('/games/BA')->post('/games/BA/edit/visibility', ['hidden' => 'true', 'onSuccess' => 'edit'])
            ->assertRedirect('/games/BA/edit?visibility=game-hidden#visibility');
        $game = $this->game();
        $this->assertNotNull($game->hidden_at);
        $this->assertSame(self::OWNER, $game->hidden_by);
    }

    public function test_a_refused_hide_with_on_success_set_still_answers_in_place(): void
    {
        $this->as(self::STRANGER)->from('/games/BA')->post('/games/BA/edit/visibility', ['hidden' => 'true', 'onSuccess' => 'edit'])
            ->assertRedirect('/games/BA')
            ->assertSessionHas('toggle.message', GameDecisions::VISIBILITY_MESSAGES['notAllowed']);
        $this->assertNull($this->game()->hidden_at);
    }

    public function test_showing_a_release_again_tells_the_form_and_one_missing_its_version_never_writes(): void
    {
        DB::table('game_version')->insert(['id' => 1, 'game_id' => self::GAME, 'version' => '1.1', 'first_seen_at' => '2026-01-01 00:00:00.000000', 'last_seen_at' => '2026-01-01 00:00:00.000000', 'reported_in_full' => false, 'hidden_at' => '2026-01-02 00:00:00.000000']);

        $this->as(self::OWNER)->from('/games/BA/edit')->post('/games/BA/edit/version-visibility', ['version' => '1.1', 'hidden' => 'false'])
            ->assertSessionHas('toggle.message', 'Release shown again.');
        $this->assertNull(DB::table('game_version')->where('version', '1.1')->value('hidden_at'));
        $this->as(self::OWNER)->from('/games/BA/edit')->post('/games/BA/edit/version-visibility', ['hidden' => 'true'])
            ->assertSessionHas('toggle.message', GameDecisions::VISIBILITY_MESSAGES['notSent']);
    }

    public function test_an_offer_is_decided_by_the_database_from_the_edit_page(): void
    {
        DB::table('game_download_offer')->insert(['id' => 9, 'game_id' => self::GAME, 'kind' => 'rapid', 'value' => 'ba:test', 'offered_by' => self::OWNER, 'state' => 'held', 'created_at' => '2026-01-01 00:00:00.000000']);

        $this->as(self::OWNER)->from('/games/BA/edit')->post('/games/BA/edit/offer', ['offer' => '9', 'accept' => 'true'])
            ->assertRedirect('/games/BA/edit#downloads')
            ->assertSessionHas('toggle.message', GameDecisions::OFFER_MESSAGES['accepted']);
        $this->assertSame('accepted', DB::table('game_download_offer')->where('id', 9)->value('state'));
        $this->assertContains('ba:test', DB::table('game_download_source')->pluck('value')->all());
    }

    // Ownership.

    public function test_asking_to_own_a_game_inserts_the_request_as_the_visitor(): void
    {
        $this->as(self::STRANGER)->post('/games/BA/ownership', ['note' => ' I made it. '])->assertRedirect('/games/BA#ownership')
            ->assertSessionHas('gameOwnership', 'sent');
        $request = DB::table('game_ownership_request')->first();
        $this->assertSame([self::GAME, self::STRANGER, 'I made it.'], [$request->game_id, $request->requested_by, $request->note]);
    }

    public function test_a_second_ownership_ask_says_it_is_already_open_and_one_for_no_game_is_not_sent(): void
    {
        $this->as(self::STRANGER)->post('/games/BA/ownership', ['note' => 'First'])->assertSessionHas('gameOwnership', 'sent');
        $this->as(self::STRANGER)->post('/games/BA/ownership', ['note' => 'Again'])->assertSessionHas('gameOwnership', 'already');
        $this->assertSame(1, DB::table('game_ownership_request')->count());

        $this->as(self::STRANGER)->post('/games/XX/ownership', ['note' => 'x'])->assertSessionHas('gameOwnership', 'notSent');
    }

    public function test_the_game_page_confirms_a_sent_ask_and_says_so_again_while_it_is_open(): void
    {
        DB::table('game')->where('id', self::GAME)->update(['owner_user_id' => null]);

        $this->as(self::STRANGER)->withSession(['gameOwnership' => 'sent', 'nav' => self::nav(self::STRANGER, 'none')])->get('/games/BA')
            ->assertSee(GameEdits::OWNERSHIP_MESSAGES['sent'])->assertDontSee('Send the request');

        DB::table('game_ownership_request')->insert(['game_id' => self::GAME, 'requested_by' => self::STRANGER, 'requested_by_name' => 'Visitor', 'note' => 'mine', 'created_at' => '2026-01-01 00:00:00.000000']);
        $this->flushSession();
        $this->as(self::STRANGER)->withSession(['nav' => self::nav(self::STRANGER, 'none')])->get('/games/BA')
            ->assertSee(GameEdits::OWNERSHIP_MESSAGES['already'])->assertDontSee('Send the request');
    }

    public function test_a_signed_out_ownership_ask_is_sent_to_sign_in(): void
    {
        $this->post('/games/BA/ownership', ['note' => 'x'])->assertRedirect('/sign-in?next=%2Fgames%2FBA');
    }

    // The game page's own controls.

    public function test_the_owner_sees_the_pen_and_the_hide_switch_and_a_stranger_does_not(): void
    {
        $this->as(self::OWNER)->withSession(['nav' => self::nav(self::OWNER, 'none')])->get('/games/BA')
            ->assertSee('Edit this game')->assertSee('Hide this game')->assertDontSee('Ask to own it');
        $this->as(self::STRANGER)->withSession(['nav' => self::nav(self::STRANGER, 'verify')])->get('/games/BA')
            ->assertDontSee('Edit this game');
        $this->as(self::MODERATOR)->withSession(['nav' => self::nav(self::MODERATOR, 'granted')])->get('/games/BA')
            ->assertSee('Edit this game');
    }

    public function test_a_game_nobody_owns_asks_a_signed_in_visitor_and_nobody_else(): void
    {
        DB::table('game')->where('id', self::GAME)->update(['owner_user_id' => null]);

        $this->as(self::STRANGER)->withSession(['nav' => self::nav(self::STRANGER, 'none')])->get('/games/BA')
            ->assertSee('Ask to own it')->assertSee('Send the request')->assertDontSee('Edit this game');
        $this->flushSession();
        $this->get('/games/BA')->assertDontSee('Ask to own it');
    }
}
