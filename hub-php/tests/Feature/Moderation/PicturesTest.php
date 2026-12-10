<?php

namespace Tests\Feature\Moderation;

use App\Domain\Assets\StagedObjects;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\SeedsModerationRows;

/**
 * The contact sheet, its writes and the moderator picture route. Ported from
 * `app/moderation/assets/[id]/route.test.ts`, with the actions in
 * `app/moderation/assets/actions.ts` and `app/moderation/trail/actions.ts`.
 */
class PicturesTest extends ModerationTestCase
{
    use SeedsModerationRows;

    private const ID = '0f8fad5b-d9cb-469f-a165-70867728950e';

    private const OTHER = '0f8fad5b-d9cb-469f-a165-70867728950f';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('staged');
        $this->grantCapability();
    }

    /** One asset row, with its staged bytes when it is on the staging tier and `$bytes` is given. */
    private function row(array $over, ?string $bytes = 'hello'): void
    {
        $this->moderationAsset(self::ID, $over);
        if ($bytes !== null && ($over['tier'] ?? 'bucket') === 'bucket') {
            StagedObjects::upload($over['path'], $bytes, 'image/webp', false);
        }
    }

    public function test_a_moderator_asking_for_a_row_that_does_not_exist_gets_404(): void
    {
        $this->signedIn()->get('/moderation/assets/'.self::ID)->assertNotFound();
    }

    public function test_somebody_who_is_not_a_moderator_gets_404_for_a_row_that_exists(): void
    {
        DB::table('user_capability')->delete();
        $this->row(['path' => 'units/bar/buildpic/abc.webp', 'tier' => 'bucket', 'mime' => 'image/webp']);

        $this->signedIn()->get('/moderation/assets/'.self::ID)->assertNotFound();
    }

    public function test_a_bucket_row_is_served_to_a_moderator_with_the_security_headers(): void
    {
        $this->row(['path' => 'units/bar/buildpic/abc.webp', 'tier' => 'bucket', 'mime' => 'image/webp']);

        $response = $this->signedIn()->get('/moderation/assets/'.self::ID);

        $response->assertOk();
        $this->assertSame('hello', $response->getContent());
        $response->assertHeader('Content-Type', 'image/webp');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=300', $response->headers->get('Cache-Control'));
    }

    public function test_a_static_row_is_fetched_from_its_durable_tier_url_with_the_same_headers(): void
    {
        Http::fake(['https://tomjn.github.io/coilbox-assets/units/bar/abc.webp' => Http::response('durable bytes', 200)]);
        $this->row(['path' => 'units/bar/abc.webp', 'tier' => 'static', 'mime' => 'image/webp']);

        $response = $this->signedIn()->get('/moderation/assets/'.self::ID);

        $response->assertOk();
        $this->assertSame('durable bytes', $response->getContent());
        $response->assertHeader('Content-Type', 'image/webp');
        $response->assertHeader('Content-Security-Policy', "default-src 'none'; sandbox");
    }

    public function test_a_row_whose_declared_mime_the_hub_does_not_store_falls_back_to_octet_stream(): void
    {
        $this->row(['path' => 'x.webp', 'tier' => 'bucket', 'mime' => 'text/html']);

        $this->signedIn()->get('/moderation/assets/'.self::ID)->assertHeader('Content-Type', 'application/octet-stream');
    }

    public function test_a_bucket_row_with_no_object_is_a_missing_row(): void
    {
        $this->row(['path' => 'gone.webp', 'tier' => 'bucket', 'mime' => 'image/webp'], bytes: null);

        $this->signedIn()->get('/moderation/assets/'.self::ID)->assertNotFound();
    }

    public function test_a_durable_tier_that_does_not_answer_is_a_clean_502(): void
    {
        Http::fake(['https://tomjn.github.io/*' => Http::response('down', 503)]);
        $this->row(['path' => 'units/bar/abc.webp', 'tier' => 'static', 'mime' => 'image/webp']);

        $response = $this->signedIn()->get('/moderation/assets/'.self::ID);
        $response->assertStatus(502);
        $this->assertSame('', $response->getContent());
    }

    public function test_approving_approves_the_ticked_ids_as_the_moderator_and_drops_anything_else(): void
    {
        $this->moderationAsset(self::ID, ['unit_name' => 'armsolar']);
        $this->moderationAsset(self::OTHER, ['unit_name' => 'armwin']);
        $this->moderationAsset('0f8fad5b-d9cb-469f-a165-708677289510', ['unit_name' => 'armuntouched']);

        $this->signedIn()->post('/moderation/assets/approve', ['asset' => [self::ID, self::OTHER, self::ID, 'id.neq.null']])
            ->assertRedirect('/moderation/assets');

        foreach ([self::ID, self::OTHER] as $id) {
            $row = DB::table('asset')->find($id);
            $this->assertSame(['approved', 'moderator'], [$row->moderation, $row->approval_source]);
        }
        $this->assertSame('pending', DB::table('asset')->where('unit_name', 'armuntouched')->value('moderation'));
        $this->assertSame(2, DB::table('asset_event')->where('action', 'approved')->where('actor', self::MODERATOR)->count());
    }

    public function test_a_rejection_says_which_kind(): void
    {
        $this->moderationAsset(self::ID);

        $this->signedIn()->post('/moderation/assets/reject', ['asset' => self::ID, 'kind' => 'safety']);

        $row = DB::table('asset')->find(self::ID);
        $this->assertSame(['rejected', 'safety'], [$row->moderation, $row->rejection_kind]);
    }

    public function test_approving_says_how_many_moved(): void
    {
        $this->moderationAsset(self::ID, ['unit_name' => 'armsolar']);
        $this->moderationAsset(self::OTHER, ['unit_name' => 'armwin', 'moderation' => 'approved']);

        $this->signedIn()->post('/moderation/assets/approve', ['asset' => [self::ID, self::OTHER]])
            ->assertSessionHas('picturesState', ['ok' => true, 'message' => 'Approved 1 picture. The rest had already been decided.']);
    }

    public function test_approving_nothing_ticked_says_so_and_changes_nothing(): void
    {
        $this->moderationAsset(self::ID);

        $this->signedIn()->post('/moderation/assets/approve', [])
            ->assertSessionHas('picturesState', ['ok' => false, 'message' => 'Nothing was ticked, so nothing was approved.']);
        $this->assertSame('pending', DB::table('asset')->find(self::ID)->moderation);
    }

    public function test_an_editorial_rejection_names_the_picture_and_offers_to_put_it_back(): void
    {
        $this->moderationAsset(self::ID);

        $this->signedIn()->post('/moderation/assets/reject', ['asset' => self::ID, 'kind' => 'editorial'])
            ->assertSessionHas('picturesState', ['ok' => true, 'message' => 'Rejected armsolar bar buildpic.', 'undo' => self::ID]);
    }

    public function test_an_unsafe_rejection_says_it_is_final_and_offers_no_undo(): void
    {
        $this->moderationAsset(self::ID);

        $this->signedIn()->post('/moderation/assets/reject', ['asset' => self::ID, 'kind' => 'safety'])
            ->assertSessionHas('picturesState', ['ok' => true, 'message' => 'Marked armsolar bar buildpic as unsafe. This is final.']);
    }

    public function test_a_rejection_that_did_not_land_says_so(): void
    {
        $this->moderationAsset(self::ID, ['moderation' => 'rejected', 'rejection_kind' => 'safety']);

        $this->signedIn()->post('/moderation/assets/reject', ['asset' => self::ID, 'kind' => 'editorial'])
            ->assertSessionHas('picturesState', fn (array $state) => $state['ok'] === false);
        $this->assertSame('safety', DB::table('asset')->find(self::ID)->rejection_kind);
    }

    public function test_the_contact_sheet_draws_the_undo_after_a_rejection(): void
    {
        $html = $this->signedIn()->withSession(['picturesState' => ['ok' => true, 'message' => 'Rejected armsolar.', 'undo' => self::ID]])
            ->get('/moderation/assets')->assertOk()->getContent();

        $this->assertStringContainsString('Rejected armsolar.', $html);
        $this->assertMatchesRegularExpression('#action="/moderation/trail/return">.*?name="asset" value="'.self::ID.'"[^>]*>Put it back</button>#s', $html);
    }

    public function test_a_rejection_of_a_kind_nobody_knows_is_dropped_rather_than_guessed(): void
    {
        $this->moderationAsset(self::ID);

        $this->signedIn()->post('/moderation/assets/reject', ['asset' => self::ID, 'kind' => 'unrecorded']);

        $this->assertSame('pending', DB::table('asset')->find(self::ID)->moderation);
    }

    public function test_looked_at_clears_the_entry_and_records_who_did_it(): void
    {
        $this->moderationAsset(self::ID, ['moderation' => 'approved', 'uploaded_by' => self::OTHER]);
        DB::table('asset_source_conflict')->insert(['id' => 7, 'asset_id' => self::ID, 'source_archive' => 'bar_1.2.sdz', 'held_source_hash' => 'h', 'reported_source_hash' => 'r', 'at' => '2026-10-01 00:00:00.000000']);

        $this->signedIn()->post('/moderation/assets/acknowledge', ['conflict' => '7']);

        $conflict = DB::table('asset_source_conflict')->find(7);
        $this->assertSame(self::MODERATOR, $conflict->acknowledged_by);
        $this->assertNotNull($conflict->acknowledged_at);
        $this->assertSame(1, DB::table('asset_event')->where('action', 'conflict_acknowledged')->where('actor', self::MODERATOR)->count());
    }

    public function test_returning_to_the_queue_puts_an_editorial_rejection_back_as_the_moderator(): void
    {
        // Recently rejected, so its staged bytes are still held.
        $this->moderationAsset(self::ID, ['moderation' => 'rejected', 'rejection_kind' => 'editorial', 'updated_at' => now()->format('Y-m-d H:i:s.u')]);

        $this->signedIn()->post('/moderation/trail/return', ['asset' => self::ID])->assertRedirect('/moderation/trail');

        $row = DB::table('asset')->find(self::ID);
        $this->assertSame(['pending', null], [$row->moderation, $row->rejection_kind]);
        $this->assertSame(1, DB::table('asset_event')->where('action', 'returned')->where('actor', self::MODERATOR)->count());
    }

    public function test_the_contact_sheet_draws_each_tile_and_leaves_a_flagged_one_unticked(): void
    {
        $this->moderationAsset(self::ID, ['unit_name' => 'armsolar', 'seen_at' => '2026-09-01 00:00:00.000000']);
        $this->moderationAsset(self::OTHER, ['unit_name' => 'armwin', 'seen_at' => '2026-09-01 00:00:01.000000']);
        DB::table('asset_source_conflict')->insert(['asset_id' => self::OTHER, 'source_archive' => 'bar_1.2.sdz', 'held_source_hash' => 'h', 'reported_source_hash' => 'r', 'at' => '2026-10-01 00:00:00.000000']);
        for ($i = 0; $i < 239; $i++) {
            $this->moderationAsset(sprintf('0f8fad5b-d9cb-469f-a165-%012d', $i), ['unit_name' => 'unit'.$i]);
        }

        $html = $this->signedIn()->get('/moderation/assets')->assertOk()->getContent();

        $this->assertStringContainsString('The 240 oldest of 241 waiting.', $html);
        $this->assertStringContainsString('src="/moderation/assets/'.self::ID.'"', $html);
        $this->assertMatchesRegularExpression('/value="'.self::ID.'"\s+checked/', $html);
        $this->assertDoesNotMatchRegularExpression('/value="'.self::OTHER.'"\s+checked/', $html);
        $this->assertStringContainsString('Same archive, different bytes', $html);
        $this->assertStringContainsString('uploaded, 20 kB', $html);
        $this->assertStringNotContainsString('units/bar/buildpic/abc.webp', $html, 'the queue must never show the path of an unreviewed object');
    }

    public function test_an_empty_queue_says_nothing_is_waiting(): void
    {
        $html = $this->signedIn()->get('/moderation/assets')->assertOk()->getContent();

        $this->assertStringContainsString('Nothing waiting.', $html);
        $this->assertStringNotContainsString('could not be read', $html);
    }

    public function test_putting_back_a_picture_that_could_not_be_put_back_does_not_guess_why(): void
    {
        $this->moderationAsset(self::ID, ['moderation' => 'approved']);

        $this->signedIn()->post('/moderation/trail/return', ['asset' => self::ID])
            ->assertSessionHas('picturesState', ['ok' => false, 'message' => 'That picture could not be put back. It may be a safety rejection, which is final, or no longer rejected, or the hub could not save it.']);
    }

    public function test_a_safety_rejection_is_not_put_back(): void
    {
        $this->moderationAsset(self::ID, ['moderation' => 'rejected', 'rejection_kind' => 'safety']);

        $this->signedIn()->post('/moderation/trail/return', ['asset' => self::ID])
            ->assertSessionHas('picturesState', fn (array $state) => $state['ok'] === false);
        $this->assertSame('rejected', DB::table('asset')->find(self::ID)->moderation);
    }

    public function test_the_contact_sheet_lists_disagreements_on_pictures_already_approved(): void
    {
        $this->moderationAsset(self::ID, ['unit_name' => 'armsolar', 'moderation' => 'approved']);
        DB::table('asset_source_conflict')->insert(['id' => 7, 'asset_id' => self::ID, 'source_archive' => 'bar_1.2.sdz', 'held_source_hash' => 'h', 'reported_source_hash' => 'r', 'at' => '2026-10-01 00:00:00.000000']);

        $html = $this->signedIn()->get('/moderation/assets')->assertOk()->getContent();

        $this->assertStringContainsString('Nothing waiting.', $html);
        $this->assertStringContainsString('Approved pictures with a source disagreement', $html);
        $this->assertStringContainsString('One entry.', $html);
        $this->assertStringContainsString('name="conflict" value="7"', $html);
    }
}
