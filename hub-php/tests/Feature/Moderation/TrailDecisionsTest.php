<?php

namespace Tests\Feature\Moderation;

use App\Domain\Moderation\Decisions;
use App\Domain\Replays\LobbyServerOwnership;
use App\Domain\Widgets\WidgetOwnership;
use App\Supabase\Supabase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;

/** Decisions on reports and ownership requests, on `/moderation/trail` and `/moderation/ownership` (#783). */
class TrailDecisionsTest extends ModerationTestCase
{
    use RefreshDatabase;

    private const GAME = 'aaaaaaaa-1111-4000-8000-000000000001';

    private const MAP = 'aaaaaaaa-1111-4000-8000-000000000002';

    private const WIDGET = 'bbbbbbbb-2222-4000-8000-000000000001';

    private const ITEM = 'eeeeeeee-1111-4000-8000-000000000001';

    private const ASKER = 'dddddddd-0000-4000-8000-00000000000b';

    private const OTHER_MODERATOR = 'dddddddd-0000-4000-8000-00000000000d';

    private const AT = '2026-10-01 10:00:00.000000';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.games_store' => 'mariadb',
            'hub.maps_store' => 'mariadb',
            'hub.pictures_store' => 'mariadb',
            'hub.mirrors_store' => 'mariadb',
            'hub.items_store' => 'mariadb',
        ]);
        DB::table('game')->insert([
            'id' => self::GAME, 'shortname' => 'byar', 'display_name' => 'Beyond All Reason', 'links' => '[]', 'conquest_factions' => '[]',
            'created_at' => self::AT, 'updated_at' => self::AT,
        ]);
        DB::table('map')->insert([
            'id' => self::MAP, 'map_name' => 'Comet Catcher', 'slug' => 'comet-catcher', 'width_elmos' => 6144, 'height_elmos' => 6144, 'world_height_min' => -10.0,
            'world_height_max' => 300.0, 'appearance' => '{}', 'curated_tags' => '[]', 'source_hash' => 'h', 'source_archive' => 'Comet Catcher',
            'catalog_version' => 1, 'facts_digest' => 'd', 'seen_at' => self::AT, 'created_at' => self::AT, 'updated_at' => self::AT,
        ]);
        $source = 'https://gist.githubusercontent.com/someone/abc/raw/unit_stats.lua';
        DB::table('widget')->insert([
            'id' => self::WIDGET, 'source_url' => $source, 'source_key' => hash('sha256', $source),
            'title' => 'Unit stats', 'description' => 'Shows unit stats', 'author' => 'Someone', 'licence' => 'GPL-2.0-or-later',
            'state' => 'listed', 'sha256' => str_repeat('ab', 32), 'size' => 100,
            'fetched_at' => self::AT, 'created_at' => self::AT, 'updated_at' => self::AT,
        ]);
        DB::table('item')->insert([
            'id' => self::ITEM, 'kind' => 'preset', 'kind_version' => 1, 'title' => 'Turtle preset', 'description' => '', 'tags' => '[]', 'container' => '{}',
            'author_id' => self::ASKER, 'author_name' => 'Asker', 'created_at' => self::AT, 'updated_at' => self::AT,
        ]);
        foreach ([self::ASKER => 'Asker', self::MODERATOR => 'Moddy', self::OTHER_MODERATOR => 'Other Mod'] as $id => $name) {
            DB::table('profile')->insert(['user_id' => $id, 'display_name' => $name, 'created_at' => self::AT, 'updated_at' => self::AT]);
        }
        DB::table('user_capability')->insert(['user_id' => self::MODERATOR, 'capability' => 'can_moderate', 'granted_at' => self::AT]);
        $this->supabase(['/auth/v1/user' => fn (Request $r) => self::reply([
            'id' => substr($r->header('Authorization')[0], strlen('Bearer ')),
            'factors' => [], 'email' => 'x@example.test', 'user_metadata' => [],
        ])]);
        $server = DB::table('lobby_server')->insertGetId(['label' => 'Beyond All Reason', 'slug' => 'bar', 'created_by' => self::MODERATOR, 'created_at' => self::AT]);

        $request = fn (string $state, string $day, ?string $by) => [
            'requested_by' => self::ASKER, 'requested_by_name' => 'Asker', 'note' => 'please', 'state' => $state,
            'created_at' => '2026-11-01 10:00:00.000000',
            'decided_by' => $by, 'decided_at' => $by === null ? null : "2026-11-{$day} 10:00:00.000000",
        ];
        DB::table('game_ownership_request')->insert(['game_id' => self::GAME] + $request('approved', '10', self::MODERATOR));
        DB::table('widget_ownership_request')->insert(['widget_id' => self::WIDGET] + $request('declined', '12', self::OTHER_MODERATOR));
        // Still open, so nobody has decided it.
        DB::table('map_ownership_request')->insert(['map_id' => self::MAP] + $request('open', '13', null));
        // Approved on arrival, by nobody.
        DB::table('player_claim')->insert([
            'lobby_server_id' => $server, 'account_id' => 4001, 'user_id' => self::ASKER, 'requested_by_name' => 'Asker',
            'state' => 'approved', 'created_at' => '2026-11-02 10:00:00.000000',
        ]);

        $report = fn (string $id, array $about, string $outcome, string $day, string $by) => DB::table('report')->insert([
            'id' => $id, 'reason' => 'bad', 'created_at' => self::AT, 'outcome' => $outcome,
            'handled_at' => "2026-11-{$day} 10:00:00.000000", 'handled_by' => $by,
        ] + $about);
        $report('00000000-0000-4000-8000-000000000001', ['item_id' => self::ITEM], 'upheld', '11', self::MODERATOR);
        $report('00000000-0000-4000-8000-000000000002', ['map_id' => self::MAP], 'dismissed', '14', self::OTHER_MODERATOR);
        $report('00000000-0000-4000-8000-000000000003', ['map_id' => self::MAP], 'dismissed', '14', self::OTHER_MODERATOR);
        // Still open.
        DB::table('report')->insert(['id' => '00000000-0000-4000-8000-000000000004', 'item_id' => self::ITEM, 'reason' => 'bad', 'created_at' => self::AT]);
    }

    private function as(string $userId): static
    {
        return $this->withSession(['supabase' => [
            'access_token' => $userId, 'refresh_token' => 'refresh', 'expires_at' => time() + 3600, 'user_id' => $userId, 'aal' => 'aal1',
        ]]);
    }

    public function test_the_trail_lists_report_and_ownership_decisions_newest_first_with_who_and_a_link(): void
    {
        $html = $this->as(self::MODERATOR)->get('/moderation/trail')->assertOk()
            ->assertSeeInOrder(['Comet Catcher', 'Unit stats', 'Turtle preset', 'Game: byar'])
            ->assertSee('href="/map/comet-catcher"', false)
            ->assertSee('href="/widget/'.self::WIDGET.'"', false)
            ->assertSee('href="/item/'.self::ITEM.'"', false)
            ->assertSee('href="/games/byar"', false)
            ->assertSee('>Dismissed</span>, 2 reports. Report on a map.', false)
            ->assertSee('>Upheld</span>. Report on an item.', false)
            ->assertSee('>Declined</span>. Ownership of widget.', false)
            ->assertSee('>Approved</span>. Ownership of game.', false)
            ->assertSee('2026-11-14 10:00')
            ->getContent();

        $this->assertStringContainsString('href="/moderation/trail?account='.self::OTHER_MODERATOR.'"', $html);
        $this->assertStringContainsString('by Other Mod</a>', $html);
        $this->assertStringContainsString('by Moddy</a>', $html);
        // A request still open and one approved on arrival were decided by nobody.
        $this->assertStringNotContainsString('Player page', $html);
    }

    public function test_the_list_is_cut_to_the_trail_page_size_with_the_newest_kept(): void
    {
        $supabase = Supabase::admin();
        $result = Decisions::recent($supabase, $supabase, 2);

        $this->assertSame(['Comet Catcher', 'Widget: Unit stats'], array_column($result['rows'], 'what'));
    }

    /** A decided request of any kind, in the shape every ownership table shares. */
    private function decided(string $state, string $at, string $by): array
    {
        return [
            'requested_by' => self::ASKER, 'requested_by_name' => 'Asker', 'note' => 'please', 'state' => $state,
            'created_at' => '2026-11-01 10:00:00.000000', 'decided_by' => $by, 'decided_at' => $at,
        ];
    }

    public function test_map_author_lobby_server_and_player_claim_decisions_are_listed(): void
    {
        $server = (int) DB::table('lobby_server')->value('id');
        DB::table('map_ownership_request')->insert(['map_id' => self::MAP] + $this->decided('declined', '2026-11-20 10:00:00.000000', self::OTHER_MODERATOR));
        DB::table('map_ownership_request')->insert(['author_key' => 'beherith'] + $this->decided('approved', '2026-11-21 10:00:00.000000', self::MODERATOR));
        DB::table('lobby_server_ownership_request')->insert(['lobby_server_id' => $server] + $this->decided('approved', '2026-11-22 10:00:00.000000', self::MODERATOR));
        DB::table('player_claim')->insert([
            'lobby_server_id' => $server, 'account_id' => 4002, 'user_id' => self::ASKER, 'requested_by_name' => 'Asker', 'state' => 'declined',
            'created_at' => '2026-11-01 10:00:00.000000', 'decided_by' => self::OTHER_MODERATOR, 'decided_at' => '2026-11-23 10:00:00.000000',
        ]);

        $this->as(self::MODERATOR)->get('/moderation/trail')->assertOk()
            ->assertSeeInOrder(['Player page: account 4002 on Beyond All Reason', 'Lobby server: Beyond All Reason', 'Every map by beherith', 'Map: Comet Catcher'])
            ->assertSee('>Declined</span>. Ownership of player page.', false)
            ->assertSee('>Approved</span>. Ownership of lobby server.', false)
            ->assertSee('>Approved</span>. Ownership of an author.', false)
            ->assertSee('>Declined</span>. Ownership of map.', false)
            ->assertSee('href="/servers/bar"', false)
            ->assertSee('href="/maps?author=beherith"', false)
            ->assertSee('href="/players/bar/4002"', false);
    }

    public function test_a_decision_on_a_widget_taken_down_since_is_still_listed_without_a_link(): void
    {
        DB::table('widget')->where('id', self::WIDGET)->update(['state' => 'removed']);

        $html = $this->as(self::MODERATOR)->get('/moderation/trail')->assertOk()
            ->assertSee('Widget: Unit stats (no longer listed)')
            ->getContent();

        $this->assertStringNotContainsString('href="/widget/', $html);
        // The ownership queue still leaves out a widget that is not listed.
        $this->as(self::MODERATOR)->get('/moderation/ownership?state=declined')->assertOk()->assertDontSee('Unit stats');
    }

    public function test_two_decisions_in_one_second_come_newest_first(): void
    {
        $server = (int) DB::table('lobby_server')->value('id');
        DB::table('lobby_server_ownership_request')->insert(['lobby_server_id' => $server] + $this->decided('approved', '2026-11-25 10:00:00.100000', self::MODERATOR));
        DB::table('lobby_server_ownership_request')->insert(['lobby_server_id' => $server] + $this->decided('declined', '2026-11-25 10:00:00.900000', self::OTHER_MODERATOR));

        $supabase = Supabase::admin();
        $rows = Decisions::recent($supabase, $supabase, 2)['rows'];

        $this->assertSame(['Other Mod', 'Moddy'], array_column($rows, 'by_name'));
    }

    public function test_each_ownership_table_is_read_for_no_more_than_the_limit(): void
    {
        $server = (int) DB::table('lobby_server')->value('id');
        foreach (range(1, 3) as $second) {
            DB::table('lobby_server_ownership_request')->insert(['lobby_server_id' => $server] + $this->decided('approved', "2026-11-26 10:00:0{$second}.000000", self::MODERATOR));
        }

        $newest = LobbyServerOwnership::requests(['approved', 'declined'], 2);

        $this->assertCount(2, $newest);
        $this->assertSame(['2026-11-26T10:00:03.000000Z', '2026-11-26T10:00:02.000000Z'], array_column($newest, 'decided_at'));
        $this->assertCount(1, WidgetOwnership::requests(['approved', 'declined'], 1));
    }

    public function test_reports_closed_together_count_once_against_the_limit(): void
    {
        // A third report in the newest batch. Read as raw reports, three would fill a limit of three.
        DB::table('report')->insert(['id' => '00000000-0000-4000-8000-000000000005', 'map_id' => self::MAP, 'reason' => 'bad', 'created_at' => self::AT,
            'outcome' => 'dismissed', 'handled_at' => '2026-11-14 10:00:00.000000', 'handled_by' => self::OTHER_MODERATOR]);

        $supabase = Supabase::admin();
        $rows = Decisions::recent($supabase, $supabase, 3)['rows'];

        $this->assertSame(['Comet Catcher', 'Widget: Unit stats', 'Turtle preset'], array_column($rows, 'what'));
        $this->assertSame(3, $rows[0]['count']);
    }

    public function test_a_decision_by_an_account_with_no_profile_says_unknown(): void
    {
        DB::table('profile')->where('user_id', self::OTHER_MODERATOR)->delete();

        $this->as(self::MODERATOR)->get('/moderation/trail')->assertOk()->assertSee('by Unknown</a>', false);
    }

    public function test_an_accounts_trail_stays_about_pictures(): void
    {
        $this->as(self::MODERATOR)->get('/moderation/trail?account='.self::MODERATOR)->assertOk()
            ->assertDontSee('Report and ownership decisions');
    }

    public function test_a_non_moderator_is_refused_the_trail(): void
    {
        $this->as(self::ASKER)->get('/moderation/trail')->assertNotFound();
    }

    public function test_decided_ownership_requests_say_who_decided_them(): void
    {
        $this->as(self::MODERATOR)->get('/moderation/ownership?state=approved')->assertOk()
            ->assertSee('Approved by Moddy,');
        $this->as(self::MODERATOR)->get('/moderation/ownership?state=declined')->assertOk()
            ->assertSee('Declined by Other Mod,');
        $this->as(self::MODERATOR)->get('/moderation/ownership')->assertOk()
            ->assertDontSee('Approved by')->assertDontSee('Declined by');
    }
}
