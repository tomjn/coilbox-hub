<?php

namespace Tests\Feature\Moderation;

use App\Domain\Moderation\ReportQueue;
use App\Support\Dates;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The reports, trail, users and allowances pages rendered against faked
 * data, the report action, and the bar every page wears
 * (`components/ModerationNav.test.tsx`).
 */
class PagesTest extends ModerationTestCase
{
    use RefreshDatabase;

    private const ITEM = '11111111-1111-4111-8111-111111111111';

    private const ACCOUNT = '22222222-2222-4222-8222-222222222222';

    public function test_the_report_queue_shows_item_and_map_reports_and_what_is_featured(): void
    {
        $this->supabase([
            'GET /rest/v1/report' => self::reply([
                ['id' => 1, 'item_id' => self::ITEM, 'map_id' => null, 'kind' => null, 'reason' => "Spam\nand more", 'created_at' => '2026-10-01T00:00:00Z',
                    'item' => ['id' => self::ITEM, 'title' => 'Turtle preset', 'kind' => 'preset', 'deleted_at' => null], 'map' => null],
                ['id' => 2, 'item_id' => null, 'map_id' => 'm1', 'kind' => 'crashes_engine', 'reason' => 'Closes on load', 'created_at' => '2026-10-02T00:00:00Z',
                    'item' => null, 'map' => ['slug' => 'comet', 'map_name' => 'Comet Catcher 1.8', 'display_name' => null]],
                ['id' => 3, 'item_id' => self::ACCOUNT, 'map_id' => null, 'kind' => null, 'reason' => 'Old', 'created_at' => '2026-10-03T00:00:00Z',
                    'item' => ['id' => self::ACCOUNT, 'title' => 'Gone preset', 'kind' => 'preset', 'deleted_at' => '2026-10-04T00:00:00Z'], 'map' => null],
            ]),
            'GET /rest/v1/item' => self::reply([['id' => self::ITEM, 'title' => 'Featured preset', 'featured_at' => '2026-10-01T00:00:00Z']]),
        ]);

        $html = $this->signedIn()->get('/moderation')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Reports - Moderation - Coilbox Hub</title>', $html);
        $this->assertStringContainsString('>Crashes the engine</p>', $html);
        $this->assertStringContainsString('href="/map/comet"', $html);
        $this->assertSame(1, substr_count($html, 'Withdraw it'), 'a withdrawn item cannot be withdrawn again');
        $this->assertStringContainsString('href="/item/'.self::ACCOUNT.'/withdrawn"', $html);
        $this->assertStringContainsString('action="/item/'.self::ITEM.'/feature"', $html);
        $this->assertStringContainsString('>Featured preset</a>', $html);
    }

    public function test_an_empty_queue_says_nothing_is_waiting(): void
    {
        $this->supabase(['GET /rest/v1/report' => self::reply([]), 'GET /rest/v1/item' => self::reply([])]);

        $html = $this->signedIn()->get('/moderation')->assertOk()->getContent();

        $this->assertStringContainsString('Nothing waiting.', $html);
        $this->assertStringContainsString('Nothing is featured right now.', $html);
    }

