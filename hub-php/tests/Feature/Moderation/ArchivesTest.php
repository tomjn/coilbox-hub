<?php

namespace Tests\Feature\Moderation;

use App\Domain\Mirrors\B64;
use App\Domain\Mirrors\Removal;
use App\Support\HubCache;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\Concerns\SeedsModerationRows;

/** `/account/uploads` and `/moderation/archives`, uploads to hub mirrors and their removal. */
class ArchivesTest extends ModerationTestCase
{
    use SeedsGameCatalogue;
    use SeedsModerationRows;

    private const ARCHIVE = '22222222-0000-4000-8000-000000000001';

    private const UPLOADER = 'a1111111-0000-4000-8000-000000000001';

    /** Whether a value cached under the maps and games tags before $act is still served after it. */
    private function cachedPagesSurvive(callable $act): bool
    {
        HubCache::remember('maps:test', [HubCache::MAPS], 60, fn () => 'before');
        HubCache::remember('games:test', [HubCache::GAMES], 60, fn () => 'before');
        $act();

        return HubCache::remember('maps:test', [HubCache::MAPS], 60, fn () => 'after') === 'before'
            && HubCache::remember('games:test', [HubCache::GAMES], 60, fn () => 'after') === 'before';
    }

    /** A listed map archive, uploaded by `$uploader`. */
    private function comet(?string $uploader = self::MODERATOR, array $over = []): void
    {
        $this->moderationArchive(self::ARCHIVE, $over + [
            'filename' => 'Comet Catcher.sd7', 'filename_lower' => 'comet catcher.sd7', 'internal_name' => 'Comet Catcher',
            'version' => '1.0', 'author' => 'Someone', 'uploader' => $uploader, 'listed_at' => '2026-11-17 12:00:00.000000',
        ]);
    }

    // ## Your uploads

    public function test_a_signed_out_visitor_is_sent_to_sign_in(): void
    {
        $this->comet();

        $this->get('/account/uploads')->assertRedirect('/publish');
        $this->post('/account/uploads/withdraw', ['archive_id' => self::ARCHIVE])->assertRedirect('/publish');
        $this->assertSame('listed', DB::table('archive')->find(self::ARCHIVE)->state);
    }

    public function test_the_uploads_page_lists_each_upload_and_offers_withdraw_on_listed_ones(): void
    {
        $this->seedCatalogue();
        $this->comet();
        DB::table('game')->where('id', self::GAME)->update(['owner_user_id' => self::MODERATOR]);
        $this->moderationArchive('22222222-0000-4000-8000-000000000002', [
            'filename' => 'old.sdz', 'filename_lower' => 'old.sdz', 'kind' => 'game', 'state' => 'removed', 'internal_name' => 'Old Game 1', 'version' => '1',
            'created_at' => '2026-11-16 12:00:00.000000', 'listed_at' => null, 'removed_at' => '2026-11-17 12:00:00.000000', 'removal_reason' => 'rights',
            'uploader' => self::UPLOADER, 'game_id' => self::GAME,
        ]);

        $this->signedIn()->get('/account/uploads')
            ->assertOk()
            ->assertSeeInOrder(['<summary', 'Withdraw<span class="sr-only"> Comet Catcher.sd7</span>', 'You cannot undo this.', 'Withdraw Comet Catcher.sd7</button>'], false)
            ->assertSee('Map: Comet Catcher, version 1.0.')
            ->assertSee(e(Removal::LABELS['rights']).', <time', false)
            ->assertSee('</time>.</p>', false)
            ->assertSee('Cancel<span class="sr-only"> withdrawing Comet Catcher.sd7</span>', false)
            ->assertSee('Somebody else uploaded this to a game you own.')
            ->assertDontSee('Withdraw old.sdz');
    }

    public function test_with_no_uploads_the_page_says_where_uploads_come_from(): void
    {
        $this->signedIn()->get('/account/uploads')
            ->assertOk()
            ->assertSee('open its page in Coilbox and upload it from there')
            ->assertSee('href="'.config('hub.coilbox_url').'"', false);
    }

    public function test_withdrawing_says_withdrawn_says_so_and_drops_cached_pages(): void
    {
        $this->comet();

        $this->assertFalse($this->cachedPagesSurvive(function () {
            $this->signedIn()->post('/account/uploads/withdraw', ['archive_id' => self::ARCHIVE])
                ->assertRedirect('/account/uploads')
                ->assertSessionHas('uploadsState', ['ok' => true, 'message' => 'Removed. The hub stopped linking it, and mirrors delete it on their next sync.']);
        }));

        $archive = DB::table('archive')->find(self::ARCHIVE);
        $this->assertSame(['removed', 'withdrawn', null, self::MODERATOR], [$archive->state, $archive->removal_reason, $archive->removal_note, $archive->removed_by]);
    }

