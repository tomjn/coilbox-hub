<?php

namespace Tests\Feature\Games;

use App\Data\Data;
use App\Data\DataException;
use App\Domain\Games\Query;
use App\Domain\Games\Sides;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\TestCase;

/**
 * The game catalogue read and written in MariaDB: PostgREST's answers, row
 * level security and grants, as the code that calls the data client sees them.
 */
class LocalCatalogueTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameCatalogue;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalogue();
    }

    public function test_reads_answer_in_postgrest_shapes(): void
    {
        $game = Data::anon()->from('game')
            ->select('shortname,start_units,links,created_at,game_version(version,last_seen_at,reported_in_full),game_faction(key,name)')
            ->eq('shortname', 'BA')
            ->order('last_seen_at', ascending: false, foreignTable: 'game_version')
            ->limit(1, foreignTable: 'game_version')
            ->maybeSingle();

        $this->assertSame([
            'shortname' => 'BA',
            'start_units' => ['armcom', 'corcom'],
            'links' => [],
            'created_at' => '2026-08-21T10:00:00+00:00',
            // PostgREST moves an embed with a limit or order to the front, and
            // an embedded row is jsonb, so its keys are shortest first.
            'game_version' => [['version' => '2.0', 'last_seen_at' => '2026-09-21T10:00:00.123456+00:00', 'reported_in_full' => false]],
            'game_faction' => [['key' => 'arm', 'name' => 'Arm'], ['key' => 'core', 'name' => 'Core'], ['key' => 'random', 'name' => 'Random']],
        ], $game);
    }

    public function test_inner_embeds_filter_their_parents_and_counts_cover_the_whole_match(): void
    {
        $page = Data::anon()->from('game_unit')
            ->select('unit_name,full_name,game!inner(shortname)', 'exact')
            ->eq('game.shortname', 'BA')
            ->is('removed_at', null)
            ->or('unit_name.ilike.%COM%,full_name.ilike.%solar%')
            ->not('unit_name', 'in', '(corcom)')
            ->order('unit_name')
            ->range(0, 0)
            ->getWithCount();

        $this->assertSame(2, $page['count']);
        $this->assertSame([['unit_name' => 'armcom', 'full_name' => 'Arm Commander', 'game' => ['shortname' => 'BA']]], $page['rows']);
    }

    public function test_nested_inner_embeds_reach_through_two_tables(): void
    {
        $rows = Data::anon()->from('game_unit_revision')
            ->select('version,stats,game_unit!inner(unit_name,game!inner(shortname))')
            ->eq('game_unit.game.shortname', 'BA')
            ->eq('game_unit.unit_name', 'armcom')
            ->order('version', ascending: false)
            ->get();

        $this->assertSame([
            ['version' => '2.0', 'stats' => ['health' => 3000, 'metalCost' => 0], 'game_unit' => ['game' => ['shortname' => 'BA'], 'unit_name' => 'armcom']],
            ['version' => '1.0', 'stats' => ['health' => 2500], 'game_unit' => ['game' => ['shortname' => 'BA'], 'unit_name' => 'armcom']],
        ], $rows);
    }

    public function test_json_paths_select_inside_a_column(): void
    {
        $row = Data::anon()->from('game_unit')
            ->select('unit_name,health:stats->health,stats->>metalCost,missing:stats->weapons->0')
            ->eq('unit_name', 'armcom')
            ->maybeSingle();

        $this->assertSame(['unit_name' => 'armcom', 'health' => 3000, 'metalCost' => '0', 'missing' => null], $row);
    }

    public function test_an_offset_past_the_end_is_refused_as_postgrest_refuses_it(): void
    {
        try {
            Data::anon()->from('game_unit')->select('unit_name', 'exact')->range(50, 99)->getWithCount();
            $this->fail('Expected PGRST103');
        } catch (DataException $e) {
            $this->assertSame('PGRST103', $e->errorCode);
            $this->assertSame(416, $e->status);
        }
    }

    public function test_a_hidden_game_is_invisible_to_anon_and_visible_to_its_owner(): void
    {
        $this->assertNull(Data::anon()->from('game')->select('shortname')->eq('shortname', 'HID')->maybeSingle());
        $this->assertSame([], Data::anon()->from('game_unit')->select('unit_name')->eq('unit_name', 'secret')->get());
        $this->assertSame([], Data::anon()->from('game_unit_revision')->select('version')->eq('unit_id', 5)->get());

        DB::table('game')->where('id', self::HIDDEN_GAME)->update(['owner_user_id' => self::OWNER]);
        $owner = Data::forUser(self::OWNER, 'aal1');
        $this->assertSame(['shortname' => 'HID'], $owner->from('game')->select('shortname')->eq('shortname', 'HID')->maybeSingle());
        $this->assertCount(1, $owner->from('game_unit_revision')->select('version')->eq('unit_id', 5)->get());
    }

    public function test_a_moderator_sees_a_hidden_game(): void
    {
        DB::table('user_capability')->insert(['user_id' => self::STRANGER, 'capability' => 'can_moderate', 'granted_at' => '2026-10-01 10:00:00.000000']);

        $moderator = Data::forUser(self::STRANGER, 'aal1');

        $this->assertSame(['shortname' => 'HID'], $moderator->from('game')->select('shortname')->eq('shortname', 'HID')->maybeSingle());
    }

    public function test_the_owner_edits_the_words(): void
    {
        $rows = Data::forUser(self::OWNER, 'aal1')->from('game')
            ->update(['display_name' => 'BA Reloaded'])->eq('shortname', 'BA')->select('shortname')->get();

        $this->assertSame([['shortname' => 'BA']], $rows);
        $this->assertSame('BA Reloaded', DB::table('game')->where('id', self::GAME)->value('display_name'));
        $this->assertNotSame('2026-08-21 10:00:00.000000', DB::table('game')->where('id', self::GAME)->value('updated_at'));
    }

    public function test_a_stranger_updates_nothing_and_a_column_outside_the_grant_is_refused(): void
    {
        $rows = Data::forUser(self::STRANGER, 'aal1')->from('game')
            ->update(['display_name' => 'Mine now'])->eq('shortname', 'BA')->select('shortname')->get();
        $this->assertSame([], $rows);
        $this->assertSame('Balanced Annihilation', DB::table('game')->where('id', self::GAME)->value('display_name'));

        try {
            Data::forUser(self::OWNER, 'aal1')->from('game')->update(['owner_user_id' => self::STRANGER])->eq('shortname', 'BA')->execute();
            $this->fail('Expected a permission error');
        } catch (DataException $e) {
            $this->assertSame('42501', $e->errorCode);
        }
        try {
            Data::anon()->from('game_download_source')->insert(['game_id' => self::GAME, 'kind' => 'rapid', 'value' => 'x'])->execute();
            $this->fail('Expected a permission error');
        } catch (DataException $e) {
            $this->assertSame('42501', $e->errorCode);
        }
    }

    public function test_check_constraints_refuse_with_postgres_wording(): void
    {
        try {
            Data::forUser(self::OWNER, 'aal1')->from('game')->update(['display_name' => str_repeat('x', 257)])->eq('shortname', 'BA')->execute();
            $this->fail('Expected a check violation');
        } catch (DataException $e) {
            $this->assertSame('23514', $e->errorCode);
            $this->assertSame('new row for relation "game" violates check constraint "game_display_name_check"', $e->getMessage());
        }
    }

    public function test_an_owner_replaces_download_sources_and_one_open_ownership_ask_is_allowed(): void
    {
        $owner = Data::forUser(self::OWNER, 'aal1');

        $owner->from('game_download_source')->insert([
            ['game_id' => self::GAME, 'kind' => 'url', 'value' => 'https://example.test/ba.sdz', 'asset' => null, 'filename' => 'ba.sdz', 'sort_order' => 0],
        ])->execute();
        $owner->from('game_download_source')->delete()->in('id', [1])->execute();
        $this->assertSame(['url'], DB::table('game_download_source')->pluck('kind')->all());

        DB::table('profile')->insert(['user_id' => self::STRANGER, 'display_name' => 'Requester', 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000']);
        $stranger = Data::forUser(self::STRANGER, 'aal1');
        $stranger->from('game_ownership_request')->insert(['game_id' => self::GAME, 'requested_by' => self::STRANGER, 'note' => 'mine'])->execute();
        $this->assertSame('Requester', DB::table('game_ownership_request')->value('requested_by_name'));
        try {
            $stranger->from('game_ownership_request')->insert(['game_id' => self::GAME, 'requested_by' => self::STRANGER, 'note' => 'again'])->execute();
            $this->fail('Expected a duplicate');
        } catch (DataException $e) {
            $this->assertSame('23505', $e->errorCode);
        }
        try {
            $stranger->from('game_ownership_request')->insert(['game_id' => self::GAME, 'requested_by' => self::OWNER, 'note' => 'forged'])->execute();
            $this->fail('Expected a policy refusal');
        } catch (DataException $e) {
            $this->assertSame('42501', $e->errorCode);
        }
    }

    public function test_game_browse_counts_and_lists_downloads_with_the_mirror_copies(): void
    {
        $this->seedItem('33333333-3333-4333-8333-000000000001', 'BA');
        $this->seedItem('33333333-3333-4333-8333-000000000002', 'BA');
        $this->seedGameMirrorCopy(self::GAME, 'ba.sdz', 'abc');

        $game = Query::fetchGames()['games'][0];
        $row = ['shortname' => $game['shortname'], 'faction_count' => $game['faction_count'], 'unit_count' => $game['unit_count'], 'item_count' => $game['item_count'], 'downloads' => $game['downloads']];

        $this->assertSame([
            'shortname' => 'BA',
            'faction_count' => 2,
            'unit_count' => 3,
            'item_count' => 2,
            'downloads' => [
                ['kind' => 'rapid', 'value' => 'ba:stable'],
                ['kind' => 'url', 'value' => 'https://m.test/games/ba.sdz', 'sha256' => 'abc', 'filename' => 'ba.sdz'],
            ],
        ], $row);
    }

    public function test_game_browse_carries_the_owners_links(): void
    {
        $links = [['label' => 'Website', 'url' => 'https://ba.test'], ['label' => 'Discord', 'url' => 'https://discord.test/ba']];
        DB::table('game')->where('id', self::GAME)->update(['links' => json_encode($links)]);

        $game = Query::fetchGames()['games'][0];
        $row = ['shortname' => $game['shortname'], 'links' => $game['links']];

        $this->assertSame(['shortname' => 'BA', 'links' => $links], $row);
    }

    public function test_sample_units_come_only_from_visible_games(): void
    {
        $rows = [];
        foreach (Sides::sampleUnits(['BA', 'HID'], 10) as $shortname => $units) {
            foreach ($units as $unit) {
                $rows[] = ['shortname' => $shortname] + $unit;
            }
        }

        $this->assertCount(3, $rows);
        $this->assertSame(['BA'], array_values(array_unique(array_column($rows, 'shortname'))));
        $this->assertEqualsCanonicalizing(['armcom', 'armsolar', 'corcom'], array_column($rows, 'unit_name'));
    }
}
