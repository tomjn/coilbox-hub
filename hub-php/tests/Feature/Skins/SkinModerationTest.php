<?php

namespace Tests\Feature\Skins;

use App\Domain\Skins\SkinModeration;
use App\Support\HubCache;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Moderation\ModerationTestCase;

/** Reporting a skin, and a moderator removing and restoring its listing (#978). */
class SkinModerationTest extends ModerationTestCase
{
    private const SKIN = 'dddddddd-0000-4000-8000-000000000001';

    private const PAGE = '/skin/'.self::SKIN;

    private const REPORTER = 'dddddddd-0000-4000-8000-00000000000b';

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
        foreach ([self::REPORTER => 'Reporter', self::STRANGER => 'Stranger', self::MODERATOR => 'Moddy'] as $id => $name) {
            DB::table('profile')->insert(['user_id' => $id, 'display_name' => $name, 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000']);
        }
        DB::table('user_capability')->insert(['user_id' => self::MODERATOR, 'capability' => 'can_moderate', 'granted_at' => '2026-10-01 10:00:00.000000']);
    }

    private function report(string $reason, string $as = self::REPORTER): void
    {
        $this->signedInAs($as)->post(self::PAGE.'/report', ['reason' => $reason])->assertRedirect(self::PAGE.'#skin-report');
    }

    private function act(string $action, string $as = self::MODERATOR, array $with = []): void
    {
        $this->signedInAs($as)->post('/moderation/skins/'.$action, ['skin_id' => self::SKIN] + $with)->assertRedirect();
    }

    private function state(): string
    {
        return (string) DB::table('skin')->value('state');
    }

    public function test_a_signed_in_person_reports_a_skin_and_it_waits_in_the_queue(): void
    {
        $this->get(self::PAGE)->assertSee('to report this skin')->assertDontSee('Send report')->assertDontSee('Remove the listing');
        $this->signedInAs(self::REPORTER)->get(self::PAGE)->assertSee('Report this skin')->assertDontSee('Remove the listing');

        $this->report('  '.str_repeat('x', 1200).'  ');
        // A second one while that is open is dropped.
        $this->report('Again', self::STRANGER);

        $this->assertSame(1, DB::table('report')->count());
        $report = DB::table('report')->first();
        $this->assertSame(['skin', self::SKIN, self::REPORTER, str_repeat('x', 1000)], [$report->kind, $report->skin_id, $report->reporter_id, $report->reason]);
        $this->signedInAs(self::MODERATOR)->get('/moderation')->assertOk()
            ->assertSee('Skin by someone')->assertSee('Core Prime')->assertSee('href="'.self::PAGE.'"', false)->assertSee('Remove the listing');
    }

    public function test_a_report_needs_a_reason_an_account_and_a_listed_skin(): void
    {
        $this->report('   ');
        $this->get(self::PAGE)->assertSee('Say what is wrong, in a sentence or two.');
        // Spaces nobody can see are no reason either.
        $this->assertFalse(SkinModeration::report(self::REPORTER, self::SKIN, "\u{A0}\u{3000}\u{FEFF}")['ok']);
        $this->flushSession()->post(self::PAGE.'/report', ['reason' => 'Bad'])->assertRedirect('/sign-in?next='.rawurlencode(self::PAGE));
        DB::table('skin')->update(['state' => 'removed']);
        $this->signedInAs(self::REPORTER)->post(self::PAGE.'/report', ['reason' => 'Bad'])->assertNotFound();

        $this->assertSame(0, DB::table('report')->count());
    }

    public function test_removing_takes_the_listing_off_everywhere_and_upholds_its_reports(): void
    {
        $this->signedInAs(self::MODERATOR)->post(self::PAGE.'/image', ['image' => UploadedFile::fake()->createWithContent('a.png', base64_decode(self::PNG_BASE64))]);
        $picture = '/assets/skins/'.self::SKIN.'/'.hash('sha256', base64_decode(self::PNG_BASE64));
        $this->get($picture)->assertOk();
        $this->report('It asks for passwords.');
        $this->signedInAs(self::STRANGER)->post(self::PAGE.'/ownership');
        $this->get(self::PAGE.'/opengraph-image')->assertOk();
        $read = fn (string $value) => HubCache::remember('probe', [HubCache::skin(self::SKIN)], 60, fn () => $value);
        $read('before');

        $this->act('remove', with: ['from' => 'queue']);

        $this->assertSame('removed', $this->state());
        $this->assertSame('after', $read('after'));
        $report = DB::table('report')->first();
        $this->assertSame(['upheld', self::MODERATOR], [$report->outcome, $report->handled_by]);
        $this->assertSame(1, DB::table('community_point')->where('user_id', self::REPORTER)->count());
        $this->get('/moderation')->assertSee('Removed the listing. 1 report on it is upheld.')->assertSee('Restore it');
        $this->get('/moderation/ownership')->assertDontSee('Core Prime');

        $this->flushSession()->get(self::PAGE)->assertNotFound();
        $this->signedInAs(self::STRANGER)->get(self::PAGE)->assertNotFound();
        $this->get(self::PAGE.'/edit')->assertNotFound();
        $this->get(self::PAGE.'/opengraph-image')->assertNotFound();
        $this->get($picture)->assertNotFound();
        $this->get('/gallery?kind=skin')->assertDontSee('Core Prime');
        $this->get('/')->assertDontSee('Core Prime');
        $this->getJson('/api/v1/skins/'.self::SKIN)->assertNotFound();
        $this->getJson('/api/v1/items?kind=skin')->assertJsonPath('total', 0);

        $this->signedInAs(self::MODERATOR)->get(self::PAGE)->assertOk()
            ->assertSee('This listing was removed.')->assertSee('Restore the listing')->assertDontSee('Fetch now');
        // The picture is kept, so restoring brings the listing back whole.
        Storage::disk('staged')->assertExists('skins/'.self::SKIN.'/image.png');

        $this->act('restore');

        $this->assertSame('listed', $this->state());
        $this->get(self::PAGE)->assertOk()->assertSee('Restored the listing.')->assertSee('src="'.$picture.'"', false);
        $this->flushSession()->get(self::PAGE)->assertOk();
        $this->get($picture)->assertOk();
        $this->getJson('/api/v1/skins/'.self::SKIN)->assertOk();
        // As for a gallery item, the report the removal upheld is open again and its points are taken back.
        $report = DB::table('report')->first();
        $this->assertSame([null, null, null], [$report->outcome, $report->handled_by, $report->handled_at]);
        $this->assertSame(0, DB::table('community_point')->where('user_id', self::REPORTER)->count());
        $this->signedInAs(self::MODERATOR)->get('/moderation')->assertSee('Core Prime');
    }

    public function test_restoring_leaves_reports_decided_before_the_removal_alone(): void
    {
        DB::table('report')->insert([
            'id' => 'dddddddd-0000-4000-8000-0000000000a1', 'skin_id' => self::SKIN, 'kind' => 'skin', 'reason' => 'Earlier',
            'reporter_id' => self::STRANGER, 'created_at' => '2026-12-02 10:00:00.000000',
            'handled_at' => '2026-12-02 11:00:00.000000', 'handled_by' => self::MODERATOR, 'outcome' => 'dismissed',
        ]);
        $this->report('It asks for passwords.');
        $this->act('remove');
        $this->act('restore');

        $this->assertSame(['dismissed', null], DB::table('report')->orderBy('created_at')->pluck('outcome')->all());
    }

    public function test_the_trail_shows_the_removal_the_restore_and_the_report(): void
    {
        $this->report('It asks for passwords.');
        $this->act('remove');
        $this->signedInAs(self::MODERATOR)->get('/moderation/trail')->assertOk()->assertSee('Report on a skin');
        $this->act('restore');

        $this->assertSame(['removed', 'restored'], DB::table('skin_decision')->orderBy('id')->pluck('action')->all());
        // The restore reopened the report, so its decision leaves the trail.
        $this->signedInAs(self::MODERATOR)->get('/moderation/trail')->assertOk()
            ->assertSeeInOrder(['Restored', 'Skin listing', 'Removed', 'Skin listing'])
            ->assertDontSee('Report on a skin')->assertSee('by Moddy');
    }

    public function test_the_api_refuses_a_removed_repo_in_any_case(): void
    {
        $this->act('remove');

        $this->withToken($this->hubToken(self::STRANGER))->postJson('/api/v1/skins', ['repo' => 'someone/CORE-prime'])
            ->assertStatus(409)->assertJsonPath('reason', 'taken_down')->assertJsonMissingPath('skin');
        $this->assertSame(1, DB::table('skin')->count());
    }

    public function test_only_a_moderator_can_remove_or_restore(): void
    {
        $this->act('remove', self::STRANGER);
        $this->assertSame('listed', $this->state());
        $this->flushSession()->post('/moderation/skins/remove', ['skin_id' => self::SKIN])->assertRedirect();
        $this->assertSame('listed', $this->state());

        // Owning the listing is not enough.
        DB::table('skin')->update(['owner_user_id' => self::STRANGER]);
        $this->act('remove', self::STRANGER);
        $this->assertSame('listed', $this->state());

        DB::table('skin')->update(['state' => 'removed']);
        $this->act('restore', self::STRANGER);
        $this->assertSame('removed', $this->state());
        $this->get(self::PAGE)->assertNotFound();
        $this->assertSame(0, DB::table('skin_decision')->count());
    }

    public function test_a_moderator_who_has_not_entered_a_code_cannot_remove(): void
    {
        $this->requireSecondFactor();

        $this->act('remove');
        $this->assertSame('listed', $this->state());
        $this->assertSame(0, DB::table('skin_decision')->count());

        $this->signedIn('aal2')->post('/moderation/skins/remove', ['skin_id' => self::SKIN]);
        $this->assertSame('removed', $this->state());
    }

    public function test_acting_twice_records_one_decision(): void
    {
        $this->act('remove');
        $this->act('remove');

        $this->assertSame(1, DB::table('skin_decision')->count());
        $this->get(self::PAGE)->assertSee('That skin is not listed, or another moderator got there first.');
    }
}