    public function test_a_refused_withdrawal_says_why_and_keeps_cached_pages(): void
    {
        $this->comet(self::UPLOADER);

        $this->assertTrue($this->cachedPagesSurvive(function () {
            $this->signedIn()->post('/account/uploads/withdraw', ['archive_id' => self::ARCHIVE])
                ->assertSessionHas('uploadsState', ['ok' => false, 'message' => 'You cannot remove this archive.']);
        }));
        $this->assertSame('listed', DB::table('archive')->find(self::ARCHIVE)->state);
    }

    // ## Moderation

    public function test_a_stranger_gets_404_on_the_moderation_page(): void
    {
        $this->signedIn()->get('/moderation/archives')->assertNotFound();
    }

    public function test_the_moderation_page_shows_reports_beside_the_hub_facts_and_recent_uploads(): void
    {
        $this->grantCapability();
        $this->moderationMirror('jj-darkstars', ['name' => 'jj.darkstars.co.uk', 'base_url' => 'https://jj.darkstars.co.uk']);
        DB::table('profile')->insert(['user_id' => self::UPLOADER, 'display_name' => 'Uploader One', 'created_at' => '2026-10-01 00:00:00.000000', 'updated_at' => '2026-10-01 00:00:00.000000']);
        $this->comet(self::UPLOADER);
        $this->moderationCopy(self::ARCHIVE, 'jj-darkstars');
        DB::table('archive_mismatch')->insert(['archive_id' => self::ARCHIVE, 'found' => '{"internal_name":"Not Comet"}', 'created_at' => '2026-11-17 13:00:00.000000']);
        $this->moderationMap('aaaaaaaa-0000-4000-8000-0000000000a1', 'Newer', 'newer');
        $this->moderationArchive('22222222-0000-4000-8000-000000000009', [
            'filename' => 'Newer.sd7', 'filename_lower' => 'newer.sd7', 'internal_name' => 'Newer', 'version' => '1.0', 'listed_at' => '2026-11-18 12:00:00.000000',
        ]);

        $this->signedIn()->get('/moderation/archives')
            ->assertOk()
            ->assertSee('Map: Comet Catcher, version 1.0', false)
            ->assertSee('Uploaded by <a href="/profile/'.self::UPLOADER.'" class="text-neutral-300 underline underline-offset-4 hover:text-neutral-100 active:text-neutral-100">Uploader One</a>', false)
            ->assertSee('Uploaded by an account that has since been deleted')
            ->assertSee('<a href="/map/newer" class="text-neutral-300 underline underline-offset-4 hover:text-neutral-100 active:text-neutral-100">Newer</a>, version 1.0', false)
            ->assertSee('Not Comet')
            ->assertSee('Download from jj.darkstars.co.uk')
            ->assertSee('https://jj.darkstars.co.uk/maps/Comet%20Catcher.sd7', false)
            ->assertSee('Dismiss the reports')
            ->assertSee('Remove it for good<span class="sr-only">, Newer.sd7</span>', false)
            ->assertSee('No healthy mirror holds a copy right now.')
            ->assertSee(Removal::MODERATOR_REASONS['other']);
    }

    public function test_a_search_lists_only_uploads_whose_file_name_holds_it(): void
    {
        $this->grantCapability();
        $this->comet();
        $this->moderationArchive('22222222-0000-4000-8000-000000000009', ['filename' => 'Newer.sd7', 'filename_lower' => 'newer.sd7', 'internal_name' => 'Newer']);

        $this->signedIn()->get('/moderation/archives?q=comet')
            ->assertOk()
            ->assertSee('Comet Catcher.sd7')
            ->assertDontSee('Newer.sd7');
    }

    public function test_a_moderator_removes_with_a_reason_and_a_note(): void
    {
        $this->grantCapability();
        $this->comet(self::UPLOADER);

        $this->signedIn()->from('/moderation/archives')
            ->post('/moderation/archives/remove', ['archive_id' => self::ARCHIVE, 'reason' => 'other', 'note' => '  Asked by the author  '])
            ->assertRedirect('/moderation/archives')
            ->assertSessionHas('archivesState.ok', true);

        $archive = DB::table('archive')->find(self::ARCHIVE);
        $this->assertSame(['removed', 'other', 'Asked by the author', self::MODERATOR], [$archive->state, $archive->removal_reason, $archive->removal_note, $archive->removed_by]);
    }

