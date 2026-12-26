<?php

namespace Tests\Feature\Gallery;

use App\Domain\Container\Container;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use PDOException;
use Tests\TestCase;

/** What the item page says after a report (#1045). */
class ItemReportTest extends TestCase
{
    use RefreshDatabase;

    private const ITEM = '11111111-1111-4111-8111-111111111111';

    private const PAGE = '/item/'.self::ITEM;

    private const THANKS = 'Reported. Thank you.';

    private const NO_REASON = 'Say what is wrong, in a sentence or two.';

    private const NOT_SAVED = 'That could not be sent. Try again in a few minutes.';

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('item')->insert([
            'id' => self::ITEM, 'kind' => 'preset', 'kind_version' => Container::SUPPORTED_KIND_VERSIONS['preset'], 'title' => 'Lobster rush',
            'description' => '', 'game_name' => null, 'map_name' => null, 'tags' => '[]',
            'container' => json_encode(['format' => 'coilbox', 'container' => 1, 'kind' => 'preset', 'kindVersion' => 1, 'payload' => new \stdClass]),
            'author_id' => 'aaaaaaaa-0000-4000-8000-00000000000a', 'author_name' => 'Owner',
            'created_at' => '2026-11-01 10:00:00.000000', 'updated_at' => '2026-11-01 10:00:00.000000', 'import_count' => 0,
        ]);
    }

    public function test_a_kept_report_is_thanked(): void
    {
        $this->report('Spam')->assertSee(self::THANKS);

        $this->assertSame(['Spam'], DB::table('report')->pluck('reason')->all());
    }

    public function test_a_report_counts_for_the_item_in_the_address_whatever_the_form_sends(): void
    {
        $other = '22222222-2222-4222-8222-222222222222';
        DB::table('item')->insert((array) DB::table('item')->where('id', self::ITEM)->first(['kind', 'kind_version', 'title', 'description', 'game_name', 'map_name', 'tags', 'container', 'author_id', 'author_name', 'created_at', 'updated_at', 'import_count']) + ['id' => $other]);

        $this->post(self::PAGE.'/report', ['reason' => 'Spam', 'item_id' => $other]);

        $this->assertSame([self::ITEM], DB::table('report')->pluck('item_id')->all());
    }

    public function test_a_second_report_while_one_is_open_is_thanked_and_dropped(): void
    {
        $this->report('Spam');
        $this->report('Spam again')->assertSee(self::THANKS);

        $this->assertSame(['Spam'], DB::table('report')->pluck('reason')->all());
    }

    public function test_a_failed_save_says_so_and_keeps_the_reason(): void
    {
        Exceptions::fake();
        DB::connection()->beforeExecuting(function (string $query, array $bindings) {
            if (preg_match('/^insert into .report./', $query)) {
                throw new QueryException('testing', $query, $bindings, new PDOException('disk full'));
            }
        });

        $this->report('It is spam')
            ->assertSee(self::NOT_SAVED)
            ->assertSee('>It is spam</textarea>', false)
            ->assertDontSee(self::THANKS);

        Exceptions::assertReported(QueryException::class);
    }

    public function test_a_reason_of_only_spaces_is_asked_for_again(): void
    {
        $this->report('   ')
            ->assertSee(self::NO_REASON)
            ->assertDontSee(self::THANKS);

        $this->assertSame(0, DB::table('report')->count());
    }

    /** Sends a report from the item's page and returns the page it comes back to. */
    private function report(string $reason)
    {
        return $this->from(self::PAGE)->followingRedirects()->post(self::PAGE.'/report', ['reason' => $reason]);
    }
}