    public function test_withdrawing_from_a_report_marks_it_handled_as_the_moderator(): void
    {
        $this->supabase(['PATCH /rest/v1/item' => self::reply([['id' => self::ITEM]]), 'PATCH /rest/v1/report' => self::reply([])]);

        $this->signedIn()->post('/moderation/reports', ['report_id' => '1', 'item_id' => self::ITEM, 'withdraw' => 'true'])->assertRedirect('/moderation');

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && str_contains($r->url(), '/rest/v1/item?id=eq.'.self::ITEM) && isset($r->data()['deleted_at']));
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && str_contains(urldecode($r->url()), '/rest/v1/report?id=in.(1)')
            && $r->data()['handled_by'] === self::MODERATOR && $r->header('Authorization')[0] === 'Bearer access');
    }

    public function test_reports_on_the_same_item_are_one_card_with_their_reporters(): void
    {
        $item = ['id' => self::ITEM, 'title' => 'Turtle preset', 'kind' => 'preset', 'deleted_at' => null, 'author_name' => 'Ana'];
        $this->supabase([
            'GET /rest/v1/report' => self::reply([
                ['id' => 1, 'item_id' => self::ITEM, 'map_id' => null, 'kind' => null, 'reason' => 'Spam', 'created_at' => '2026-10-02T00:00:00Z', 'reporter_id' => self::ACCOUNT, 'item' => $item, 'map' => null],
                ['id' => 2, 'item_id' => self::ITEM, 'map_id' => null, 'kind' => null, 'reason' => 'Rude', 'created_at' => '2026-10-01T00:00:00Z', 'reporter_id' => null, 'item' => $item, 'map' => null],
            ]),
            'GET /rest/v1/profile' => self::reply([['user_id' => self::ACCOUNT, 'display_name' => 'Reporter Rae']]),
            'GET /rest/v1/item' => self::reply([]),
        ]);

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
        $this->supabase(['PATCH /rest/v1/report' => self::reply([['id' => 1, 'reporter_id' => self::ACCOUNT], ['id' => 2, 'reporter_id' => null]])]);

        $this->signedIn()->post('/moderation/reports', ['report_id' => ['1', '2'], 'title' => 'Turtle preset', 'outcome' => 'dismissed'])
            ->assertRedirect('/moderation')
            ->assertSessionHas('reportsState', ['ok' => true, 'message' => 'Dismissed 2 reports on Turtle preset.', 'undo' => [1, 2]]);
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && str_contains(urldecode($r->url()), 'id=in.(1,2)') && $r->data()['outcome'] === 'dismissed');
    }

    public function test_withdrawing_says_so_and_offers_an_undo(): void
    {
        $this->supabase(['PATCH /rest/v1/item' => self::reply([['id' => self::ITEM]]), 'PATCH /rest/v1/report' => self::reply([['id' => 1, 'reporter_id' => self::MODERATOR]])]);

        $this->signedIn()->post('/moderation/reports', ['report_id' => ['1'], 'item_id' => self::ITEM, 'title' => 'Turtle preset', 'withdraw' => 'true'])
            ->assertSessionHas('reportsState', ['ok' => true, 'message' => 'Withdrew Turtle preset and closed 1 report.', 'undoWithdraw' => self::ITEM, 'undoTitle' => 'Turtle preset']);
    }

    public function test_a_report_that_could_not_be_closed_says_so(): void
    {
        $this->supabase(['PATCH /rest/v1/report' => self::error()]);

        $this->signedIn()->post('/moderation/reports', ['report_id' => '1', 'outcome' => 'dismissed'])
            ->assertSessionHas('reportsState', fn (array $state) => $state['ok'] === false);
    }

    public function test_only_open_reports_are_decided_and_a_stale_page_is_told_so(): void
    {
        $this->supabase(['PATCH /rest/v1/report' => self::reply([])]);

        $this->signedIn()->post('/moderation/reports', ['report_id' => ['1'], 'title' => 'Turtle preset', 'outcome' => 'dismissed'])
            ->assertSessionHas('reportsState', fn (array $state) => $state['ok'] === false && str_contains($state['message'], 'already decided'));
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && str_contains($r->url(), 'handled_at=is.null'));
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
        $this->supabase([
            'GET /rest/v1/report' => self::reply([['id' => 1, 'item_id' => null, 'map_id' => null, 'replay_id' => str_repeat('a', 32), 'kind' => null, 'reason' => 'Rude', 'created_at' => '2026-10-01T00:00:00Z', 'item' => null, 'map' => null]]),
            'GET /rest/v1/item' => self::reply([]),
        ]);

        $html = $this->signedIn()->get('/moderation')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#<details\s*>\s*<summary[^>]*>Remove the replay.*?action="/moderation/replays/remove".*?Yes, remove it</button>.*?</details>#s', $html);
    }

    public function test_undo_says_when_nothing_went_back(): void
    {
        $this->supabase(['PATCH /rest/v1/report' => self::reply([])]);

        $this->signedIn()->post('/moderation/reports/reopen', ['report_id' => ['1', '2']])
            ->assertSessionHas('reportsState', fn (array $state) => $state['ok'] === false && str_contains($state['message'], 'Nothing went back'));
    }

    public function test_undo_puts_only_dismissed_reports_back_in_the_queue(): void
    {
        $this->supabase(['PATCH /rest/v1/report' => self::reply([['id' => 1], ['id' => 2]])]);

        $this->signedIn()->post('/moderation/reports/reopen', ['report_id' => ['1', '2']])
            ->assertRedirect('/moderation')
            ->assertSessionHas('reportsState', ['ok' => true, 'message' => 'Put the reports back in the queue.']);
        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && str_contains(urldecode($r->url()), 'id=in.(1,2)')
            && str_contains($r->url(), 'outcome=eq.dismissed') && $r->data()['handled_at'] === null);
    }

    public function test_a_stranger_cannot_reopen_reports(): void
    {
        $this->supabase(moderator: false);

        $this->signedIn()->post('/moderation/reports/reopen', ['report_id' => ['1']]);

        $this->assertSame([], $this->sentWrites());
    }

    public function test_leaving_a_report_withdraws_nothing(): void
    {
        $this->supabase(['PATCH /rest/v1/report' => self::reply([])]);

        $this->signedIn()->post('/moderation/reports', ['report_id' => '1', 'item_id' => self::ITEM]);

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/rest/v1/item'));
    }

    public function test_the_trail_names_both_rejection_kinds_and_offers_a_return_only_for_an_editorial_one(): void
    {
        $asset = fn (string $id, string $moderation, ?string $kind) => ['id' => $id, 'game' => 'bar', 'unit_name' => 'armsolar', 'map_name' => null, 'faction_key' => null,
            'variant' => 'buildpic', 'moderation' => $moderation, 'rejection_kind' => $kind, 'approval_source' => null, 'origin' => 'uploaded', 'created_at' => '2026-10-01T09:30:00Z'];
        $this->supabase([
            'GET /rest/v1/asset?' => self::reply([$asset(self::ITEM, 'rejected', 'editorial'), $asset(self::ACCOUNT, 'rejected', 'safety')], 200, ['Content-Range' => '0-1/5']),
            'GET /rest/v1/asset_event' => self::reply([[
                'id' => 9, 'action' => 'rejected', 'rejection_kind' => 'safety', 'actor' => self::MODERATOR, 'uploader' => self::ACCOUNT,
                'uploader_display_name' => 'Zyx', 'uploader_provider_name' => 'zyx_handle', 'at' => '2026-10-02T10:00:00Z',
                'asset' => ['id' => self::ACCOUNT, 'game' => 'bar', 'unit_name' => 'armwin', 'map_name' => null, 'faction_key' => null, 'variant' => 'buildpic'],
            ]]),
            'GET /rest/v1/profile' => self::reply([]),
        ]);

        $html = $this->signedIn()->get('/moderation/trail?account='.self::ACCOUNT)->assertOk()->getContent();

        $this->assertStringContainsString('The 2 newest of 5 pictures this account uploaded.', $html);
        $this->assertSame(1, substr_count($html, 'Return to the queue'));
        $this->assertStringContainsString('>Final</span>', $html);
        $this->assertStringContainsString('Rejected on safety grounds, which is final', $html);
        $this->assertStringContainsString('Uploaded by Zyx, signed in as zyx_handle. Name kept after the account closed.', $html);
        $this->assertStringContainsString('2026-10-02 10:00', $html);
        Http::assertSent(fn (Request $r) => str_contains(urldecode($r->url()), 'or=(actor.eq.'.self::ACCOUNT.',uploader.eq.'.self::ACCOUNT.')'));
    }

    public function test_an_account_that_is_not_a_uuid_shows_everything_instead(): void
    {
        $this->supabase(['GET /rest/v1/asset_event' => self::reply([])]);

        $html = $this->signedIn()->get('/moderation/trail?account=actor.eq.x')->assertOk()->getContent();

        $this->assertStringContainsString('No picture decisions yet.', $html);
        Http::assertNotSent(fn (Request $r) => str_contains(urldecode($r->url()), 'or=('));
    }

    public function test_the_directory_lists_accounts_and_pages_forward_on_a_full_page(): void
    {
        $accounts = array_map(fn ($i) => ['id' => sprintf('%08d-0000-4000-8000-000000000000', $i), 'display_name' => $i === 0 ? '' : "User {$i}",
            'created_at' => '2026-10-01T00:00:00Z', 'capabilities' => $i === 1 ? ['can_moderate', 'can_mystery'] : []], range(0, 49));
        $this->supabase(['POST /rpc/moderator_accounts' => self::reply($accounts)]);

        $html = $this->signedIn()->get('/moderation/users?q=+user+&page=2')->assertOk()->getContent();

        $this->assertStringContainsString('Unknown', $html);
        // A named account links to its profile. The one with no name has no profile to link to.
        $this->assertStringContainsString('href="/profile/User%201"', $html);
        $this->assertStringNotContainsString('href="/profile/00000000-0000-4000-8000-000000000000"', $html);
        $this->assertStringContainsString('moderator, can_mystery', $html);
        $this->assertStringContainsString('href="/moderation/users?q=user"', $html);
        $this->assertStringContainsString('href="/moderation/users?q=user&amp;page=3"', $html);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/rpc/moderator_accounts') && $r->data() === ['p_search' => 'user', 'p_offset' => 50]);
    }

    public function test_a_directory_that_failed_says_so_rather_than_reading_as_empty(): void
    {
        $this->supabase(['POST /rpc/moderator_accounts' => self::reply(['message' => 'not allowed'], 403)]);

        $this->signedIn()->get('/moderation/users')->assertOk()->assertSee('The directory could not be read: not allowed');
    }

    public function test_the_allowances_page_shows_counted_meters_and_no_figure_for_the_dashboards(): void
    {
        $this->supabase([
            'POST /rpc/asset_storage_usage' => self::reply([
                ['tier' => 'static', 'variant' => 'render:0', 'objects' => 2, 'bytes' => 2048],
                ['tier' => 'static', 'variant' => 'minimap', 'objects' => 1, 'bytes' => 1024],
                ['tier' => 'bucket', 'variant' => 'buildpic', 'objects' => 4, 'bytes' => 4000],
            ]),
            'POST /rpc/staged_pictures_bucket_bytes' => self::reply(805306368),
            'POST /rpc/unclaimed_staged_objects' => self::reply([['object_path' => 'a', 'bytes' => 1536, 'created_at' => '2026-09-16T08:00:00Z']]),
            'GET /rest/v1/staged_object_deletion' => self::reply([['path' => 'x']]),
            'GET /rest/v1/asset?select=updated_at' => self::reply([['updated_at' => '2026-01-01T00:00:00Z']]),
            'GET /rest/v1/asset?select=promoted_at' => self::reply([]),
            'HEAD /rest/v1/asset' => Http::response('', 200, ['Content-Range' => '*/3']),
        ]);

        $html = $this->signedIn()->get('/ops')->assertOk()->getContent();

        $this->assertStringContainsString('<title>Allowances - Ops - Coilbox Hub</title>', $html);
        $this->assertStringContainsString('768.0 MiB', $html);
        $this->assertStringContainsString('(75%)', $html);
        $this->assertStringContainsString('counted from the database', $html);
        $this->assertStringContainsString('Supabase egress this month', $html);
        $this->assertStringContainsString('10.0 GiB', $html);
        $this->assertStringContainsString('which is longer than one daily run', $html);
        $this->assertStringContainsString('Reserved for deletion more than 60 minutes ago', $html);
        $this->assertStringContainsString('1.5 KiB', $html);
        $this->assertStringContainsString('16 Sept 2026', $html);
        $this->assertStringContainsString('>render</td>', $html);
        $this->assertStringContainsString('>never</dd>', $html);
    }

    public function test_a_backlog_the_job_is_still_moving_is_not_reported_as_a_stalled_job(): void
    {
        $this->supabase([
            ...$this->opsRoutes(),
            'GET /rest/v1/asset?select=updated_at' => self::reply([['updated_at' => '2026-01-01T00:00:00Z']]),
            'GET /rest/v1/asset?select=promoted_at' => self::reply([['promoted_at' => now()->subHours(2)->toIso8601String()]]),
            'HEAD /rest/v1/asset' => Http::response('', 200, ['Content-Range' => '*/3']),
        ]);

        $html = $this->signedIn()->get('/ops')->assertOk()->getContent();

        $this->assertStringNotContainsString('which is longer than one daily run', $html);
        $this->assertStringContainsString('The job is still promoting, so this is a backlog rather than a stopped job.', $html);
    }

    /** @return array<string, mixed> */
    private function opsRoutes(): array
    {
        return [
            'POST /rpc/asset_storage_usage' => self::reply([]),
            'POST /rpc/staged_pictures_bucket_bytes' => self::reply(0),
            'POST /rpc/unclaimed_staged_objects' => self::reply([]),
            'GET /rest/v1/staged_object_deletion' => self::reply([]),
            'GET /rest/v1/asset?select=updated_at' => self::reply([]),
            'GET /rest/v1/asset?select=promoted_at' => self::reply([]),
            'HEAD /rest/v1/asset' => Http::response('', 200, ['Content-Range' => '*/0']),
        ];
    }

    public function test_the_allowances_page_shows_usage_and_downloads(): void
    {
        $this->supabase($this->opsRoutes());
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

    public function test_a_version_has_the_same_colour_in_the_weekly_and_daily_charts(): void
    {
        $this->supabase($this->opsRoutes());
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
        $this->assertGreaterThanOrEqual(2, substr_count($html, 'stroke="'.$a[1].'"'));
    }

    public function test_no_two_lines_on_the_daily_chart_share_a_colour_with_nine_versions_in_play(): void
    {
        $this->supabase($this->opsRoutes());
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
        preg_match_all('/<polyline[^>]* stroke="(#[0-9a-f]{6})"/', $chart[0], $strokes);
        $this->assertCount(5, $strokes[1]);
        $this->assertCount(5, array_unique($strokes[1]), 'every line on the daily chart has its own colour');
    }

    public function test_a_chart_with_one_day_of_data_draws_each_line_across_the_chart(): void
    {
        $this->supabase($this->opsRoutes());
        $today = now()->toDateString();
        DB::table('app_usage')->insert([
            ['period' => 'day', 'period_start' => $today, 'version' => '1.2.0', 'count' => 4],
            ['period' => 'day', 'period_start' => $today, 'version' => '1.1.0', 'count' => 2],
        ]);
        DB::table('download_day')->insert(['kind' => 'map', 'target_id' => '00000000-0000-4000-8000-000000000001', 'day' => $today, 'count' => 3]);

        $html = $this->signedIn()->get('/ops')->assertOk()->getContent();

        preg_match('/Daily users.*?<\/figure>/s', $html, $chart);
        preg_match_all('/<polyline[^>]* points="([^"]*)"/', $chart[0], $points);
        $this->assertCount(2, $points[1]);
        foreach ($points[1] as $line) {
            $this->assertCount(2, explode(' ', $line), 'a one day line has two points');
        }
    }

    public function test_the_usage_section_says_when_there_are_no_reports_yet(): void
    {
        $this->supabase($this->opsRoutes());

        $html = $this->signedIn()->get('/ops')->assertOk()->getContent();

        $this->assertStringContainsString('No usage reports yet.', $html);
        $this->assertStringNotContainsString('Weekly users', $html);
        $this->assertStringNotContainsString('Users this week', $html);
        $this->assertStringContainsString('Daily downloads', $html);
        $this->assertStringContainsString('No downloads in this period.', $html);
    }

    /** @param array<string, mixed> $overrides */
    private function waitingRoutes(array $overrides = []): array
    {
        return $overrides + [
            'HEAD /rest/v1/report' => Http::response('', 200, ['Content-Range' => '*/3']),
            'HEAD /rest/v1/asset' => Http::response('', 200, ['Content-Range' => '*/0']),
            'HEAD /rest/v1/game_ownership_request' => Http::response('', 200, ['Content-Range' => '*/1']),
            'HEAD /rest/v1/map_ownership_request' => Http::response('', 200, ['Content-Range' => '*/1']),
            'GET /rest/v1/map_source_conflict' => self::reply([['map_id' => 'a'], ['map_id' => 'a'], ['map_id' => 'b']]),
            'GET /rest/v1/report' => self::reply([]),
            'GET /rest/v1/item' => self::reply([]),
        ];
    }

    private function bar(): string
    {
        preg_match('#<nav aria-label="Moderation".*?</nav>#s', $this->signedIn()->get('/moderation')->assertOk()->getContent(), $nav);

        return $nav[0];
    }

    public function test_the_bar_counts_what_is_waiting(): void
    {
        $this->supabase($this->waitingRoutes());

        $nav = $this->bar();

        $this->assertMatchesRegularExpression('#>Reports<span[^>]*>3<span class="sr-only"> waiting</span>#', $nav);
        $this->assertMatchesRegularExpression('#>Ownership<span[^>]*>2<span#', $nav);
        $this->assertMatchesRegularExpression('#>Maps<span[^>]*>2<span#', $nav, 'one count for each map, not each report');
        $this->assertStringContainsString('>Pictures</a>', $nav, 'nothing waiting shows no number');
        // The maps page lists the newest conflicts, so the count reads the same rows.
        Http::assertSent(fn (Request $r) => str_contains(urldecode($r->url()), '/rest/v1/map_source_conflict?select=map_id&order=at.desc'));
    }

    public function test_the_bar_leaves_out_a_count_it_could_not_read(): void
    {
        $this->supabase($this->waitingRoutes([
            // Answered, but with no count to read.
            'HEAD /rest/v1/report' => Http::response('', 200),
            'HEAD /rest/v1/asset' => Http::response('', 500),
            // One part of the ownership total failing leaves the whole total out.
            'HEAD /rest/v1/map_ownership_request' => Http::response('', 500),
        ]));

        $nav = $this->bar();

        $this->assertStringContainsString('>Reports</a>', $nav);
        $this->assertStringContainsString('>Pictures</a>', $nav);
        $this->assertStringContainsString('>Ownership</a>', $nav);
        $this->assertMatchesRegularExpression('#>Maps<span[^>]*>2<span#', $nav);
    }

    public function test_the_counts_are_read_once_and_again_after_a_decision(): void
    {
        $this->supabase($this->waitingRoutes(['PATCH /rest/v1/report' => self::reply([['id' => 1, 'reporter_id' => null]])]));
        $reads = fn () => count(array_filter($this->sent, fn (Request $r) => $r->method() === 'HEAD' && str_contains($r->url(), '/rest/v1/report')));

        $this->bar();
        $this->bar();
        $this->assertSame(1, $reads(), 'a second page within the minute reuses the counts');

        $this->signedIn()->post('/moderation/reports', ['report_id' => '1', 'outcome' => 'dismissed']);
        $this->bar();
        $this->assertSame(2, $reads(), 'a decision reads them again');
    }

    public function test_counts_missing_a_queue_are_not_kept(): void
    {
        $this->supabase($this->waitingRoutes(['HEAD /rest/v1/asset' => Http::response('', 500)]));
        $reads = fn () => count(array_filter($this->sent, fn (Request $r) => $r->method() === 'HEAD' && str_contains($r->url(), '/rest/v1/report')));

        $this->bar();
        $this->bar();

        $this->assertSame(2, $reads(), 'a partial set is read again on the next page');
    }

    public function test_an_undo_that_failed_to_save_keeps_the_counts(): void
    {
        $this->supabase($this->waitingRoutes(['PATCH /rest/v1/report' => self::error()]));
        $reads = fn () => count(array_filter($this->sent, fn (Request $r) => $r->method() === 'HEAD' && str_contains($r->url(), '/rest/v1/report')));

        $this->bar();
        $this->signedIn()->post('/moderation/reports/reopen', ['report_id' => ['1']]);
        $this->bar();

        $this->assertSame(1, $reads(), 'nothing changed, so the counts still hold');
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
        $this->supabase([
            'GET /rest/v1/report' => self::reply([]),
            'GET /rest/v1/item' => self::reply([]),
            'POST /rpc/moderator_accounts' => self::reply([]),
        ]);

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
