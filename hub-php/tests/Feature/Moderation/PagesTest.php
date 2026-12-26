<?php

namespace Tests\Feature\Moderation;

use App\Domain\Moderation\ReportQueue;
use App\Domain\Moderation\Waiting;
use App\Support\Dates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\Concerns\SeedsModerationRows;

/**
 * The reports, trail, users and stats pages rendered from seeded rows,
 * the report action, and the bar every page wears.
 */
class PagesTest extends ModerationTestCase
{
    use SeedsGameCatalogue;
    use SeedsModerationRows;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('staged');
        $this->grantCapability();
    }

    private const FEATURED = '33333333-3333-4333-8333-333333333333';

    private const ITEM = '11111111-1111-4111-8111-111111111111';

    private const ACCOUNT = '22222222-2222-4222-8222-222222222222';

    public function test_the_report_queue_shows_item_and_map_reports_and_what_is_featured(): void
    {
        $this->moderationItem(self::ITEM, ['title' => 'Turtle preset']);
        $this->moderationItem(self::ACCOUNT, ['title' => 'Gone preset', 'deleted_at' => '2026-10-04 00:00:00.000000']);
        $this->moderationItem(self::FEATURED, ['title' => 'Featured preset', 'featured_at' => '2026-10-01 00:00:00.000000']);
        $this->seedMap('aaaaaaaa-0000-4000-8000-0000000000a1', 'Comet Catcher 1.8', 'comet');
        $this->moderationReport('1', ['item_id' => self::ITEM, 'reason' => "Spam\nand more", 'created_at' => '2026-10-01 00:00:00.000000']);
        $this->moderationReport('2', ['map_id' => 'aaaaaaaa-0000-4000-8000-0000000000a1', 'kind' => 'crashes_engine', 'reason' => 'Closes on load', 'created_at' => '2026-10-02 00:00:00.000000']);
        $this->moderationReport('3', ['item_id' => self::ACCOUNT, 'reason' => 'Old', 'created_at' => '2026-10-03 00:00:00.000000']);

        $html = $this->signedIn()->get('/moderation')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Reports - Moderation - Coilbox Hub</title>', $html);
        $this->assertStringContainsString('>Crashes the engine</p>', $html);
        $this->assertStringContainsString('href="/map/comet"', $html);
        $this->assertSame(1, substr_count($html, 'Withdraw it'), 'a withdrawn item cannot be withdrawn again');
        $this->assertStringContainsString('href="/item/'.self::ACCOUNT.'/withdrawn"', $html);
        $this->assertStringContainsString('action="/item/'.self::FEATURED.'/feature"', $html);
        $this->assertStringContainsString('>Featured preset</a>', $html);
    }

    public function test_an_empty_queue_says_nothing_is_waiting(): void
    {
        $html = $this->signedIn()->get('/moderation')->assertOk()->getContent();

        $this->assertStringContainsString('Nothing waiting.', $html);
        $this->assertStringContainsString('Nothing is featured right now.', $html);
    }

    public function test_withdrawing_from_a_report_marks_it_handled_as_the_moderator(): void
    {
        $this->moderationItem(self::ITEM);
        $this->moderationReport('1', ['item_id' => self::ITEM]);

        $this->signedIn()->post('/moderation/reports', ['report_id' => '1', 'item_id' => self::ITEM, 'withdraw' => 'true'])->assertRedirect('/moderation');

        $this->assertNotNull(DB::table('item')->where('id', self::ITEM)->value('deleted_at'));
        $report = DB::table('report')->where('id', '1')->first();
        $this->assertSame([self::MODERATOR, 'upheld'], [$report->handled_by, $report->outcome]);
        $this->assertNotNull($report->handled_at);
    }

    public function test_only_a_moderator_who_has_entered_a_code_acts_on_a_report(): void
    {
        $this->moderationItem(self::ITEM);
        $this->moderationReport('1', ['item_id' => self::ITEM]);
        $this->requireSecondFactor();
        $act = fn () => $this->post('/moderation/reports', ['report_id' => '1', 'item_id' => self::ITEM, 'withdraw' => 'true'])
            ->assertRedirect('/moderation')->assertSessionMissing('reportsState');

        $act();
        $this->signedInAs(self::ACCOUNT);
        $act();
        $this->signedIn();
        $act();

        $this->assertNull(DB::table('item')->where('id', self::ITEM)->value('deleted_at'));
        $this->assertNull(DB::table('report')->where('id', '1')->value('handled_at'));

        $this->signedIn('aal2')->post('/moderation/reports', ['report_id' => '1', 'item_id' => self::ITEM, 'withdraw' => 'true']);
        $this->assertNotNull(DB::table('item')->where('id', self::ITEM)->value('deleted_at'));
    }

    public function test_reports_on_the_same_item_are_one_card_with_their_reporters(): void
    {
        $this->moderationItem(self::ITEM, ['title' => 'Turtle preset', 'author_name' => 'Ana']);
        DB::table('profile')->insert(['user_id' => self::ACCOUNT, 'display_name' => 'Reporter Rae', 'created_at' => '2026-10-01 00:00:00.000000', 'updated_at' => '2026-10-01 00:00:00.000000']);
        $this->moderationReport('1', ['item_id' => self::ITEM, 'reason' => 'Spam', 'created_at' => '2026-10-02 00:00:00.000000', 'reporter_id' => self::ACCOUNT]);
        $this->moderationReport('2', ['item_id' => self::ITEM, 'reason' => 'Rude', 'created_at' => '2026-10-01 00:00:00.000000', 'reporter_id' => null]);

        $html = $this->signedIn()->get('/moderation')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, '>Turtle preset</a>'));
        $this->assertStringContainsString('2 reports on 1 thing', $html);
        $this->assertStringContainsString('Preset by Ana', $html);
        $this->assertStringContainsString('Reporter Rae,', $html);
        $this->assertStringContainsString('An account that has closed,', $html);
        $this->assertSame(2, substr_count($html, 'name="report_id[]" value="2"'), 'withdraw and dismiss both close every report on it');
        $this->assertStringContainsString('Dismiss all 2', $html);
    }

    public function test_dismissing_reports_says_so_and_offers_an_undo(): void
    {
        $this->moderationItem(self::ITEM);
        $this->moderationReport('1', ['item_id' => self::ITEM, 'reporter_id' => self::ACCOUNT]);
        $this->moderationReport('2', ['item_id' => self::ITEM]);

        $this->signedIn()->post('/moderation/reports', ['report_id' => ['1', '2'], 'title' => 'Turtle preset', 'outcome' => 'dismissed'])
            ->assertRedirect('/moderation')
            ->assertSessionHas('reportsState', ['ok' => true, 'message' => 'Dismissed 2 reports on Turtle preset.', 'undo' => ['1', '2']]);
        foreach (['1', '2'] as $id) {
            $report = DB::table('report')->where('id', $id)->first();
            $this->assertSame(['dismissed', self::MODERATOR], [$report->outcome, $report->handled_by]);
            $this->assertNotNull($report->handled_at);
        }
        $this->assertNull(DB::table('item')->where('id', self::ITEM)->value('deleted_at'));
    }

    public function test_withdrawing_says_so_and_offers_an_undo(): void
    {
        $this->moderationItem(self::ITEM);
        $this->moderationReport('1', ['item_id' => self::ITEM, 'reporter_id' => self::MODERATOR]);

        $this->signedIn()->post('/moderation/reports', ['report_id' => ['1'], 'item_id' => self::ITEM, 'title' => 'Turtle preset', 'withdraw' => 'true'])
            ->assertSessionHas('reportsState', ['ok' => true, 'message' => 'Withdrew Turtle preset and closed 1 report.', 'undoWithdraw' => self::ITEM, 'undoTitle' => 'Turtle preset']);
    }

    public function test_only_open_reports_are_decided_and_a_stale_page_is_told_so(): void
    {
        $this->moderationItem(self::ITEM);
        $this->moderationReport('1', ['item_id' => self::ITEM, 'handled_at' => '2026-10-02 00:00:00.000000', 'handled_by' => self::ACCOUNT, 'outcome' => 'upheld']);

        $this->signedIn()->post('/moderation/reports', ['report_id' => ['1'], 'title' => 'Turtle preset', 'outcome' => 'dismissed'])
            ->assertSessionHas('reportsState', fn (array $state) => $state['ok'] === false && str_contains($state['message'], 'already decided'));
        $report = DB::table('report')->where('id', '1')->first();
        $this->assertSame(['upheld', self::ACCOUNT], [$report->outcome, $report->handled_by]);
    }

    public function test_reports_about_nothing_the_hub_holds_get_a_card_each(): void
    {
        $groups = ReportQueue::group([
            ['id' => 1, 'item_id' => null, 'map_id' => null],
            ['id' => 2, 'item_id' => null, 'map_id' => null],
            ['id' => 3, 'item_id' => self::ITEM, 'map_id' => null],
            ['id' => 4, 'item_id' => self::ITEM, 'map_id' => null],
        ]);

        $this->assertSame([[1], [2], [3, 4]], array_map(fn ($g) => array_column($g['reports'], 'id'), $groups));
    }

    /** The columns a replay row needs that this page never reads. */
    private static function replayColumns(): array
    {
        return ['uploader' => self::ACCOUNT, 'sha256' => str_repeat('b', 64), 'size' => 1, 'upload_id' => 'u1',
            'created_at' => '2026-10-01 00:00:00', 'updated_at' => '2026-10-01 00:00:00'];
    }

    public function test_removing_a_replay_takes_a_second_click(): void
    {
        DB::table('replay')->insert(['game_id' => str_repeat('a', 32), 'state' => 'listed', 'map' => 'Comet', 'game' => 'BYAR'] + self::replayColumns());
        $this->moderationReport('1', ['replay_id' => str_repeat('a', 32), 'reason' => 'Rude']);

        $html = $this->signedIn()->get('/moderation')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<details\s*>\s*<summary[^>]*>Remove the replay.*?action="/moderation/replays/remove".*?Yes, remove it</button>.*?</details>#s', $html);
    }

    public function test_undo_says_when_nothing_went_back(): void
    {
        $this->moderationReport('1', ['handled_at' => '2026-10-02 00:00:00.000000', 'handled_by' => self::ACCOUNT, 'outcome' => 'upheld']);

        $this->signedIn()->post('/moderation/reports/reopen', ['report_id' => ['1', '2']])
            ->assertSessionHas('reportsState', fn (array $state) => $state['ok'] === false && str_contains($state['message'], 'Nothing went back'));
        $this->assertNotNull(DB::table('report')->where('id', '1')->value('handled_at'));
    }

    public function test_undo_puts_only_dismissed_reports_back_in_the_queue(): void
    {
        foreach (['1', '2'] as $id) {
            $this->moderationReport($id, ['handled_at' => '2026-10-02 00:00:00.000000', 'handled_by' => self::ACCOUNT, 'outcome' => 'dismissed']);
        }
        $this->moderationReport('3', ['handled_at' => '2026-10-02 00:00:00.000000', 'handled_by' => self::ACCOUNT, 'outcome' => 'upheld']);

        $this->signedIn()->post('/moderation/reports/reopen', ['report_id' => ['1', '2', '3']])
            ->assertRedirect('/moderation')
            ->assertSessionHas('reportsState', fn (array $state) => $state['ok'] === true && str_contains($state['message'], 'Put 2 reports back in the queue'));
        foreach (['1', '2'] as $id) {
            $report = DB::table('report')->where('id', $id)->first();
            $this->assertSame([null, null, null], [$report->handled_at, $report->handled_by, $report->outcome]);
        }
        $this->assertSame('upheld', DB::table('report')->where('id', '3')->value('outcome'));
    }

    public function test_leaving_a_report_withdraws_nothing(): void
    {
        $this->moderationItem(self::ITEM);
        $this->moderationReport('1', ['item_id' => self::ITEM]);

        $this->signedIn()->post('/moderation/reports', ['report_id' => '1', 'item_id' => self::ITEM]);

        $this->assertNull(DB::table('item')->where('id', self::ITEM)->value('deleted_at'));
        $this->assertNotNull(DB::table('report')->where('id', '1')->value('handled_at'));
    }

    public function test_the_trail_names_both_rejection_kinds_and_offers_a_return_only_for_an_editorial_one(): void
    {
        $this->moderationAsset(self::ITEM, ['unit_name' => 'armsolar', 'moderation' => 'rejected', 'rejection_kind' => 'editorial', 'uploaded_by' => self::ACCOUNT]);
        $this->moderationAsset(self::ACCOUNT, ['unit_name' => 'armwin', 'moderation' => 'rejected', 'rejection_kind' => 'safety', 'uploaded_by' => self::ACCOUNT]);
        $this->moderationAsset(self::FEATURED, ['unit_name' => 'armother', 'uploaded_by' => self::FEATURED]);
        DB::table('asset_event')->insert([
            ['asset_id' => self::ACCOUNT, 'action' => 'rejected', 'rejection_kind' => 'safety', 'actor' => self::MODERATOR, 'uploader' => self::ACCOUNT,
                'uploader_display_name' => 'Zyx', 'uploader_provider_name' => 'zyx_handle', 'at' => '2026-10-02 10:00:00.000000'],
            ['asset_id' => self::FEATURED, 'action' => 'approved', 'rejection_kind' => null, 'actor' => self::FEATURED, 'uploader' => self::FEATURED,
                'uploader_display_name' => null, 'uploader_provider_name' => null, 'at' => '2026-10-03 10:00:00.000000'],
        ]);

        $html = $this->signedIn()->get('/moderation/trail?account='.self::ACCOUNT)->assertOk()->getContent();

        $this->assertStringContainsString('2 pictures this account uploaded.', $html);
        $this->assertSame(1, substr_count($html, 'Return to the queue'));
        $this->assertStringContainsString('>Final</span>', $html);
        $this->assertStringContainsString('Rejected on safety grounds, which is final', $html);
        $this->assertStringContainsString('Uploaded by Zyx, signed in as zyx_handle. Name kept after the account closed.', $html);
        $this->assertStringContainsString('2026-10-02 10:00', $html);
        $this->assertStringNotContainsString('armother', $html, "another account's decision is not in this account's trail");
    }

    public function test_an_account_that_is_not_a_uuid_shows_everything_instead(): void
    {
        $this->moderationAsset(self::ITEM, ['unit_name' => 'armsolar']);
        DB::table('asset_event')->insert(['asset_id' => self::ITEM, 'action' => 'approved', 'actor' => self::MODERATOR, 'uploader' => self::ACCOUNT, 'at' => '2026-10-02 10:00:00.000000']);

        $html = $this->signedIn()->get('/moderation/trail?account=actor.eq.x')->assertOk()->getContent();

        $this->assertStringNotContainsString('No picture decisions yet.', $html);
        $this->assertStringContainsString('armsolar', $html);
    }

    public function test_the_trail_with_no_decisions_says_so(): void
    {
        $this->signedIn()->get('/moderation/trail')->assertOk()->assertSee('No picture decisions yet.');
    }

    public function test_the_directory_lists_accounts_and_pages_forward_on_a_full_page(): void
    {
        foreach (range(0, 59) as $i) {
            $id = sprintf('%08d-0000-4000-8000-000000000000', $i);
            DB::table('auth_user')->insertOrIgnore([
                'id' => $id, 'email' => null, 'app_metadata' => '{}', 'user_metadata' => '{}', 'is_anonymous' => false,
                'created_at' => sprintf('2026-10-01 00:%02d:00.000000', 59 - $i), 'copied_at' => '2026-01-01 00:00:00.000000', 'copy_hash' => '',
            ]);
            DB::table('profile')->insert(['user_id' => $id, 'display_name' => $i === 0 ? 'Nameless' : "User {$i}", 'created_at' => '2026-10-01 00:00:00.000000', 'updated_at' => '2026-10-01 00:00:00.000000']);
        }
        $account = sprintf('%08d-0000-4000-8000-000000000000', 1);
        DB::table('user_capability')->insert([
            ['user_id' => $account, 'capability' => 'can_moderate', 'granted_at' => '2026-01-01 00:00:00.000000'],
            ['user_id' => $account, 'capability' => 'can_mystery', 'granted_at' => '2026-01-01 00:00:00.000000'],
        ]);

        $html = $this->signedIn()->get('/moderation/users?q=+user+')->assertOk()->getContent();

        $this->assertStringContainsString('href="/profile/User%201"', $html);
        $this->assertStringContainsString('moderator, can_mystery', $html);
        $this->assertStringNotContainsString('Nameless', $html, 'the search leaves out accounts it does not match');
        $this->assertStringContainsString('href="/moderation/users?q=user&amp;page=2"', $html);
        $this->assertSame(50, substr_count($html, 'href="/profile/User'));
    }

    #[DataProvider('literalSearches')]
    public function test_an_account_search_takes_wildcard_characters_literally(string $term, string $found, string $leftOut): void
    {
        foreach ([$found, $leftOut] as $i => $name) {
            $id = sprintf('%08d-0000-4000-8000-000000000000', $i + 1);
            DB::table('auth_user')->insert([
                'id' => $id, 'email' => null, 'app_metadata' => '{}', 'user_metadata' => '{}', 'is_anonymous' => false,
                'created_at' => '2026-10-01 00:00:00.000000', 'copied_at' => '2026-01-01 00:00:00.000000', 'copy_hash' => '',
            ]);
            DB::table('profile')->insert(['user_id' => $id, 'display_name' => $name, 'created_at' => '2026-10-01 00:00:00.000000', 'updated_at' => '2026-10-01 00:00:00.000000']);
        }

        $this->signedIn()->get('/moderation/users?q='.urlencode($term))->assertOk()
            ->assertSeeText($found)->assertDontSeeText($leftOut);
    }

    public static function literalSearches(): array
    {
        return [
            'underscore' => ['A_B', 'xa_by', 'xaxby'],
            'percent' => ['%', '100% Rae', 'Plain Ana'],
            'backslash' => ['a\\b', 'za\\bz', 'zabz'],
        ];
    }

    public function test_an_account_with_no_name_shows_as_unknown_with_no_profile_link(): void
    {
        $html = $this->signedIn()->get('/moderation/users')->assertOk()->getContent();

        $this->assertStringContainsString('Unknown', $html);
        $this->assertStringNotContainsString('href="/profile/'.self::MODERATOR.'"', $html);
    }

    public function test_the_stats_page_shows_counted_meters_and_no_figure_for_the_dashboards(): void
    {
        $this->moderationAsset('aaaaaaaa-0000-4000-8000-000000000001', ['unit_name' => 'a1', 'variant' => 'render:0', 'tier' => 'static', 'bytes' => 1024, 'moderation' => 'approved']);
        $this->moderationAsset('aaaaaaaa-0000-4000-8000-000000000002', ['unit_name' => 'a2', 'variant' => 'render:0', 'tier' => 'static', 'bytes' => 1024, 'moderation' => 'approved']);
        $this->moderationAsset('aaaaaaaa-0000-4000-8000-000000000003', ['unit_name' => null, 'map_name' => 'Comet', 'game' => null, 'variant' => 'minimap', 'tier' => 'static', 'bytes' => 1024, 'moderation' => 'approved']);
        // Approved, on the staging tier and long past its hold, so the job is due to move it and has not.
        $this->moderationAsset('aaaaaaaa-0000-4000-8000-000000000004', ['unit_name' => 'a4', 'path' => 'staged/big.webp', 'bytes' => 4000, 'moderation' => 'approved', 'updated_at' => '2026-01-01 00:00:00.000000']);
        DB::table('staged_object')->insert([
            ['path' => 'staged/big.webp', 'bytes' => 805306368, 'mime' => 'image/webp', 'created_at' => '2026-09-01 08:00:00.000000', 'updated_at' => '2026-09-01 08:00:00.000000'],
            ['path' => 'staged/orphan.webp', 'bytes' => 1536, 'mime' => 'image/webp', 'created_at' => '2026-09-16 08:00:00.000000', 'updated_at' => '2026-09-16 08:00:00.000000'],
        ]);
        DB::table('staged_object_deletion')->insert(['path' => 'staged/stuck.webp', 'reserved_at' => '2026-01-01 00:00:00.000000']);

        $html = $this->signedIn()->get('/ops')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Stats - Moderation - Coilbox Hub</title>', $html);
        $this->assertStringContainsString('Droplet disk', $html);
        $this->assertLessThan(strpos($html, 'id="promotion"'), strpos($html, 'id="usage"'), 'usage comes first');
        $this->assertMatchesRegularExpression('/aria-label="Moderation".*?>Reports<.*?>Stats<.*?>Pictures</s', $html);
        $this->assertStringContainsString('Staged pictures are 768.0 MiB of it', $html);
        $this->assertStringContainsString('counted from the database', $html);
        $this->assertStringContainsString('which is longer than one daily run', $html);
        $this->assertStringContainsString('Reserved for deletion more than 60 minutes ago', $html);
        $this->assertStringContainsString('1.5 KiB', $html);
        $this->assertStringContainsString('16 Sept 2026', $html);
        $this->assertStringContainsString('>render</td>', $html);
        $this->assertStringContainsString('>never</dd>', $html);
    }

    public function test_a_backlog_the_job_is_still_moving_is_not_reported_as_a_stalled_job(): void
    {
        $this->moderationAsset('aaaaaaaa-0000-4000-8000-000000000004', ['unit_name' => 'a4', 'moderation' => 'approved', 'updated_at' => '2026-01-01 00:00:00.000000']);
        $this->moderationAsset('aaaaaaaa-0000-4000-8000-000000000005', ['unit_name' => 'a5', 'tier' => 'static', 'moderation' => 'approved', 'promoted_at' => now()->subHours(2)->format('Y-m-d H:i:s.u')]);

        $html = $this->signedIn()->get('/ops')->assertOk()->getContent();

        $this->assertStringNotContainsString('which is longer than one daily run', $html);
        $this->assertStringContainsString('The job is still promoting, so this is a backlog rather than a stopped job.', $html);
    }

    public function test_the_stats_page_shows_usage_and_downloads(): void
    {
        $today = now()->toDateString();
        DB::table('app_usage')->insert([
            ['period' => 'day', 'period_start' => $today, 'version' => '1.35.0', 'count' => 4],
            ['period' => 'week', 'period_start' => now()->startOfWeek()->toDateString(), 'version' => '1.35.0', 'count' => 7],
        ]);
        DB::table('download_day')->insert(['kind' => 'map', 'target_id' => '00000000-0000-4000-8000-000000000001', 'day' => $today, 'count' => 3]);

        $html = $this->signedIn()->get('/ops')->assertOk()->getContent();

        foreach (['Usage', 'Users this week', 'Users today', '1.35.0', 'Weekly users', 'Daily users', 'Daily downloads', 'Weekly downloads'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
        $this->assertStringContainsString('<section class="flex flex-col gap-4" aria-labelledby="usage">', $html);
        $this->assertStringContainsString('1.35.0 7', $html);
        $this->assertStringContainsString('map 3', $html);
        $this->assertStringContainsString(Dates::format($today), $html);
        $this->assertStringNotContainsString('No usage reports yet.', $html);
    }

    public function test_the_download_charts_show_widget_and_skin_installs_in_their_own_colours(): void
    {
        $today = now()->toDateString();
        foreach (['game' => 1, 'map' => 2, 'item' => 3, 'engine' => 4, 'widget' => 5, 'skin' => 6] as $kind => $count) {
            DB::table('download_day')->insert(['kind' => $kind, 'target_id' => '00000000-0000-4000-8000-00000000000'.$count, 'day' => $today, 'count' => $count]);
        }

        $html = $this->signedIn()->get('/ops')->assertOk()->getContent();

        $colours = [];
        foreach (['game 1', 'map 2', 'item 3', 'engine 4', 'widget 5', 'skin 6'] as $text) {
            // Once in the daily chart and once in the weekly one.
            preg_match_all('/background: (#[0-9a-f]{6})"[^>]*><\/span>\s*<span class="tabular-nums">'.preg_quote($text).'</', $html, $found);
            $this->assertCount(2, $found[1], "{$text} is in both download charts");
            $this->assertCount(1, array_unique($found[1]), "{$text} keeps one colour");
            $colours[] = $found[1][0];
        }
        $this->assertCount(6, array_unique($colours), 'every kind has its own colour');
    }

    public function test_a_version_has_the_same_colour_in_the_weekly_and_daily_charts(): void
    {
        $today = now()->toDateString();
        $monday = now()->startOfWeek()->toDateString();
        DB::table('app_usage')->insert([
            ['period' => 'week', 'period_start' => $monday, 'version' => '1.34.0', 'count' => 5],
            ['period' => 'week', 'period_start' => $monday, 'version' => '1.35.0', 'count' => 3],
            ['period' => 'day', 'period_start' => $today, 'version' => '1.34.0', 'count' => 1],
            ['period' => 'day', 'period_start' => $today, 'version' => '1.35.0', 'count' => 9],
        ]);

        $html = $this->signedIn()->get('/ops')->assertOk()->getContent();

        foreach (['1.34.0', '1.35.0'] as $version) {
            preg_match_all('/background: (#[0-9a-f]{6})"[^>]*><\/span>\s*<span class="tabular-nums">'.preg_quote($version).' \d/', $html, $found);
            $this->assertCount(2, $found[1], "{$version} is in both charts");
            $this->assertSame(1, count(array_unique($found[1])), "{$version} keeps one colour");
        }
        preg_match('/background: (#[0-9a-f]{6})"[^>]*><\/span>\s*<span class="tabular-nums">1\.34\.0/', $html, $a);
        preg_match('/background: (#[0-9a-f]{6})"[^>]*><\/span>\s*<span class="tabular-nums">1\.35\.0/', $html, $b);
        $this->assertNotSame($a[1], $b[1]);
        $this->assertGreaterThanOrEqual(2, substr_count($html, 'fill="'.$a[1].'"'));
    }

    public function test_no_two_layers_on_the_daily_chart_share_a_colour_with_nine_versions_in_play(): void
    {
        $today = now()->toDateString();
        $monday = now()->startOfWeek()->toDateString();
        $rows = [];
        // Weekly top five A to E, daily top five F, G, A, H, I. That is nine versions, 1.1.1 to 1.1.9.
        foreach (['A' => 50, 'B' => 40, 'C' => 30, 'D' => 20, 'E' => 10] as $name => $n) {
            $rows[] = ['period' => 'week', 'period_start' => $monday, 'version' => '1.1.'.(ord($name) - 64), 'count' => $n];
        }
        foreach (['F' => 60, 'G' => 50, 'A' => 40, 'H' => 30, 'I' => 20] as $name => $n) {
            $rows[] = ['period' => 'day', 'period_start' => $today, 'version' => '1.1.'.(ord($name) - 64), 'count' => $n];
        }
        DB::table('app_usage')->insert($rows);

        $html = $this->signedIn()->get('/ops')->assertOk()->getContent();

        preg_match('/Daily users.*?<\/figure>/s', $html, $chart);
        preg_match_all('/<path[^>]* fill="(#[0-9a-f]{6})"/', $chart[0], $fills);
        $this->assertCount(5, $fills[1]);
        $this->assertCount(5, array_unique($fills[1]), 'every layer on the daily chart has its own colour');
    }

    public function test_a_chart_with_one_day_of_data_stacks_flat_layers_across_the_chart(): void
    {
        $today = now()->toDateString();
        DB::table('app_usage')->insert([
            ['period' => 'day', 'period_start' => $today, 'version' => '1.2.0', 'count' => 4],
            ['period' => 'day', 'period_start' => $today, 'version' => '1.1.0', 'count' => 2],
        ]);
        DB::table('download_day')->insert(['kind' => 'map', 'target_id' => '00000000-0000-4000-8000-000000000001', 'day' => $today, 'count' => 3]);

        $html = $this->signedIn()->get('/ops')->assertOk()->getContent();

        preg_match('/Daily users.*?<\/figure>/s', $html, $chart);
        preg_match_all('/<path d="([^"]*)" fill="#/', $chart[0], $areas);
        // 4 of the 6 users fill the bottom two thirds, and the other 2 sit on top.
        $this->assertSame([
            'M0,46.7C106.7,46.7 213.3,46.7 320,46.7L320,140C213.3,140 106.7,140 0,140Z',
            'M0,0C106.7,0 213.3,0 320,0L320,46.7C213.3,46.7 106.7,46.7 0,46.7Z',
        ], $areas[1]);
        $this->assertStringContainsString('up to 6', $chart[0]);
    }

    public function test_each_layer_of_a_chart_starts_where_the_one_below_it_ends(): void
    {
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();
        DB::table('app_usage')->insert([
            ['period' => 'day', 'period_start' => $yesterday, 'version' => '1.1.0', 'count' => 5],
            ['period' => 'day', 'period_start' => $today, 'version' => '1.1.0', 'count' => 2],
            ['period' => 'day', 'period_start' => $today, 'version' => '1.2.0', 'count' => 5],
        ]);

        $html = $this->signedIn()->get('/ops')->assertOk()->getContent();

        preg_match('/Daily users.*?<\/figure>/s', $html, $chart);
        preg_match_all('/<path d="([^"]*)" fill="#/', $chart[0], $areas);
        // Version 1.1.0 has the most users over both days, so it is the bottom layer. The peak is the busiest day's 7 users.
        $this->assertSame([
            'M0,40C106.7,60 213.3,80 320,100L320,140C213.3,140 106.7,140 0,140Z',
            'M0,40C106.7,26.7 213.3,13.3 320,0L320,100C213.3,80 106.7,60 0,40Z',
        ], $areas[1]);
        $this->assertStringContainsString('up to 7', $chart[0]);
    }

    public function test_the_usage_section_says_when_there_are_no_reports_yet(): void
    {
        $html = $this->signedIn()->get('/ops')->assertOk()->getContent();

        $this->assertStringContainsString('No usage reports yet.', $html);
        $this->assertStringNotContainsString('Weekly users', $html);
        $this->assertStringNotContainsString('Users this week', $html);
        $this->assertStringContainsString('Daily downloads', $html);
        $this->assertStringContainsString('No downloads in this period.', $html);
    }

    /** Every queue the bar counts, with something waiting in three of them. */
    private function seedWaiting(): void
    {
        $this->seedCatalogue();
        $map = 'aaaaaaaa-0000-4000-8000-0000000000a1';
        $this->seedMap($map, 'Comet', 'comet');
        $this->seedMap('aaaaaaaa-0000-4000-8000-0000000000a2', 'Kolmogorov', 'kolmogorov');
        foreach (['1', '2', '3'] as $id) {
            $this->moderationReport($id);
        }
        DB::table('game_ownership_request')->insert(['game_id' => self::GAME, 'requested_by' => self::STRANGER, 'requested_by_name' => 'Stranger', 'state' => 'open', 'created_at' => '2026-10-01 00:00:00.000000']);
        DB::table('map_ownership_request')->insert(['map_id' => $map, 'requested_by' => self::STRANGER, 'requested_by_name' => 'Stranger', 'state' => 'open', 'created_at' => '2026-10-01 00:00:00.000000']);
        // Two conflicts on one map and one on another are two cards.
        foreach ([[$map, 'x'], [$map, 'y'], ['aaaaaaaa-0000-4000-8000-0000000000a2', 'x']] as [$id, $hash]) {
            DB::table('map_source_conflict')->insert(['map_id' => $id, 'source_archive' => 'a.sd7', 'held_source_hash' => 'h', 'reported_source_hash' => $hash, 'at' => '2026-10-01 00:00:00.000000']);
        }
    }

    private function bar(): string
    {
        preg_match('#<nav aria-label="Moderation".*?</nav>#s', $this->signedIn()->get('/moderation')->assertOk()->getContent(), $nav);

        return $nav[0];
    }

    public function test_the_bar_counts_what_is_waiting(): void
    {
        $this->seedWaiting();

        $nav = $this->bar();

        $this->assertMatchesRegularExpression('#>Reports<span[^>]*>3<span class="sr-only"> waiting</span>#', $nav);
        $this->assertMatchesRegularExpression('#>Ownership<span[^>]*>2<span#', $nav);
        $this->assertMatchesRegularExpression('#>Maps<span[^>]*>2<span#', $nav, 'one count for each map, not each report');
        $this->assertStringContainsString('>Pictures</a>', $nav, 'nothing waiting shows no number');
    }

    public function test_the_bar_leaves_out_counts_it_could_not_read_and_does_not_keep_them(): void
    {
        $this->seedWaiting();

        $counts = $this->withBrokenDatabase(fn () => Waiting::counts());

        $this->assertSame([], $counts);
        $this->assertMatchesRegularExpression('#>Reports<span[^>]*>3<span#', $this->bar(), 'a failed read is not kept for the next page');
    }

    public function test_the_counts_are_read_once_and_again_after_a_decision(): void
    {
        $this->seedWaiting();

        $this->assertMatchesRegularExpression('#>Reports<span[^>]*>3<span#', $this->bar());
        $this->moderationReport('4');
        $this->moderationReport('5');
        $this->assertMatchesRegularExpression('#>Reports<span[^>]*>3<span#', $this->bar(), 'a second page within the minute reuses the counts');

        $this->signedIn()->post('/moderation/reports', ['report_id' => '1', 'outcome' => 'dismissed']);
        $this->assertMatchesRegularExpression('#>Reports<span[^>]*>4<span#', $this->bar(), 'a decision reads them again, 5 open less the one decided');
    }

    /** @return array<string, array{string, string}> */
    public static function sections(): array
    {
        return ['reports' => ['/moderation', '/moderation'], 'users' => ['/moderation/users', '/moderation/users'], 'lobby servers' => ['/moderation/lobby-servers', '/moderation/lobby-servers']];
    }

    /** Every page offers every section, and only its own is marked as current. */
    #[DataProvider('sections')]
    public function test_the_bar_offers_every_section_and_marks_one(string $path, string $current): void
    {
        $html = $this->signedIn()->get($path)->getContent();
        preg_match('#<nav aria-label="Moderation".*?</nav>#s', $html, $nav);

        foreach (['/moderation', '/moderation/assets', '/moderation/ownership', '/moderation/maps', '/moderation/map-packs', '/moderation/games', '/moderation/archives', '/moderation/mirrors', '/moderation/engines', '/moderation/replay-seeders', '/moderation/lobby-servers', '/moderation/authors', '/moderation/users', '/ops'] as $href) {
            $this->assertStringContainsString('href="'.$href.'"', $nav[0]);
        }
        $this->assertSame(1, substr_count($nav[0], 'aria-current'));
        $this->assertMatchesRegularExpression('#href="'.preg_quote($current, '#').'"\s+aria-current="page"#', $nav[0]);
        preg_match_all('#class="[^"]*border-b-2[^"]*"#', $nav[0], $links);
        $this->assertCount(14, $links[0]);
        foreach ($links[0] as $link) {
            $this->assertSame(1, preg_match_all('/border-(transparent|neutral-500)/', $link));
        }
    }
}
