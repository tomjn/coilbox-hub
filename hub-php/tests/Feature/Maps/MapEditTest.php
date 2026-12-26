<?php

namespace Tests\Feature\Maps;

use App\Domain\Games\Download;
use App\Domain\Maps\MapEdits;
use App\Domain\Moderation\OwnershipRequests;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\SeedsMapRows;
use Tests\TestCase;

/**
 * A map's download sources: the edit page, the save, the map page's Download
 * section and edit link, asking to own a map or an author, and a moderator
 * deciding that. Who may edit comes from the map's owner, the owner of one of
 * its authors, or the moderator capability, as the database holds them.
 */
class MapEditTest extends TestCase
{
    use RefreshDatabase;
    use SeedsMapRows;

    private const COMET = 'Comet Catcher Remake 1.8';

    private const MAP_ID = 'aaaaaaaa-0000-4000-8000-000000000001';

    private const VISITOR = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';

    private const REQUESTER = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);

        $this->seedMapLicence();
        $this->seedMap(self::MAP_ID, self::COMET, 'comet', [
            'display_name' => 'Comet Catcher Remake', 'archive_filename' => 'comet.sd7', 'height_elmos' => 10240,
            'world_height_min' => 0, 'world_height_max' => 890,
        ]);
        $this->seedCredits(self::MAP_ID, [['Beherith', 'beherith'], ['Jools', 'jools']]);
        $this->seedMapMirrorHost();
        DB::table('map_download_source')->insert([
            ['map_id' => self::MAP_ID, 'kind' => 'url', 'value' => 'https://maps.example.test/comet.sd7', 'filename' => 'comet.sd7', 'sort_order' => 0],
            ['map_id' => self::MAP_ID, 'kind' => 'github', 'value' => 'beherith/comet', 'filename' => null, 'sort_order' => 1],
        ]);
        DB::table('author_owner')->insert(['key' => 'jools', 'user_id' => self::REQUESTER, 'created_at' => '2026-10-01 10:00:00.000000']);
    }

    private function signedIn(string $moderation = 'none'): static
    {
        if ($moderation === 'granted') {
            $this->hubToken(self::VISITOR);
            DB::table('user_capability')->insert(['user_id' => self::VISITOR, 'capability' => 'can_moderate', 'granted_at' => '2026-10-01 10:00:00.000000']);
        }

        return $this->signedInAs(self::VISITOR, 'aal2')->withSession([
            'nav' => ['id' => self::VISITOR, 'name' => 'Visitor', 'moderation' => $moderation],
        ]);
    }

    /** The visitor owns the map, so they may edit it. */
    private function visitorOwnsTheMap(): void
    {
        DB::table('map')->where('id', self::MAP_ID)->update(['owner_user_id' => self::VISITOR]);
    }

    /** @return list<array{kind: string, value: string, filename: ?string}> */
    private function sources(): array
    {
        return DB::table('map_download_source')->where('map_id', self::MAP_ID)->orderBy('sort_order')
            ->get(['kind', 'value', 'filename'])->map(fn ($row) => (array) $row)->all();
    }

    private static function payload(array $rows): string
    {
        return json_encode($rows);
    }

    // The map page.

    public function test_the_map_page_lists_the_sources_above_the_mirror_guesses(): void
    {
        $this->get('/map/comet')->assertOk()
            ->assertSeeInOrder(['Download', '/map/comet/download/0', 'Download comet.sd7', '/map/comet/download/1', 'Look for it on hakora'], false)
            ->assertSee('href="/map/comet/download/1" rel="nofollow noreferrer"', false)
            ->assertDontSee('Edit this map')
            ->assertDontSee('Did you make this map?');
    }

    public function test_a_map_with_no_sources_shows_no_download_section(): void
    {
        DB::table('map_download_source')->delete();
        $this->get('/map/comet')->assertOk()->assertDontSee('<h2 class="text-xl font-semibold tracking-tight">Download</h2>', false)->assertSee('Look for it on hakora');
    }

    public function test_the_best_source_is_the_main_button_beside_the_title(): void
    {
        $html = $this->get('/map/comet')->assertOk()->getContent();

        // The first link to a download is in the page header, before the h1 closes its header.
        $first = strpos($html, 'href="/map/comet/download/0"');
        $this->assertNotFalse($first);
        $this->assertLessThan(strpos($html, '</header>', strpos($html, '<h1')), $first);
        $this->assertStringContainsString('bg-neutral-100', substr($html, $first, 400));
    }

    public function test_a_github_source_first_names_the_releases_in_the_header(): void
    {
        DB::table('map_download_source')->delete();
        DB::table('map_download_source')->insert(['map_id' => self::MAP_ID, 'kind' => 'github', 'value' => 'owner/comet', 'sort_order' => 0]);
        $html = $this->get('/map/comet')->assertOk()->getContent();
        $header = substr($html, strpos($html, '<h1'), strpos($html, '</header>', strpos($html, '<h1')) - strpos($html, '<h1'));
        $this->assertStringContainsString('Releases on GitHub', $header);
    }

    public function test_a_map_with_no_sources_has_no_download_button_in_the_header(): void
    {
        DB::table('map_download_source')->delete();
        $this->get('/map/comet')->assertOk()->assertDontSee('/map/comet/download/', false);
    }

    public function test_an_editor_sees_the_edit_link_and_no_ownership_ask(): void
    {
        $this->visitorOwnsTheMap();
        $this->signedIn()->get('/map/comet')->assertOk()
            ->assertSee('href="/map/comet/edit"', false)
            ->assertDontSee('Did you make this map?');
    }

    public function test_a_moderator_can_edit_every_map_and_is_still_offered_ownership_of_their_own(): void
    {
        $this->signedIn('granted')->get('/map/comet')->assertOk()
            ->assertSee('href="/map/comet/edit"', false)
            ->assertSee('Did you make this map?')
            ->assertSee('value="author:beherith"', false);
    }

    public function test_the_owner_of_a_credited_author_can_edit_the_map(): void
    {
        DB::table('author_owner')->where('key', 'jools')->update(['user_id' => self::VISITOR]);
        $this->signedIn()->get('/map/comet')->assertOk()->assertSee('href="/map/comet/edit"', false);
    }

    public function test_a_signed_in_stranger_is_offered_the_map_and_each_unowned_author(): void
    {
        $this->signedIn()->get('/map/comet')->assertOk()
            ->assertDontSee('Edit this map')
            ->assertSee('Did you make this map?')
            ->assertSee('value="map"', false)
            ->assertSee('value="author:beherith"', false)
            ->assertSee('Every map by Beherith')
            // Jools already has an owner.
            ->assertDontSee('value="author:jools"', false);
    }

    public function test_an_owned_map_is_not_offered(): void
    {
        DB::table('map')->where('id', self::MAP_ID)->update(['owner_user_id' => self::REQUESTER]);
        $this->signedIn()->get('/map/comet')->assertOk()->assertDontSee('value="map"', false)->assertSee('value="author:beherith"', false);
    }

    // Asking to own.

    public function test_asking_for_an_author_files_a_request_for_that_key(): void
    {
        $this->signedIn()->post('/map/comet/ownership', ['target' => 'author:beherith', 'note' => 'I made it'])
            ->assertRedirect('/map/comet')->assertSessionHas('mapOwnership', 'sent');

        $requests = DB::table('map_ownership_request')->get(['requested_by', 'note', 'author_key', 'map_id', 'state']);
        $this->assertCount(1, $requests);
        $this->assertSame([self::VISITOR, 'I made it', 'beherith', null, 'open'], array_values((array) $requests[0]));
    }

    public function test_a_target_the_page_did_not_offer_files_nothing(): void
    {
        $this->signedIn()->post('/map/comet/ownership', ['target' => 'author:jools'])->assertSessionHas('mapOwnership', 'notSent');
        $this->signedIn()->post('/map/comet/ownership', ['target' => 'author:somebody'])->assertSessionHas('mapOwnership', 'notSent');
        $this->assertSame(0, DB::table('map_ownership_request')->count());
    }

    public function test_asking_signed_out_goes_to_sign_in(): void
    {
        $this->post('/map/comet/ownership', ['target' => 'map'])->assertRedirect('/sign-in?next=%2Fmap%2Fcomet');
    }

    // The edit page.

    public function test_the_edit_page_sends_a_signed_out_visitor_to_sign_in(): void
    {
        $this->get('/map/comet/edit')->assertRedirect('/sign-in?next=%2Fmap%2Fcomet%2Fedit');
    }

    public function test_the_edit_page_is_not_found_for_somebody_who_cannot_edit(): void
    {
        $this->signedIn()->get('/map/comet/edit')->assertNotFound();
    }

    public function test_an_editor_gets_the_edit_page_with_the_current_sources(): void
    {
        $this->visitorOwnsTheMap();
        $this->signedIn()->get('/map/comet/edit')->assertOk()
            ->assertSee('Edit Comet Catcher Remake')
            ->assertSee('data-list-editor="map-downloads"', false)
            ->assertSee('https:\/\/maps.example.test\/comet.sd7', false)
            ->assertSee('Save downloads')
            ->assertSee('Nobody has uploaded this map to the hub mirrors.')
            ->assertDontSee('data-empty=', false);
    }

    /** @param array<string, mixed> $over */
    private function upload(string $filename, string $version, string $state, string $createdAt, array $over = []): string
    {
        $id = (string) Str::uuid();
        DB::table('archive')->insert($over + [
            'id' => $id, 'sha256' => hash('sha256', $filename), 'filename' => $filename, 'filename_lower' => $filename,
            'kind' => 'map', 'internal_name' => self::COMET, 'version' => $version, 'shortname' => null, 'author' => null,
            'description' => null, 'size' => 43, 'uploader' => null, 'state' => $state, 'game_id' => null,
            'upload_mirror_id' => null, 'reserved_until' => null, 'listed_at' => null,
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);

        return $id;
    }

    private function mirror(string $id, string $name, bool $healthy): void
    {
        DB::table('mirror')->insert([
            'id' => $id, 'name' => $name, 'base_url' => 'https://'.$id.'.test', 'public_key' => str_repeat('k', 43),
            'enabled' => true, 'healthy' => $healthy, 'created_at' => '2026-11-01 10:00:00.000000',
        ]);
    }

    public function test_the_edit_page_shows_each_hub_mirror_upload(): void
    {
        $this->visitorOwnsTheMap();
        $listed = $this->upload('comet_new.sd7', '1', 'listed', '2026-11-12 10:00:00.000000', ['uploader' => self::VISITOR, 'listed_at' => '2026-11-12 10:05:00.000000']);
        $this->upload('comet_sent.sd7', '2', 'uploading', '2026-11-11 10:00:00.000000');
        $this->upload('comet_old.sd7', '3', 'removed', '2026-11-10 10:00:00.000000', [
            'listed_at' => '2026-11-10 10:05:00.000000', 'removed_at' => '2026-11-11 09:00:00.000000', 'removal_reason' => 'withdrawn',
        ]);
        $this->mirror('one', 'One', true);
        $this->mirror('sick', 'Sick', false);
        foreach (['one', 'sick'] as $mirror) {
            DB::table('archive_mirror')->insert(['archive_id' => $listed, 'mirror_id' => $mirror, 'first_seen_at' => '2026-11-17 10:00:00.000000', 'last_seen_at' => '2026-11-17 10:00:00.000000']);
        }

        $this->signedIn()->get('/map/comet/edit')->assertOk()
            // The sources come first, because they are what an owner comes to change.
            ->assertSeeInOrder(['Downloads', 'Save downloads', 'Hub mirrors', 'comet_new.sd7', 'Listed', '12 Nov 2026', 'One: holds it, linked', 'Sick: holds it, not linked until the mirror passes its health check', 'href="/account/uploads"',
                'comet_sent.sd7', 'Uploading', 'It is listed once a mirror reports holding it.',
                'comet_old.sd7', 'Removed', 'Withdrawn by its uploader or the game&#039;s owner'], false)
            // The hand-added list says the mirror copy is the download rather than claiming there is none.
            ->assertSee('data-empty="No other sources. The hub mirror copy below is the download."', false);
    }

    public function test_an_unreadable_upload_list_says_so(): void
    {
        $this->visitorOwnsTheMap();
        $this->failQueriesOn('archive_mirror');

        $this->signedIn()->get('/map/comet/edit')->assertOk()
            ->assertSee('The hub mirror uploads could not be read.')
            ->assertSee('Save downloads');
    }

    // Saving.

    public function test_saving_replaces_the_list_in_order(): void
    {
        $this->visitorOwnsTheMap();
        $old = DB::table('map_download_source')->pluck('id')->all();

        $this->signedIn()->post('/map/comet/edit/downloads', ['_form' => 'downloads', 'downloads' => self::payload([
            ['kind' => 'url', 'value' => 'https://other.example.test/comet.sd7', 'asset' => '', 'filename' => 'comet.sd7'],
            ['kind' => 'github', 'value' => 'beherith/comet', 'asset' => '', 'filename' => ''],
        ])])->assertSessionHas('toggle', ['form' => 'downloads', 'ok' => true, 'message' => 'Downloads saved.']);

        $this->assertSame([
            ['kind' => 'url', 'value' => 'https://other.example.test/comet.sd7', 'filename' => 'comet.sd7'],
            ['kind' => 'github', 'value' => 'beherith/comet', 'filename' => null],
        ], $this->sources());
        // The old rows are gone, not edited.
        $this->assertSame([], array_intersect($old, DB::table('map_download_source')->pluck('id')->all()));
    }

    public function test_saving_keeps_the_hash_of_a_source_that_stays(): void
    {
        $this->visitorOwnsTheMap();
        $hash = str_repeat('ab', 32);
        DB::table('map_download_source')->where('value', 'https://maps.example.test/comet.sd7')->update(['sha256' => $hash]);

        $this->signedIn()->post('/map/comet/edit/downloads', ['_form' => 'downloads', 'downloads' => self::payload([
            ['kind' => 'url', 'value' => 'https://other.example.test/comet.sd7', 'asset' => '', 'filename' => 'comet.sd7'],
            ['kind' => 'url', 'value' => 'https://maps.example.test/comet.sd7', 'asset' => '', 'filename' => 'comet.sd7'],
        ])])->assertSessionHas('toggle', ['form' => 'downloads', 'ok' => true, 'message' => 'Downloads saved.']);

        $this->assertSame(
            ['https://other.example.test/comet.sd7' => null, 'https://maps.example.test/comet.sd7' => $hash],
            DB::table('map_download_source')->where('map_id', self::MAP_ID)->orderBy('sort_order')->pluck('sha256', 'value')->all(),
        );
    }

    public function test_a_rapid_source_is_refused_naming_the_row_and_nothing_is_written(): void
    {
        $this->visitorOwnsTheMap();
        $before = $this->sources();

        $this->signedIn()->post('/map/comet/edit/downloads', ['_form' => 'downloads', 'downloads' => self::payload([
            ['kind' => 'url', 'value' => 'https://maps.example.test/comet.sd7', 'filename' => 'comet.sd7'],
            ['kind' => 'rapid', 'value' => 'comet:stable'],
        ])])->assertSessionHas('toggle', ['form' => 'downloads', 'ok' => false, 'message' => 'Source 2: Pick how the map is downloaded.']);

        $this->assertSame($before, $this->sources());
    }

    public function test_somebody_who_cannot_edit_is_refused_and_nothing_is_written(): void
    {
        $before = $this->sources();

        $this->signedIn()->post('/map/comet/edit/downloads', ['_form' => 'downloads', 'downloads' => '[]'])
            ->assertSessionHas('toggle', ['form' => 'downloads', 'ok' => false, 'message' => MapEdits::DOWNLOADS_MESSAGES['notAllowed']]);

        $this->assertSame($before, $this->sources());
    }

    // Deciding.

    private function openRequest(array $row): string
    {
        DB::table('map_ownership_request')->insert($row + [
            'requested_by' => self::REQUESTER, 'requested_by_name' => 'Requester', 'state' => 'open', 'created_at' => '2026-10-01 10:00:00.000000',
        ]);

        return (string) DB::table('map_ownership_request')->max('id');
    }

    public function test_approving_an_author_request_makes_the_requester_its_owner(): void
    {
        $id = $this->openRequest(['author_key' => 'beherith']);

        $this->signedIn('granted')->post('/moderation/ownership/decide', ['kind' => 'author', 'request_id' => $id, 'approve' => 'true'])->assertRedirect('/moderation/ownership');

        $request = DB::table('map_ownership_request')->where('id', $id)->first();
        $this->assertSame(['approved', self::VISITOR], [$request->state, $request->decided_by]);
        $this->assertSame([self::REQUESTER], DB::table('author_owner')->where('key', 'beherith')->pluck('user_id')->all());
    }

    public function test_the_moderator_is_told_when_approval_does_not_move_ownership(): void
    {
        $id = $this->openRequest(['author_key' => 'beherith']);
        $this->failQueriesOn('author_owner');

        $this->signedIn('granted')->post('/moderation/ownership/decide', ['kind' => 'author', 'request_id' => $id, 'approve' => 'true'])
            ->assertRedirect('/moderation/ownership')
            ->assertSessionHas('ownershipError', OwnershipRequests::NOT_MOVED);
    }

    public function test_approving_a_map_request_sets_the_map_owner(): void
    {
        $id = $this->openRequest(['map_id' => self::MAP_ID]);

        $this->signedIn('granted')->post('/moderation/ownership/decide', ['kind' => 'map', 'request_id' => $id, 'approve' => 'true']);

        $this->assertSame(self::REQUESTER, DB::table('map')->where('id', self::MAP_ID)->value('owner_user_id'));
        $this->assertSame('approved', DB::table('map_ownership_request')->where('id', $id)->value('state'));
    }

    public function test_a_non_moderator_decides_nothing(): void
    {
        $id = $this->openRequest(['map_id' => self::MAP_ID]);

        $this->signedIn()->post('/moderation/ownership/decide', ['kind' => 'map', 'request_id' => $id, 'approve' => 'true']);

        $this->assertNull(DB::table('map')->where('id', self::MAP_ID)->value('owner_user_id'));
        $this->assertSame('open', DB::table('map_ownership_request')->where('id', $id)->value('state'));
    }

    // Parsing.

    public function test_the_map_kinds_refuse_rapid_and_the_game_kinds_still_take_it(): void
    {
        $rapid = json_encode([['kind' => 'rapid', 'value' => 'comet:stable']]);
        $this->assertSame(['ok' => false, 'message' => 'Source 1: Pick how the map is downloaded.'], Download::parseDownloads($rapid, MapEdits::KINDS, 'map'));
        $this->assertTrue(Download::parseDownloads($rapid)['ok']);
    }
}
