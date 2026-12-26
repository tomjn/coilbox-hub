<?php

namespace Tests\Feature\Moderation;

use App\Domain\Account\Caller;
use App\Domain\Moderation\MapPacks;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SeedsModerationRows;

/**
 * The map pack actions and pages, ported from
 * `app/moderation/map-packs/actions.test.ts`.
 */
class MapPacksTest extends ModerationTestCase
{
    use SeedsModerationRows;

    private const PACK_ID = '9e0f0000-0000-4000-8000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->grantCapability();
    }

    /** @param array<string, mixed> $over */
    private function pack(array $over = []): void
    {
        DB::table('map_pack')->insert($over + [
            'id' => self::PACK_ID, 'title' => 'BAR maps', 'blurb' => 'Every map', 'featured_at' => null, 'featured_by' => null,
            'created_at' => '2026-10-01 00:00:00.000000',
        ]);
    }

    private function packPost(string $action, array $form, bool $signedIn = true): TestResponse
    {
        $request = $signedIn ? $this->signedIn() : $this;

        return $request->from('/moderation/map-packs/'.self::PACK_ID)->post('/moderation/map-packs'.$action, $form);
    }

    public function test_featuring_a_pack_records_who_did_it(): void
    {
        $this->pack();

        $this->packPost('/feature', ['id' => self::PACK_ID, 'featured' => 'true'])
            ->assertSessionHas('toggle.message', MapPacks::MESSAGES['featured']);

        $row = DB::table('map_pack')->find(self::PACK_ID);
        $this->assertSame(self::MODERATOR, $row->featured_by);
        $this->assertNotNull($row->featured_at);
    }

    public function test_unfeaturing_clears_both_columns(): void
    {
        $this->pack(['featured_at' => '2026-10-02 00:00:00.000000', 'featured_by' => self::MODERATOR]);

        $this->packPost('/feature', ['id' => self::PACK_ID, 'featured' => 'false'])
            ->assertSessionHas('toggle.message', MapPacks::MESSAGES['unfeatured']);

        $row = DB::table('map_pack')->find(self::PACK_ID);
        $this->assertSame([null, null], [$row->featured_at, $row->featured_by]);
    }

    public function test_a_session_without_can_moderate_is_refused_before_any_write(): void
    {
        DB::table('user_capability')->delete();
        $this->pack();
        DB::table('map_pack_map')->insert(['pack_id' => self::PACK_ID, 'map_name' => 'Isis 1.3', 'position' => 0]);
        $this->moderationMap('aaaaaaaa-0000-4000-8000-0000000000a1', 'Nowhere 9', 'nowhere');

        $this->packPost('/feature', ['id' => self::PACK_ID, 'featured' => 'true'])->assertSessionHas('toggle.message', MapPacks::MESSAGES['notAllowed']);
        $this->packPost('/add', ['id' => self::PACK_ID, 'names' => 'Nowhere 9'])->assertSessionHas('toggle.message', MapPacks::MESSAGES['notAllowed']);
        $this->packPost('/remove', ['id' => self::PACK_ID, 'map' => 'Isis 1.3'])->assertSessionHas('toggle.message', MapPacks::MESSAGES['notAllowed']);
        $this->packPost('/delete', ['id' => self::PACK_ID])->assertSessionHas('toggle.message', MapPacks::MESSAGES['notAllowed']);

        $this->assertNull(DB::table('map_pack')->find(self::PACK_ID)->featured_at);
        $this->assertSame(['Isis 1.3'], DB::table('map_pack_map')->pluck('map_name')->all());
    }

    public function test_the_writes_refuse_a_session_that_may_not_moderate_and_take_a_moderators(): void
    {
        $this->pack();
        DB::table('map_pack_map')->insert(['pack_id' => self::PACK_ID, 'map_name' => 'Isis 1.3', 'position' => 0]);
        $text = ['title' => 'New', 'blurb' => null];

        foreach ([null, Caller::nobody(), Caller::account('dddddddd-dddd-4ddd-8ddd-dddddddddddd', 'aal1'), Caller::server()] as $session) {
            $this->assertNull(MapPacks::create($session, $text));
            $this->assertSame('notAllowed', MapPacks::change($session, self::PACK_ID, $text));
            $this->assertFalse(MapPacks::removeMap($session, self::PACK_ID, 'Isis 1.3'));
            $this->assertFalse(MapPacks::delete($session, self::PACK_ID));
        }
        $this->assertSame([1, 'BAR maps', ['Isis 1.3']], [DB::table('map_pack')->count(), DB::table('map_pack')->value('title'), DB::table('map_pack_map')->pluck('map_name')->all()]);

        $moderator = Caller::account(self::MODERATOR, 'aal1');
        $this->assertNotNull(MapPacks::create($moderator, $text));
        $this->assertSame('changed', MapPacks::change($moderator, self::PACK_ID, $text));
        $this->assertTrue(MapPacks::removeMap($moderator, self::PACK_ID, 'Isis 1.3'));
        $this->assertTrue(MapPacks::delete($moderator, self::PACK_ID));
        $this->assertSame(['New'], DB::table('map_pack')->pluck('title')->all());
        $this->assertSame(0, DB::table('map_pack_map')->count());
    }

    public function test_a_signed_out_visitor_is_asked_to_sign_in(): void
    {
        $this->pack();

        $this->packPost('/save', ['id' => self::PACK_ID, 'title' => 'Changed'], signedIn: false)
            ->assertSessionHas('toggle.message', MapPacks::MESSAGES['signedOut']);
        $this->assertSame('BAR maps', DB::table('map_pack')->find(self::PACK_ID)->title);
    }

    public function test_an_id_that_is_not_a_uuid_changes_nothing(): void
    {
        $this->pack();

        $this->packPost('/add', ['id' => 'nope', 'names' => 'Isis 1.3'])->assertSessionHas('toggle.message', MapPacks::MESSAGES['notSent']);
        $this->packPost('/feature', ['id' => 'nope', 'featured' => 'true'])->assertSessionHas('toggle.message', MapPacks::MESSAGES['notSent']);

        $this->assertNull(DB::table('map_pack')->find(self::PACK_ID)->featured_at);
        $this->assertSame(0, DB::table('map_pack_map')->count());
    }

    public function test_a_pasted_list_is_added_as_trimmed_lines_and_misses_are_named(): void
    {
        $this->pack();
        $this->moderationMap('aaaaaaaa-0000-4000-8000-0000000000a1', 'Isis 1.3', 'isis', ['archive_filename' => 'isis_1.3.sd7']);

        $this->packPost('/add', ['id' => self::PACK_ID, 'names' => " isis_1.3.sd7 \n\nNowhere 9\n"])
            ->assertSessionHas('toggle', ['form' => '', 'ok' => true, 'message' => '1 line matched a map. No map is called: Nowhere 9.']);

        $this->assertSame(['Isis 1.3'], DB::table('map_pack_map')->where('pack_id', self::PACK_ID)->pluck('map_name')->all());
    }

    public function test_an_empty_paste_is_refused_without_a_call(): void
    {
        $this->pack();

        $this->packPost('/add', ['id' => self::PACK_ID, 'names' => " \n "])->assertSessionHas('toggle.message', MapPacks::MESSAGES['nothingPasted']);
        $this->assertSame(0, DB::table('map_pack_map')->count());
    }

    public function test_adding_to_a_pack_deleted_under_the_form_says_it_is_gone(): void
    {
        $this->packPost('/add', ['id' => self::PACK_ID, 'names' => 'Isis 1.3'])->assertSessionHas('toggle.message', MapPacks::MESSAGES['notFound']);
    }

    public function test_saving_a_pack_that_no_longer_exists_is_reported_as_not_found(): void
    {
        $this->packPost('/save', ['id' => self::PACK_ID, 'title' => 'BAR maps', 'blurb' => ''])->assertSessionHas('toggle.message', MapPacks::MESSAGES['notFound']);
    }

    public function test_saving_a_pack_changes_its_title_and_blurb(): void
    {
        $this->pack();

        $this->packPost('/save', ['id' => self::PACK_ID, 'title' => ' New title ', 'blurb' => ''])->assertSessionHas('toggle.message', MapPacks::MESSAGES['saved']);

        $row = DB::table('map_pack')->find(self::PACK_ID);
        $this->assertSame(['New title', null], [$row->title, $row->blurb]);
    }

    public function test_a_line_break_in_a_blurb_counts_once(): void
    {
        $this->pack();
        $blurb = str_repeat('a', MapPacks::BLURB_MAX - 2)."\r\nb";

        $this->packPost('/save', ['id' => self::PACK_ID, 'title' => 'BAR maps', 'blurb' => $blurb])->assertSessionHas('toggle.message', MapPacks::MESSAGES['saved']);

        $this->assertSame(str_replace("\r\n", "\n", $blurb), DB::table('map_pack')->find(self::PACK_ID)->blurb);
    }

    public function test_a_blurb_one_over_the_limit_is_refused_and_stays_in_the_box(): void
    {
        $this->pack();
        $blurb = str_repeat('a', MapPacks::BLURB_MAX - 1)."\r\nb";

        $this->packPost('/save', ['id' => self::PACK_ID, 'title' => 'BAR maps', 'blurb' => $blurb])->assertSessionHas('toggle.message', MapPacks::MESSAGES['badText']);

        $this->assertSame('Every map', DB::table('map_pack')->find(self::PACK_ID)->blurb);
        $this->get('/moderation/map-packs/'.self::PACK_ID)->assertSee($blurb.'</textarea>', false);
    }

    public function test_a_blank_title_is_refused_and_keeps_what_was_typed(): void
    {
        $this->signedIn()->from('/moderation/map-packs')->post('/moderation/map-packs', ['title' => '   ', 'blurb' => 'kept'])
            ->assertRedirect('/moderation/map-packs')
            ->assertSessionHas('toggle.message', MapPacks::MESSAGES['badText'])
            ->assertSessionHasInput('blurb', 'kept');
        $this->assertSame(0, DB::table('map_pack')->count());
    }

    public function test_starting_a_pack_goes_to_its_page(): void
    {
        $response = $this->signedIn()->post('/moderation/map-packs', ['title' => 'BAR maps']);

        $row = DB::table('map_pack')->sole();
        $response->assertRedirect('/moderation/map-packs/'.$row->id);
        $this->assertSame(['BAR maps', null], [$row->title, $row->blurb]);
    }

    public function test_removing_a_map_names_the_pack_and_the_map(): void
    {
        $this->pack();
        DB::table('map_pack_map')->insert([
            ['pack_id' => self::PACK_ID, 'map_name' => 'Isis 1.3', 'position' => 0],
            ['pack_id' => self::PACK_ID, 'map_name' => 'Other 2', 'position' => 1],
        ]);

        $this->packPost('/remove', ['id' => self::PACK_ID, 'map' => 'Isis 1.3'])->assertSessionHas('toggle.message', MapPacks::MESSAGES['removed']);

        $this->assertSame(['Other 2'], DB::table('map_pack_map')->pluck('map_name')->all());
    }

    public function test_deleting_a_pack_goes_back_to_the_list(): void
    {
        $this->pack();
        DB::table('map_pack_map')->insert(['pack_id' => self::PACK_ID, 'map_name' => 'Isis 1.3', 'position' => 0]);

        $this->packPost('/delete', ['id' => self::PACK_ID])->assertRedirect('/moderation/map-packs');

        $this->assertSame([0, 0], [DB::table('map_pack')->count(), DB::table('map_pack_map')->count()]);
    }

    /** A pack of two maps, one of which the catalog no longer holds. */
    private function packs(): void
    {
        $this->pack();
        $this->moderationMap('aaaaaaaa-0000-4000-8000-0000000000a1', 'Isis 1.3', 'isis', ['archive_filename' => 'isis.sd7']);
        DB::table('map_pack_map')->insert([
            ['pack_id' => self::PACK_ID, 'map_name' => 'Isis 1.3', 'position' => 0],
            ['pack_id' => self::PACK_ID, 'map_name' => 'Gone 2', 'position' => 1],
        ]);
    }

    public function test_the_list_shows_each_pack_with_its_count(): void
    {
        $this->packs();

        $html = $this->signedIn()->get('/moderation/map-packs')->assertOk()->getContent();

        $this->assertStringContainsString('>BAR maps</a>', $html);
        $this->assertStringContainsString('2 maps, not featured', $html);
    }

    public function test_one_pack_lists_its_maps_and_says_which_are_not_in_the_catalog(): void
    {
        $this->packs();

        $html = $this->signedIn()->get('/moderation/map-packs/'.self::PACK_ID)->assertOk()->getContent();

        $this->assertStringContainsString('Not featured, so Coilbox does not show it.', $html);
        $this->assertStringContainsString('href="/moderation/maps/isis"', $html);
        $this->assertStringContainsString('Gone 2 (not in the catalog right now)', $html);
        $this->assertStringContainsString('>Every map</textarea>', $html);
    }

    public function test_the_delete_panel_opens_again_only_after_its_own_refusal(): void
    {
        $this->packs();
        $deleteKey = substr(sha1('/moderation/map-packs/delete|'.json_encode(['id' => self::PACK_ID])), 0, 16);
        $page = fn (string $form) => $this->signedIn()->withSession(['toggle' => ['form' => $form, 'ok' => false, 'message' => 'No']])
            ->get('/moderation/map-packs/'.self::PACK_ID)->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<details open="open"\s*>\s*<summary[^>]*>Delete this pack#', $page($deleteKey));
        $this->assertMatchesRegularExpression('#<details\s*>\s*<summary[^>]*>Delete this pack#', $page('some-other-form'));
    }

    public function test_an_id_that_is_not_a_uuid_is_a_404(): void
    {
        $this->signedIn()->get('/moderation/map-packs/nope')->assertNotFound();
    }
}
