<?php

namespace Tests\Feature\Moderation;

use App\Data\Data;
use App\Data\DataException;
use App\Domain\Account\Caller;
use App\Domain\Moderation\AuthorMerge;
use App\Domain\Moderation\MapOwnership;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsMapRows;

/**
 * Who may ask for, read and decide requests to own a map or an author, and
 * who may merge authors, now that the domain code holds the rules Postgres's
 * grants and row policies held (#1011).
 */
class MapOwnershipTest extends ModerationTestCase
{
    use SeedsMapRows;

    private const ASKER = '11111111-1111-1111-1111-111111111111';

    private const STRANGER = '22222222-2222-2222-2222-222222222222';

    private const COMET = 'aaaaaaaa-0000-4000-8000-000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->grantCapability();
        $this->seedMap(self::COMET, 'Comet 1.0', 'comet');
    }

    private function openRequest(string $by, array $target): string
    {
        return (string) DB::table('map_ownership_request')->insertGetId($target + [
            'requested_by' => $by, 'requested_by_name' => 'Asker', 'state' => 'open', 'created_at' => '2026-10-01 10:00:00.000000',
        ]);
    }

    public function test_the_data_client_refuses_the_author_and_ownership_tables(): void
    {
        foreach (['author_alias', 'author_owner', 'map_ownership_request'] as $table) {
            foreach ([Data::anon(), Data::forUser(self::MODERATOR, 'aal1'), Data::admin()] as $client) {
                try {
                    $client->from($table)->select('*')->get();
                    $this->fail($client->role().' read '.$table);
                } catch (DataException $e) {
                    $this->assertSame('PGRST205', $e->errorCode);
                }
            }
        }
    }

    public function test_an_account_asks_only_for_itself(): void
    {
        $this->assertSame('notSaved', MapOwnership::ask(Caller::account(self::STRANGER, 'aal1'), self::ASKER, self::COMET, null, null));
        $this->assertSame('notSaved', MapOwnership::ask(Caller::nobody(), self::ASKER, self::COMET, null, null));
        $this->assertSame('notSaved', MapOwnership::ask(Caller::server(), self::ASKER, self::COMET, null, null));
        $this->assertSame('notSaved', MapOwnership::ask(null, self::ASKER, self::COMET, null, null));
        $this->assertSame(0, DB::table('map_ownership_request')->count());

        $this->assertSame('sent', MapOwnership::ask(Caller::account(self::ASKER, 'aal1'), self::ASKER, self::COMET, null, null));
        $this->assertSame('sent', MapOwnership::ask(Caller::account(self::MODERATOR, 'aal1'), self::MODERATOR, self::COMET, null, null));

        $this->assertSame([[self::ASKER, 'open', 'Unknown'], [self::MODERATOR, 'open', 'Unknown']], DB::table('map_ownership_request')->orderBy('id')
            ->get()->map(fn ($r) => [$r->requested_by, $r->state, $r->requested_by_name])->all());
    }

    public function test_one_open_request_per_account_per_map_and_per_author(): void
    {
        $asker = Caller::account(self::ASKER, 'aal1');

        $this->assertSame('sent', MapOwnership::ask($asker, self::ASKER, null, 'beherith', null));
        $this->assertSame('already', MapOwnership::ask($asker, self::ASKER, null, 'beherith', 'again'));
        // Somebody else may ask for the same author.
        $this->assertSame('sent', MapOwnership::ask(Caller::account(self::STRANGER, 'aal1'), self::STRANGER, null, 'beherith', null));
        // Once decided, the asker may ask again.
        DB::table('map_ownership_request')->where('requested_by', self::ASKER)->update(['state' => 'declined']);
        $this->assertSame('sent', MapOwnership::ask($asker, self::ASKER, null, 'beherith', null));
        $this->assertSame(3, DB::table('map_ownership_request')->count());
    }

    public function test_a_request_keeps_the_table_checks(): void
    {
        $asker = Caller::account(self::ASKER, 'aal1');

        $this->assertSame('notSaved', MapOwnership::ask($asker, self::ASKER, null, null, null));
        $this->assertSame('notSaved', MapOwnership::ask($asker, self::ASKER, null, '   ', null));
        $this->assertSame('notSaved', MapOwnership::ask($asker, self::ASKER, null, str_repeat('k', 257), null));
        $this->assertSame('notSaved', MapOwnership::ask($asker, self::ASKER, null, 'beherith', str_repeat('n', 2001)));
        $this->assertSame(0, DB::table('map_ownership_request')->count());
        $this->assertSame('sent', MapOwnership::ask($asker, self::ASKER, null, str_repeat('k', 256), str_repeat('n', 2000)));
    }

    public function test_requests_are_read_only_by_their_asker_and_moderators(): void
    {
        $this->openRequest(self::ASKER, ['map_id' => self::COMET]);
        $this->openRequest(self::STRANGER, ['author_key' => 'beherith']);

        $this->assertSame([], MapOwnership::requests(null)->pluck('r.requested_by')->all());
        $this->assertSame([], MapOwnership::requests(Caller::nobody())->pluck('r.requested_by')->all());
        $this->assertSame([self::ASKER], MapOwnership::requests(Caller::account(self::ASKER, 'aal1'))->pluck('r.requested_by')->all());
        $this->assertSame([self::ASKER, self::STRANGER], MapOwnership::requests(Caller::account(self::MODERATOR, 'aal1'))->orderBy('r.id')->pluck('r.requested_by')->all());
    }

    public function test_only_a_moderator_decides(): void
    {
        $id = $this->openRequest(self::ASKER, ['map_id' => self::COMET]);

        foreach ([Caller::account(self::STRANGER, 'aal1'), Caller::account(self::ASKER, 'aal1'), Caller::nobody(), Caller::server(), null] as $session) {
            $this->assertTrue(MapOwnership::decideRequest($session, self::ASKER, $id, true));
        }
        $this->assertSame('open', DB::table('map_ownership_request')->value('state'));
        $this->assertNull(DB::table('map')->value('owner_user_id'));

        $this->assertTrue(MapOwnership::decideRequest(Caller::account(self::MODERATOR, 'aal1'), self::MODERATOR, $id, true));
        $request = DB::table('map_ownership_request')->first();
        $this->assertSame(['approved', self::MODERATOR], [$request->state, $request->decided_by]);
        $this->assertNotNull($request->decided_at);
        $this->assertSame(self::ASKER, DB::table('map')->value('owner_user_id'));
    }

    public function test_a_decided_request_is_not_decided_again(): void
    {
        $id = $this->openRequest(self::ASKER, ['author_key' => 'beherith']);
        $moderator = Caller::account(self::MODERATOR, 'aal1');

        $this->assertTrue(MapOwnership::decideRequest($moderator, self::MODERATOR, $id, false));
        $this->assertTrue(MapOwnership::decideRequest($moderator, self::MODERATOR, $id, true));

        $this->assertSame('declined', DB::table('map_ownership_request')->value('state'));
        $this->assertSame(0, DB::table('author_owner')->count());
    }

    public function test_only_a_moderator_merges_and_withdraws_a_merge(): void
    {
        $this->seedCredits(self::COMET, [['Beherith', 'beherith'], ['Bherith', 'bherith']]);
        DB::table('author_alias')->insert(['from_key' => 'old', 'to_key' => 'beherith', 'set_at' => '2026-10-01 10:00:00.000000']);

        foreach ([Caller::account(self::STRANGER, 'aal1'), Caller::nobody(), Caller::server(), null] as $session) {
            $this->assertSame('refused', AuthorMerge::merge($session, 'beherith', ['bherith'], '', ''));
            $this->assertFalse(AuthorMerge::unmerge($session, 'old'));
        }
        $this->assertSame(['old'], DB::table('author_alias')->pluck('from_key')->all());

        $moderator = Caller::account(self::MODERATOR, 'aal1');
        $this->assertSame('merged', AuthorMerge::merge($moderator, 'beherith', ['bherith'], '', ''));
        $this->assertTrue(AuthorMerge::unmerge($moderator, 'old'));
        $this->assertSame(['bherith'], DB::table('author_alias')->pluck('from_key')->all());
    }

    public function test_a_merge_keeps_the_alias_checks(): void
    {
        $moderator = Caller::account(self::MODERATOR, 'aal1');

        $this->assertSame('refused', AuthorMerge::merge($moderator, 'beherith', [str_repeat('k', 257)], '', ''));
        $this->assertSame('refused', AuthorMerge::merge($moderator, str_repeat('k', 257), ['bherith'], '', ''));
        $this->assertSame('refused', AuthorMerge::merge($moderator, 'beherith', ['bherith'], '', str_repeat('n', 2001)));
        $this->assertSame(0, DB::table('author_alias')->count());
    }

    public function test_anybody_reads_the_recorded_merges(): void
    {
        DB::table('author_alias')->insert([
            ['from_key' => 'b', 'to_key' => 'c', 'note' => 'same person', 'set_at' => '2026-10-01 10:00:00.000000'],
            ['from_key' => 'a', 'to_key' => 'b', 'note' => null, 'set_at' => '2026-10-02 10:00:00.000000'],
        ]);

        $this->assertSame([
            ['fromKey' => 'a', 'toKey' => 'b', 'note' => null, 'setAt' => '2026-10-02T10:00:00+00:00', 'chained' => true],
            ['fromKey' => 'b', 'toKey' => 'c', 'note' => 'same person', 'setAt' => '2026-10-01T10:00:00+00:00', 'chained' => false],
        ], AuthorMerge::aliases());
    }
}