    public function test_the_moderation_page_lists_removals_newest_first_with_the_note_and_who_removed_each(): void
    {
        $this->grantCapability();
        DB::table('profile')->insert(['user_id' => self::MODERATOR, 'display_name' => 'Mod One', 'created_at' => '2026-10-01 00:00:00.000000', 'updated_at' => '2026-10-01 00:00:00.000000']);
        $this->moderationMirror('jj-darkstars');
        $this->comet(self::UPLOADER, ['state' => 'removed', 'removed_at' => '2026-11-19 12:00:00.000000', 'removal_reason' => 'rights', 'removal_note' => 'Asked by the author', 'removed_by' => self::MODERATOR]);
        $this->moderationCopy(self::ARCHIVE, 'jj-darkstars');
        $this->moderationArchive('22222222-0000-4000-8000-000000000009', [
            'filename' => 'Older.sd7', 'filename_lower' => 'older.sd7',
            'state' => 'removed', 'removed_at' => '2026-11-18 12:00:00.000000', 'removal_reason' => 'withdrawn', 'removed_by' => self::UPLOADER,
        ]);

        $this->signedIn()->get('/moderation/archives')
            ->assertOk()
            ->assertSeeInOrder([
                'Nothing has been uploaded yet.', 'id="archives-removed"',
                'Comet Catcher.sd7', Removal::LABELS['rights'], 'Asked by the author', '<a href="/profile/'.self::MODERATOR.'"', 'Mod One', '<time',
                'Older.sd7', 'Withdrawn by its uploader', 'None', 'An account with no profile name', self::UPLOADER, '<time',
            ], false)
            ->assertDontSee('Download from')
            ->assertDontSee('No healthy mirror holds a copy right now.')
            ->assertDontSee('Remove it for good');
    }

    public function test_only_moderators_see_a_removal_note(): void
    {
        $this->seedCatalogue();
        DB::table('game')->where('id', self::GAME)->update(['owner_user_id' => self::MODERATOR]);
        $this->comet(self::MODERATOR, ['game_id' => self::GAME, 'state' => 'removed', 'removed_at' => '2026-11-19 12:00:00.000000', 'removal_reason' => 'rights', 'removal_note' => 'Secret note', 'removed_by' => self::UPLOADER]);
        $keys = sodium_crypto_sign_keypair();
        config(['hub.mirrors.secret_key' => B64::encode(sodium_crypto_sign_secretkey($keys))]);

        $this->signedIn()->get('/account/uploads')->assertOk()->assertSee('Comet Catcher.sd7')->assertDontSee('Secret note')->assertDontSee(self::UPLOADER);
        $this->get('/api/v1/catalogue')->assertOk()->assertSee('Comet Catcher.sd7')->assertDontSee('Secret note')->assertDontSee(self::UPLOADER);
    }

    public function test_other_without_a_note_is_answered_with_the_database_message(): void
    {
        $this->grantCapability();
        $this->comet(self::UPLOADER);

        $this->signedIn()->from('/moderation/archives')
            ->post('/moderation/archives/remove', ['archive_id' => self::ARCHIVE, 'reason' => 'other', 'note' => ''])
            ->assertSessionHas('archivesState', ['ok' => false, 'message' => 'Say why in the note.']);
        $this->assertSame('listed', DB::table('archive')->find(self::ARCHIVE)->state);
    }

    public function test_dismissing_counts_the_reports(): void
    {
        $this->grantCapability();
        $this->comet(self::UPLOADER);
        foreach (['"a"', '"b"'] as $found) {
            DB::table('archive_mismatch')->insert(['archive_id' => self::ARCHIVE, 'found' => '{"version":'.$found.'}', 'ip' => '203.0.113.7', 'created_at' => '2026-11-17 13:00:00.000000']);
        }

        $this->signedIn()->from('/moderation/archives')
            ->post('/moderation/archives/dismiss', ['archive_id' => self::ARCHIVE])
            ->assertSessionHas('archivesState', ['ok' => true, 'message' => 'Dismissed 2 reports.']);

        $this->assertSame(2, DB::table('archive_mismatch')->where('handled_by', self::MODERATOR)->where('handled_how', 'dismissed')->whereNull('ip')->count());
    }

    public function test_a_stranger_posting_to_moderation_changes_nothing(): void
    {
        $this->comet(self::UPLOADER);
        DB::table('archive_mismatch')->insert(['archive_id' => self::ARCHIVE, 'found' => '{"version":"a"}', 'created_at' => '2026-11-17 13:00:00.000000']);

        $this->signedIn()->post('/moderation/archives/remove', ['archive_id' => self::ARCHIVE, 'reason' => 'broken']);
        $this->signedIn()->post('/moderation/archives/dismiss', ['archive_id' => self::ARCHIVE]);

        $this->assertSame('listed', DB::table('archive')->find(self::ARCHIVE)->state);
        $this->assertSame(1, DB::table('archive_mismatch')->whereNull('handled_at')->count());
    }
}
