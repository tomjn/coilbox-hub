<?php

namespace Tests\Feature\Moderation;

use App\Domain\Container\Container;
use App\Domain\Points\CommunityPoints;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\StartsWithNoPoints;

/** A moderator puts back an item they withdrew from a report (#782). */
class RestoreItemTest extends ModerationTestCase
{
    use StartsWithNoPoints;

    private const AUTHOR = 'aaaaaaaa-0000-4000-8000-00000000000a';

    private const REPORTER = 'bbbbbbbb-0000-4000-8000-00000000000b';

    private const OTHER_REPORTER = 'dddddddd-0000-4000-8000-00000000000d';

    private const ITEM = '11111111-1111-4111-8111-111111111111';

    private const NOW = '2026-11-02 10:00:00.000000';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
        foreach ([self::AUTHOR => 'Author', self::REPORTER => 'Reporter', self::OTHER_REPORTER => 'Other', self::MODERATOR => 'Moddy'] as $id => $name) {
            DB::table('profile')->insert(['user_id' => $id, 'display_name' => $name, 'created_at' => self::NOW, 'updated_at' => self::NOW]);
        }
        DB::table('user_capability')->insert(['user_id' => self::MODERATOR, 'capability' => 'can_moderate', 'granted_at' => self::NOW]);
        DB::table('item')->insert([
            'id' => self::ITEM, 'kind' => 'preset', 'kind_version' => Container::SUPPORTED_KIND_VERSIONS['preset'], 'title' => 'An item',
            'description' => '', 'tags' => '[]', 'container' => json_encode((object) ['format' => 'coilbox']), 'author_id' => self::AUTHOR,
            'author_name' => 'Author', 'created_at' => '2026-11-01 10:00:00.000000', 'updated_at' => '2026-11-01 10:00:00.000000', 'import_count' => 0,
        ]);
    }

    private function report(string $id, string $reporter): void
    {
        DB::table('report')->insert(['id' => $id, 'item_id' => self::ITEM, 'reason' => 'Because', 'created_at' => '2026-11-01 10:00:00.000000', 'reporter_id' => $reporter]);
    }

    /** Withdraws through the queue, as a moderator does, with the reports it closes. */
    private function withdrawFromQueue(array $reportIds): void
    {
        $this->signedIn()->post('/moderation/reports', ['report_id' => $reportIds, 'item_id' => self::ITEM, 'title' => 'An item', 'withdraw' => 'true'])
            ->assertRedirect('/moderation');
    }

    /** The page reads who is signed in from the nav the layout keeps in the session. */
    private function onPage(): static
    {
        return $this->signedIn()->withSession(['nav' => ['id' => self::MODERATOR, 'name' => 'Moddy', 'moderation' => 'granted']]);
    }

    private function restore(array $data = []): TestResponse
    {
        return $this->signedIn()->post('/moderation/items/restore', ['item_id' => self::ITEM] + $data);
    }

    public function test_restoring_a_withdrawn_item_lists_it_again_and_gives_the_author_their_points(): void
    {
        $this->report('r1', self::REPORTER);
        CommunityPoints::award(self::AUTHOR, CommunityPoints::ITEM, self::ITEM);
        $this->withdrawFromQueue(['r1']);
        $this->assertNotNull(DB::table('item')->where('id', self::ITEM)->value('deleted_at'));
        $this->assertSame(0, CommunityPoints::total(self::AUTHOR));

        $this->restore()->assertRedirect('/item/'.self::ITEM)->assertSessionHas('featureState', fn (array $s) => $s['ok'] === true);

        $this->assertNull(DB::table('item')->where('id', self::ITEM)->value('deleted_at'));
        $this->assertSame(20, CommunityPoints::total(self::AUTHOR));
    }

    public function test_restoring_reopens_the_reports_it_upheld_and_takes_back_their_points(): void
    {
        $this->report('r1', self::REPORTER);
        $this->report('r2', self::OTHER_REPORTER);
        $this->withdrawFromQueue(['r1', 'r2']);
        $this->assertSame(5, CommunityPoints::total(self::REPORTER));
        $this->assertSame(5, CommunityPoints::total(self::OTHER_REPORTER));

        $this->restore();

        foreach (['r1', 'r2'] as $id) {
            $row = DB::table('report')->where('id', $id)->first();
            $this->assertNull($row->handled_at);
            $this->assertNull($row->handled_by);
            $this->assertNull($row->outcome);
        }
        $this->assertSame(0, CommunityPoints::total(self::REPORTER));
        $this->assertSame(0, CommunityPoints::total(self::OTHER_REPORTER));
    }

    public function test_reports_decided_before_the_withdrawal_are_left_alone(): void
    {
        $this->report('r1', self::REPORTER);
        $this->report('old-upheld', self::OTHER_REPORTER);
        $this->report('old-dismissed', self::OTHER_REPORTER);
        DB::table('report')->where('id', 'old-upheld')->update(['handled_at' => '2026-11-01 12:00:00.000000', 'handled_by' => self::MODERATOR, 'outcome' => 'upheld']);
        DB::table('report')->where('id', 'old-dismissed')->update(['handled_at' => '2026-11-01 12:00:00.000000', 'handled_by' => self::MODERATOR, 'outcome' => 'dismissed']);
        CommunityPoints::award(self::OTHER_REPORTER, CommunityPoints::REPORT, 'old-upheld');
        $this->withdrawFromQueue(['r1']);

        $this->restore();

        $this->assertNull(DB::table('report')->where('id', 'r1')->value('outcome'));
        $this->assertSame('upheld', DB::table('report')->where('id', 'old-upheld')->value('outcome'));
        $this->assertSame('dismissed', DB::table('report')->where('id', 'old-dismissed')->value('outcome'));
        $this->assertNotNull(DB::table('report')->where('id', 'old-upheld')->value('handled_at'));
        $this->assertSame(5, CommunityPoints::total(self::OTHER_REPORTER));
    }

    public function test_an_item_the_author_withdrew_cannot_be_restored(): void
    {
        $this->report('r1', self::REPORTER);
        DB::table('report')->where('id', 'r1')->update(['handled_at' => '2026-11-01 12:00:00.000000', 'handled_by' => self::MODERATOR, 'outcome' => 'upheld']);
        DB::table('item')->where('id', self::ITEM)->update(['deleted_at' => '2026-11-02 09:00:00.123000']);

        $this->restore()->assertRedirect('/item/'.self::ITEM.'/withdrawn')->assertSessionHas('featureState', fn (array $s) => $s['ok'] === false);

        $this->assertNotNull(DB::table('item')->where('id', self::ITEM)->value('deleted_at'));
        $this->assertSame('upheld', DB::table('report')->where('id', 'r1')->value('outcome'));
    }

    public function test_the_withdrawn_page_offers_a_moderator_the_button_only_for_a_moderators_withdrawal(): void
    {
        $this->report('r1', self::REPORTER);
        $this->withdrawFromQueue(['r1']);

        $this->onPage()->get('/item/'.self::ITEM.'/withdrawn')->assertOk()
            ->assertSee('action="/moderation/items/restore"', false)->assertSee('Put it back');

        DB::table('item')->where('id', self::ITEM)->update(['deleted_at' => '2026-11-02 09:00:00.123000']);
        $this->onPage()->get('/item/'.self::ITEM.'/withdrawn')->assertOk()
            ->assertDontSee('action="/moderation/items/restore"', false)->assertSee('no report was upheld when it was withdrawn');
    }

    public function test_a_failure_part_way_changes_nothing(): void
    {
        $this->report('r1', self::REPORTER);
        CommunityPoints::award(self::AUTHOR, CommunityPoints::ITEM, self::ITEM);
        $this->withdrawFromQueue(['r1']);
        $deletedAt = DB::table('item')->where('id', self::ITEM)->value('deleted_at');
        DB::listen(function ($query) {
            // After the item write ran, so the rollback has something to undo.
            if (str_starts_with($query->sql, 'update') && str_contains($query->sql, 'report')) {
                throw new QueryException($query->connectionName, $query->sql, [], new \Exception('boom'));
            }
        });

        $this->restore()->assertRedirect('/item/'.self::ITEM.'/withdrawn')->assertSessionHas('featureState', fn (array $s) => $s['ok'] === false);

        $this->assertSame($deletedAt, DB::table('item')->where('id', self::ITEM)->value('deleted_at'));
        $this->assertSame('upheld', DB::table('report')->where('id', 'r1')->value('outcome'));
        $this->assertSame(5, CommunityPoints::total(self::REPORTER));
    }

    public function test_a_report_check_that_fails_stops_the_restore(): void
    {
        $this->report('r1', self::REPORTER);
        CommunityPoints::award(self::AUTHOR, CommunityPoints::ITEM, self::ITEM);
        $this->withdrawFromQueue(['r1']);
        $deletedAt = DB::table('item')->where('id', self::ITEM)->value('deleted_at');
        $failed = false;
        // Once only, because reopening the reports reads them again and would fail too.
        DB::listen(function ($query) use (&$failed) {
            if (! $failed && str_starts_with($query->sql, 'select') && str_contains($query->sql, 'report') && str_contains($query->sql, 'outcome')) {
                $failed = true;
                throw new QueryException($query->connectionName, $query->sql, [], new \Exception('boom'));
            }
        });

        $this->restore()->assertRedirect('/item/'.self::ITEM.'/withdrawn')->assertSessionHas('featureState', [
            'ok' => false, 'message' => 'The hub could not save that. Try again in a few minutes.',
        ]);

        $this->assertTrue($failed);
        $this->assertSame($deletedAt, DB::table('item')->where('id', self::ITEM)->value('deleted_at'));
        $this->assertSame('upheld', DB::table('report')->where('id', 'r1')->value('outcome'));
        $this->assertSame(5, CommunityPoints::total(self::REPORTER));
        $this->assertSame(0, CommunityPoints::total(self::AUTHOR));
    }

    public function test_a_stale_queue_form_cannot_make_an_author_withdrawal_restorable(): void
    {
        $this->report('r1', self::REPORTER);
        DB::table('item')->where('id', self::ITEM)->update(['deleted_at' => '2026-11-02 09:00:00.123000']);

        $this->signedIn()->post('/moderation/reports', ['report_id' => ['r1'], 'item_id' => self::ITEM, 'title' => 'An item', 'withdraw' => 'true'])
            ->assertRedirect('/moderation')->assertSessionHas('reportsState', fn (array $s) => $s['ok'] === false);

        $this->assertSame('2026-11-02 09:00:00.123000', DB::table('item')->where('id', self::ITEM)->value('deleted_at'));
        $this->assertNull(DB::table('report')->where('id', 'r1')->value('handled_at'));
        $this->assertSame(0, CommunityPoints::total(self::REPORTER));
        $this->restore()->assertSessionHas('featureState', fn (array $s) => $s['ok'] === false);
        $this->assertNotNull(DB::table('item')->where('id', self::ITEM)->value('deleted_at'));
    }

    public function test_every_report_the_withdrawal_upheld_is_reopened_past_one_page(): void
    {
        $rows = [];
        for ($i = 0; $i < 1005; $i++) {
            $rows[] = ['id' => sprintf('bulk-%04d', $i), 'item_id' => self::ITEM, 'reason' => 'x', 'created_at' => '2026-11-01 10:00:00.000000', 'reporter_id' => self::REPORTER];
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('report')->insert($chunk);
        }
        $this->withdrawFromQueue(array_column($rows, 'id'));
        $this->assertSame(0, DB::table('report')->where('item_id', self::ITEM)->whereNull('handled_at')->count());

        $this->restore();

        $this->assertSame(1005, DB::table('report')->where('item_id', self::ITEM)->whereNull('handled_at')->whereNull('outcome')->count());
        $this->assertSame(0, DB::table('community_point')->where('kind', CommunityPoints::REPORT)->count());
    }

    public function test_a_report_read_that_fails_hides_the_button_and_still_renders(): void
    {
        $this->report('r1', self::REPORTER);
        $this->withdrawFromQueue(['r1']);
        DB::listen(function ($query) {
            if (str_starts_with($query->sql, 'select') && str_contains($query->sql, 'report') && str_contains($query->sql, 'outcome')) {
                throw new QueryException($query->connectionName, $query->sql, [], new \Exception('no such column'));
            }
        });

        $this->onPage()->get('/item/'.self::ITEM.'/withdrawn')->assertOk()
            ->assertDontSee('action="/moderation/items/restore"', false)->assertSee('could not check');
    }

    public function test_restoring_an_item_that_is_live_lands_on_its_page_with_the_message(): void
    {
        $this->restore()->assertRedirect('/item/'.self::ITEM)->assertSessionHas('featureState', fn (array $s) => $s['ok'] === false);
    }

    public function test_restoring_an_item_that_does_not_exist_lands_on_the_queue_with_the_message(): void
    {
        $this->signedIn()->post('/moderation/items/restore', ['item_id' => 'missing'])->assertRedirect('/moderation')
            ->assertSessionHas('reportsState', fn (array $s) => $s['ok'] === false);
    }

    public function test_a_non_moderator_gets_a_403_and_nothing_changes(): void
    {
        $this->report('r1', self::REPORTER);
        $this->withdrawFromQueue(['r1']);
        DB::table('user_capability')->where('user_id', self::MODERATOR)->delete();

        $this->restore()->assertForbidden();

        $this->assertNotNull(DB::table('item')->where('id', self::ITEM)->value('deleted_at'));
        $this->assertSame('upheld', DB::table('report')->where('id', 'r1')->value('outcome'));
    }

    public function test_a_signed_out_visitor_gets_a_403_and_a_moderator_without_a_code_is_sent_to_enter_one(): void
    {
        $this->report('r1', self::REPORTER);
        $this->withdrawFromQueue(['r1']);
        $this->requireSecondFactor();

        $this->restore()->assertRedirect('/account/verify?next=%2Fmoderation');
        $this->flushSession()->post('/moderation/items/restore', ['item_id' => self::ITEM])->assertForbidden();

        $this->assertNotNull(DB::table('item')->where('id', self::ITEM)->value('deleted_at'));
        $this->assertSame('upheld', DB::table('report')->where('id', 'r1')->value('outcome'));
    }

    public function test_the_restore_form_carries_a_csrf_token(): void
    {
        $this->report('r1', self::REPORTER);
        $this->withdrawFromQueue(['r1']);

        $html = $this->onPage()->get('/item/'.self::ITEM.'/withdrawn')->getContent();

        $this->assertMatchesRegularExpression('#action="/moderation/items/restore".*?name="_token"#s', $html);
    }

    public function test_the_undo_appears_straight_after_withdrawing_and_restores_from_the_queue(): void
    {
        $this->report('r1', self::REPORTER);
        $this->withdrawFromQueue(['r1']);

        $html = $this->signedIn()->get('/moderation')->assertOk()->getContent();
        $this->assertStringContainsString('Withdrew An item and closed 1 report.', $html);
        $this->assertMatchesRegularExpression('#action="/moderation/items/restore".*?value="'.self::ITEM.'".*?>Undo</button>#s', $html);

        $this->restore(['from' => 'queue', 'title' => 'An item'])->assertRedirect('/moderation')
            ->assertSessionHas('reportsState', ['ok' => true, 'message' => 'Put An item back in the gallery. Its reports are open again.']);
        $this->assertNull(DB::table('item')->where('id', self::ITEM)->value('deleted_at'));
    }
}
