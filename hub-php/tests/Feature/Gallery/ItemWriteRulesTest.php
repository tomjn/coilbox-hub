<?php

namespace Tests\Feature\Gallery;

use App\Domain\Account\Caller;
use App\Domain\Account\NotAllowed;
use App\Domain\Container\Container;
use App\Domain\Gallery\ItemWrites;
use Closure;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Who may write to an item or a report (#991), path by path. These are the
 * rules Postgres's policies held: a stranger changes nothing, the author
 * changes the words and withdraws, and a moderator does both and also
 * features, decides reports and puts items back.
 */
class ItemWriteRulesTest extends TestCase
{
    use RefreshDatabase;

    private const OWNER = 'aaaaaaaa-0000-4000-8000-00000000000a';

    private const STRANGER = 'bbbbbbbb-0000-4000-8000-00000000000b';

    private const MODERATOR = 'cccccccc-cccc-cccc-cccc-cccccccccccc';

    private const ITEM = '11111111-1111-4111-8111-111111111111';

    private const REPORT = '55555555-5555-4555-8555-555555555555';

    private const AT = '2026-11-03 10:00:00.000000';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(ValidateCsrfToken::class);
        DB::table('user_capability')->insert(['user_id' => self::MODERATOR, 'capability' => 'can_moderate', 'granted_at' => '2026-10-01 10:00:00.000000']);
        DB::table('item')->insert([
            'id' => self::ITEM, 'kind' => 'preset', 'kind_version' => Container::SUPPORTED_KIND_VERSIONS['preset'], 'title' => 'Lobster rush',
            'description' => '', 'game_name' => null, 'map_name' => null, 'tags' => '[]',
            'container' => json_encode(['format' => 'coilbox', 'container' => 1, 'kind' => 'preset', 'kindVersion' => 1, 'payload' => new \stdClass]),
            'author_id' => self::OWNER, 'author_name' => 'Owner',
            'created_at' => '2026-11-01 10:00:00.000000', 'updated_at' => '2026-11-01 10:00:00.000000', 'import_count' => 0,
        ]);
        DB::table('report')->insert(['id' => self::REPORT, 'item_id' => self::ITEM, 'reason' => 'Spam', 'created_at' => '2026-11-02 10:00:00.000000']);
    }

    /**
     * Each write path: who may use it, how to set the item up for it, where
     * it posts, what it sends, and whether its write landed.
     *
     * @return array<string, array{list<string>, Closure(): void, string, array<string, mixed>, Closure(): bool}>
     */
    public static function writes(): array
    {
        $item = fn () => DB::table('item')->where('id', self::ITEM)->first();
        $report = fn () => DB::table('report')->where('id', self::REPORT)->first();
        $none = fn () => null;
        $withdrawnByQueue = function () {
            DB::table('item')->where('id', self::ITEM)->update(['deleted_at' => self::AT]);
            DB::table('report')->where('id', self::REPORT)->update(['handled_at' => self::AT, 'handled_by' => self::MODERATOR, 'outcome' => 'upheld']);
        };
        $dismissed = fn () => DB::table('report')->where('id', self::REPORT)->update(['handled_at' => self::AT, 'handled_by' => self::MODERATOR, 'outcome' => 'dismissed']);

        return [
            'saving the words' => [['owner', 'moderator'], $none, '/item/'.self::ITEM.'/edit', ['title' => 'Changed', 'description' => '', 'tags' => ''],
                fn () => $item()->title === 'Changed'],
            'withdrawing' => [['owner', 'moderator'], $none, '/item/'.self::ITEM.'/withdraw', ['withdrawn' => 'true'],
                fn () => $item()->deleted_at !== null],
            'putting it back' => [['owner', 'moderator'], fn () => DB::table('item')->where('id', self::ITEM)->update(['deleted_at' => self::AT]),
                '/item/'.self::ITEM.'/withdraw', ['withdrawn' => 'false'], fn () => $item()->deleted_at === null],
            'featuring' => [['moderator'], $none, '/item/'.self::ITEM.'/feature', ['id' => self::ITEM, 'featured' => 'true'],
                fn () => $item()->featured_at !== null],
            'withdrawing from the report queue' => [['moderator'], $none, '/moderation/reports',
                ['report_id' => self::REPORT, 'item_id' => self::ITEM, 'withdraw' => 'true'], fn () => $item()->deleted_at !== null && $report()->outcome === 'upheld'],
            'dismissing a report' => [['moderator'], $none, '/moderation/reports', ['report_id' => self::REPORT, 'item_id' => self::ITEM, 'outcome' => 'dismissed'],
                fn () => $report()->outcome === 'dismissed'],
            'reopening a dismissed report' => [['moderator'], $dismissed, '/moderation/reports/reopen', ['report_id' => self::REPORT],
                fn () => $report()->handled_at === null],
            'putting back a withdrawal the queue made' => [['moderator'], $withdrawnByQueue, '/moderation/items/restore', ['item_id' => self::ITEM],
                fn () => $item()->deleted_at === null && $report()->handled_at === null],
        ];
    }

    /**
     * @param  list<string>  $may
     * @param  Closure(): void  $setUp
     * @param  array<string, mixed>  $body
     * @param  Closure(): bool  $landed
     */
    #[DataProvider('writes')]
    public function test_a_stranger_changes_nothing(array $may, Closure $setUp, string $path, array $body, Closure $landed): void
    {
        $setUp();
        $before = [DB::table('item')->get()->all(), DB::table('report')->get()->all()];

        $this->signedInAs(self::STRANGER)->post($path, $body);
        $this->assertEquals($before, [DB::table('item')->get()->all(), DB::table('report')->get()->all()]);

        // Signed out changes nothing either.
        $this->flushSession();
        $this->post($path, $body);
        $this->assertEquals($before, [DB::table('item')->get()->all(), DB::table('report')->get()->all()]);
    }

    /**
     * @param  list<string>  $may
     * @param  Closure(): void  $setUp
     * @param  array<string, mixed>  $body
     * @param  Closure(): bool  $landed
     */
    #[DataProvider('writes')]
    public function test_the_author_changes_what_an_author_may(array $may, Closure $setUp, string $path, array $body, Closure $landed): void
    {
        $setUp();
        $this->signedInAs(self::OWNER)->post($path, $body);

        $this->assertSame(in_array('owner', $may, true), $landed());
    }

    /**
     * @param  list<string>  $may
     * @param  Closure(): void  $setUp
     * @param  array<string, mixed>  $body
     * @param  Closure(): bool  $landed
     */
    #[DataProvider('writes')]
    public function test_a_moderator_changes_any_item(array $may, Closure $setUp, string $path, array $body, Closure $landed): void
    {
        $setUp();
        $this->signedInAs(self::MODERATOR)->post($path, $body);

        $this->assertTrue($landed());
    }

    public function test_only_a_moderator_session_features(): void
    {
        foreach ([null, Caller::nobody(), Caller::account(self::STRANGER, 'aal1'), Caller::account(self::OWNER, 'aal1'), Caller::server()] as $session) {
            try {
                ItemWrites::feature(self::ITEM, $session, true);
                $this->fail('featured without moderating');
            } catch (NotAllowed) {
                $this->assertNull(DB::table('item')->where('id', self::ITEM)->value('featured_at'));
            }
        }
        $this->assertTrue(ItemWrites::feature(self::ITEM, Caller::account(self::MODERATOR, 'aal1'), true));
    }

    public function test_anybody_may_report_and_a_second_open_report_is_dropped(): void
    {
        $this->post('/item/'.self::ITEM.'/report', ['reason' => 'Again'])->assertRedirect();
        $this->assertSame(1, DB::table('report')->count());

        DB::table('report')->update(['handled_at' => self::AT, 'outcome' => 'dismissed']);
        $this->signedInAs(self::STRANGER)->post('/item/'.self::ITEM.'/report', ['reason' => 'Still spam'])->assertRedirect();
        $this->assertSame(['Spam', 'Still spam'], DB::table('report')->orderBy('created_at')->pluck('reason')->all());
        $this->assertSame(self::STRANGER, DB::table('report')->where('reason', 'Still spam')->value('reporter_id'));
    }

    public function test_a_report_on_nothing_is_not_kept(): void
    {
        DB::table('report')->delete();
        $this->post('/item/99999999-9999-4999-8999-999999999999/report', ['reason' => 'Ghost'])->assertRedirect();
        $this->post('/item/not-an-id/report', ['reason' => 'Ghost'])->assertRedirect();

        $this->assertSame(0, DB::table('report')->count());
    }
}
