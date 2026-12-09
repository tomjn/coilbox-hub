<?php

namespace Tests\Feature\Maps;

use App\Data\Data;
use App\Data\DataException;
use App\Domain\Maps\AuthorNames;
use App\Domain\Maps\Packs;
use App\Domain\Moderation\MapOwnership;
use App\Domain\Profile\Contributions;
use App\Support\TextOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsMapRows;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * Maps in the database: submissions, lookups, the listing, the author views,
 * editing, ownership and moderation, as the code that calls the data client
 * sees them.
 */
class LocalMapsTest extends ModerationTestCase
{
    use RefreshDatabase;
    use SeedsMapRows;

    private const USER = '11111111-1111-1111-1111-111111111111';

    private const STRANGER = '22222222-2222-2222-2222-222222222222';

    private const COMET = 'aaaaaaaa-0000-4000-8000-000000000001';

    private const DUNE = 'aaaaaaaa-0000-4000-8000-000000000002';

    private const ENTRY = [
        'map_name' => 'Comet Catcher Remake 1.8',
        'source_archive' => 'Comet Catcher Remake 1.8',
        'source_hash' => 'src-comet',
        'catalog_version' => 3,
        'width_elmos' => 6144,
        'height_elmos' => 10240,
        'world_height_min' => -120.5,
        'world_height_max' => 890,
        'author' => '[teh]Beherith & IceXuick',
        'points' => [
            'start' => [['x' => 512, 'z' => 512], ['x' => 5000, 'z' => 9000]],
            'metal' => [['x' => 100.25, 'z' => 200, 'y' => 15, 'meta' => ['amount' => 2.5, 'radius' => 80]]],
        ],
    ];

    private function submit(array $entry): array
    {
        $body = json_encode(['format' => 'coilbox-hub-maps', 'version' => 1, 'maps' => [$entry]]);
        $response = $this->call('POST', '/api/v1/maps', [], [], [], $this->transformHeadersToServerVars(['Content-Type' => 'application/json', 'Authorization' => 'Bearer '.$this->hubToken(self::USER)]), $body);
        $response->assertOk();

        return $response->json('results.0');
    }

    public function test_a_submission_is_stored_unchanged_in_conflict_or_replaced(): void
    {
        DB::table('author_alias')->insert(['from_key' => 'icexuick', 'to_key' => 'ice', 'set_at' => '2026-10-01 10:00:00.000000']);

        $this->assertSame(['map_name' => 'Comet Catcher Remake 1.8', 'outcome' => 'stored'], $this->submit(self::ENTRY));

        $map = DB::table('map')->first();
        $this->assertSame(['comet-catcher-remake-1-8', self::USER, 3], [$map->slug, $map->submitted_by, (int) $map->catalog_version]);
        $this->assertSame(3, DB::table('map_point')->where('map_id', $map->id)->count());
        $this->assertSame('{"amount":2.5,"radius":80}', DB::table('map_point')->where('kind', 'metal')->value('meta'));
        $this->assertSame(
            [['[teh]Beherith', 'beherith'], ['IceXuick', 'ice']],
            DB::table('map_author')->orderBy('credit_index')->get()->map(fn ($a) => [$a->raw, $a->key])->all(),
        );

        // The same facts again move seen_at only.
        $this->assertSame('unchanged', $this->submit(self::ENTRY)['outcome']);

        // Other bytes under the same name are a conflict.
        $this->assertSame('conflict', $this->submit(['source_hash' => 'src-other'] + self::ENTRY)['outcome']);
        $this->assertSame('src-other', DB::table('map_source_conflict')->value('reported_source_hash'));

        // A newer extraction replaces the facts and the credits.
        $this->assertSame('replaced', $this->submit(['catalog_version' => 4, 'author' => 'Nixa'] + self::ENTRY)['outcome']);
        $this->assertSame(['nixa'], DB::table('map_author')->pluck('key')->all());
    }

    public function test_one_bad_entry_is_refused_alone_and_the_rate_limit_refuses_the_batch(): void
    {
        $this->seedMap(self::DUNE, 'Dune 1.0', 'comet-catcher-remake-1-8');

        // The slug is taken, so the alternative is used.
        $this->assertSame('stored', $this->submit(self::ENTRY)['outcome']);
        $this->assertNotSame('comet-catcher-remake-1-8', DB::table('map')->where('map_name', self::ENTRY['map_name'])->value('slug'));

        $refused = $this->submit(['map_name' => 'Long 1.0', 'author' => str_repeat('x', 300)] + self::ENTRY);
        $this->assertSame(['refused', 'new row for relation "map_author" violates check constraint "map_author_key_check"'], [$refused['outcome'], $refused['said']]);
        $this->assertFalse(DB::table('map')->where('map_name', 'Long 1.0')->exists());

        for ($i = 0; $i < 5000; $i++) {
            $rows[] = ['id' => sprintf('bbbbbbbb-0000-4000-8000-%012d', $i), 'map_name' => 'Bulk '.$i, 'slug' => 'bulk-'.$i, 'width_elmos' => 1,
                'height_elmos' => 1, 'world_height_min' => 0, 'world_height_max' => 0, 'appearance' => '{}', 'curated_tags' => '[]',
                'source_hash' => 'h', 'source_archive' => 'a', 'catalog_version' => 1, 'facts_digest' => 'd', 'submitted_by' => self::USER,
                'seen_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'created_at' => now('UTC')->format('Y-m-d H:i:s.u'), 'updated_at' => now('UTC')->format('Y-m-d H:i:s.u')];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('map')->insert($chunk);
        }
        $body = json_encode(['format' => 'coilbox-hub-maps', 'version' => 1, 'maps' => [['map_name' => 'One More 1.0'] + self::ENTRY]]);
        $this->call('POST', '/api/v1/maps', [], [], [], $this->transformHeadersToServerVars(['Content-Type' => 'application/json', 'Authorization' => 'Bearer '.$this->hubToken(self::USER)]), $body)
            ->assertStatus(429);
    }

    public function test_a_lookup_answers_with_the_mirror_copies_then_the_owners_downloads(): void
    {
        $sha = str_repeat('ab', 32);
        $this->seedMapLicence();
        $this->seedMapArchive('Comet 1.0', ['https://m.test']);
        $this->seedMap(self::COMET, 'Comet 1.0', 'comet', ['display_name' => 'Comet', 'map_version' => '1.0', 'archive_filename' => 'comet_1.0.sd7', 'water_coverage' => 0.5, 'curated_tags' => '["classic"]', 'appearance' => '{"sky":"blue"}']);
        $this->seedMap(self::DUNE, 'Dune 1.0', 'dune');
        $this->seedCredits(self::COMET, [['[teh]Beherith', 'beherith'], ['Beh', 'beh'], ['IceXuick', 'icexuick']]);
        DB::table('author_alias')->insert(['from_key' => 'beh', 'to_key' => 'beherith', 'set_at' => '2026-10-01 10:00:00.000000']);
        DB::table('author_name')->insert(['key' => 'beherith', 'name' => 'Beherith', 'set_at' => '2026-10-01 10:00:00.000000']);
        DB::table('map_point')->insert(['map_id' => self::COMET, 'kind' => 'metal', 'ordinal' => 0, 'x' => 1.5, 'z' => 2.0, 'y' => null, 'meta' => '{"amount":2}']);
        DB::table('map_download_source')->insert(['map_id' => self::COMET, 'kind' => 'url', 'value' => 'https://owner.test/comet.sd7', 'filename' => 'comet.sd7', 'sort_order' => 0]);

        $response = $this->postJson('/api/v1/maps/lookup', ['names' => ['Comet 1.0', 'Nothing 1.0']])->assertOk();

        $facts = $response->json('results.0.map');
        $this->assertSame([['key' => 'beherith', 'name' => 'Beherith'], ['key' => 'icexuick', 'name' => 'IceXuick']], $facts['authors']);
        $this->assertSame(['classic', 'small', 'water map'], $facts['tags']);
        $this->assertSame('1.0', $facts['map_version']);
        $this->assertSame('comet_1.0.sd7', $facts['archive_filename']);
        $this->assertSame(['geo' => [], 'metal' => [['x' => 1.5, 'y' => null, 'z' => 2, 'meta' => ['amount' => 2]]], 'start' => []], $facts['points']);
        $this->assertSame(['sky' => 'blue'], $facts['appearance']);
        $this->assertSame([
            ['kind' => 'url', 'value' => 'https://m.test/maps/comet.sd7', 'sha256' => $sha, 'filename' => 'comet.sd7'],
            ['kind' => 'url', 'value' => 'https://owner.test/comet.sd7', 'filename' => 'comet.sd7'],
        ], $facts['downloads']);
        $this->assertNull($response->json('results.1.map'));
    }

    public function test_a_lookup_gives_null_for_a_map_version_and_archive_filename_the_catalogue_lacks(): void
    {
        $this->seedMapLicence();
        $this->seedMap(self::DUNE, 'Dune 1.0', 'dune');

        $facts = $this->postJson('/api/v1/maps/lookup', ['names' => ['Dune 1.0']])->assertOk()->json('results.0.map');

        $this->assertArrayHasKey('map_version', $facts);
        $this->assertNull($facts['map_version']);
        $this->assertArrayHasKey('archive_filename', $facts);
        $this->assertNull($facts['archive_filename']);
    }

    public function test_the_listing_filters_by_author_text_tag_players_size_and_upload(): void
    {
        $this->seedMapLicence();
        $this->seedMap(self::COMET, 'Comet 1.0', 'comet', ['description' => 'Rocky islands in a frozen sea', 'water_coverage' => 0.5]);
        $this->seedMap(self::DUNE, 'Dune 1.0', 'dune', ['description' => 'Running sand', 'width_elmos' => 20000]);
        $this->seedCredits(self::COMET, [['[teh]Beherith', 'beherith']]);
        $this->seedCredits(self::DUNE, [['IceXuick', 'icexuick']]);
        $this->seedStarts(self::COMET, 2);
        $this->seedStarts(self::DUNE, 8);
        $this->seedMapArchive('Dune 1.0', []);

        $this->get('/maps?author=%5BBAR%5D+Beherith')->assertOk()->assertSee('/map/comet', false)->assertDontSee('/map/dune', false);
        $this->get('/maps?q=isl')->assertOk()->assertSee('/map/comet', false)->assertDontSee('/map/dune', false);
        $this->get('/maps?q=island')->assertOk()->assertSee('/map/comet', false)->assertDontSee('/map/dune', false);
        $this->get('/maps?q=run+-frozen')->assertOk()->assertSee('/map/dune', false)->assertDontSee('/map/comet', false);
        $this->get('/maps?tag=water+map')->assertOk()->assertSee('/map/comet', false)->assertDontSee('/map/dune', false);
        $this->get('/maps?play=1v1')->assertOk()->assertSee('/map/comet', false)->assertDontSee('/map/dune', false);
        $this->get('/maps?players=8&size=large')->assertOk()->assertSee('/map/dune', false)->assertDontSee('/map/comet', false);
        $this->get('/maps?sort=uploaded')->assertOk()->assertSee('/map/dune', false)->assertDontSee('/map/comet', false);
    }

    public function test_the_author_views_and_a_merge(): void
    {
        $this->seedMap(self::COMET, 'Comet 1.0', 'comet');
        $this->seedMap(self::DUNE, 'Dune 1.0', 'dune');
        $this->seedCredits(self::COMET, [['Beherith', 'beherith'], ['IceXuick', 'icexuick']]);
        $this->seedCredits(self::DUNE, [['[teh]Beherith', 'teh beherith'], ['Beherith', 'beherith']]);
        $admin = Data::admin();

        $this->assertSame('refused', $admin->rpc('merge_author_keys', ['p_into' => ' ', 'p_keys' => ['x'], 'p_name' => null, 'p_note' => null]));
        $this->assertSame('merged', $admin->rpc('merge_author_keys', ['p_into' => 'beherith', 'p_keys' => ['teh beherith', 'beherith', ''], 'p_name' => null, 'p_note' => 'same person']));
        $this->assertSame('chained', $admin->rpc('merge_author_keys', ['p_into' => 'teh beherith', 'p_keys' => ['icexuick'], 'p_name' => null, 'p_note' => null]));
        $this->assertSame('beherith', $admin->rpc('resolved_author_key', ['credit_key' => 'teh beherith']));
        $this->assertSame('teh beherith', $admin->rpc('author_key', ['credit' => '  {X} Teh   Beherith.']));

        $counts = AuthorNames::mapCounts(null, null, 10);
        $this->assertSame([['key' => 'beherith', 'name' => 'Beherith', 'maps' => 2], ['key' => 'icexuick', 'name' => 'IceXuick', 'maps' => 1]], $counts);
        $spellings = AuthorNames::spellings(['beherith']);
        usort($spellings, fn (array $a, array $b) => TextOrder::compare($a['raw'], $b['raw']));
        $this->assertSame([['raw' => '[teh]Beherith', 'credits' => 1], ['raw' => 'Beherith', 'credits' => 2]], array_map(fn (array $row) => ['raw' => $row['raw'], 'credits' => $row['credits']], $spellings));

        $this->assertSame('merged', $admin->rpc('merge_author_keys', ['p_into' => 'beherith', 'p_keys' => [], 'p_name' => 'The Beherith', 'p_note' => null]));
        $this->assertSame('The Beherith', AuthorNames::mapCounts(null, ['beherith'], 1)[0]['name']);
        $this->assertSame(['beherith'], array_column(AuthorNames::mapCounts('%BEH%', null, 10), 'key'));
    }

    public function test_a_profile_lists_the_maps_and_games_the_account_owns_not_the_ones_it_sent(): void
    {
        $this->seedMapLicence();
        DB::table('profile')->insert(['user_id' => self::USER, 'display_name' => 'Zyx Owner', 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000']);
        DB::table('game')->insert([
            'id' => 'bbbbbbbb-0000-4000-8000-000000000001', 'shortname' => 'ZYX', 'display_name' => 'Zyx Game', 'links' => '[]', 'conquest_factions' => '[]',
            'owner_user_id' => self::USER, 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000',
        ]);
        $both = 'aaaaaaaa-0000-4000-8000-000000000003';
        $sent = 'aaaaaaaa-0000-4000-8000-000000000004';
        // Credited under a spelling a moderator merged into the name this account owns.
        $this->seedMap(self::COMET, 'Comet 1.0', 'comet', ['created_at' => '2026-10-03 10:00:00.000000']);
        $this->seedCredits(self::COMET, [['Beh', 'beh']]);
        // Owned on its own.
        $this->seedMap(self::DUNE, 'Dune 1.0', 'dune', ['owner_user_id' => self::USER, 'created_at' => '2026-10-02 10:00:00.000000']);
        $this->seedCredits(self::DUNE, [['IceXuick', 'icexuick']]);
        // Owned both ways, so counted once.
        $this->seedMap($both, 'Both 1.0', 'both', ['owner_user_id' => self::USER, 'created_at' => '2026-10-01 10:00:00.000000']);
        $this->seedCredits($both, [['Beherith', 'beherith']]);
        // Only sent to the hub by this account.
        $this->seedMap($sent, 'Sent 1.0', 'sent', ['submitted_by' => self::USER, 'created_at' => '2026-10-04 10:00:00.000000']);
        $this->seedCredits($sent, [['Somebody', 'somebody']]);
        DB::table('author_alias')->insert(['from_key' => 'beh', 'to_key' => 'beherith', 'set_at' => '2026-10-01 10:00:00.000000']);
        DB::table('author_owner')->insert(['key' => 'beherith', 'user_id' => self::USER, 'created_at' => '2026-10-01 10:00:00.000000']);

        $profile = Contributions::load(Data::anon(), Data::admin(), self::USER);

        $this->assertSame(3, $profile['maps']['count']);
        $this->assertSame(['comet', 'dune', 'both'], array_column($profile['maps']['recent'], 'slug'));
        $this->assertSame(['count' => 1, 'recent' => [['shortname' => 'ZYX', 'label' => 'Zyx Game', 'logo' => null]]], $profile['games']);
    }

    public function test_download_sources_follow_who_may_edit_the_map(): void
    {
        $this->seedMap(self::COMET, 'Comet 1.0', 'comet');
        $this->seedCredits(self::COMET, [['Beh', 'beh']]);
        DB::table('author_alias')->insert(['from_key' => 'beh', 'to_key' => 'beherith', 'set_at' => '2026-10-01 10:00:00.000000']);
        DB::table('author_owner')->insert(['key' => 'beherith', 'user_id' => self::USER, 'created_at' => '2026-10-01 10:00:00.000000']);
        $owner = Data::forUser(self::USER, 'aal1');
        $stranger = Data::forUser(self::STRANGER, 'aal1');

        $this->assertTrue($owner->rpc('can_edit_map', ['p_map_id' => self::COMET]));
        $this->assertFalse($stranger->rpc('can_edit_map', ['p_map_id' => self::COMET]));
        $owner->from('map_download_source')->insert([['map_id' => self::COMET, 'kind' => 'url', 'value' => 'https://owner.test/c.sd7', 'filename' => 'c.sd7', 'sort_order' => 0]])->execute();
        try {
            $stranger->from('map_download_source')->insert([['map_id' => self::COMET, 'kind' => 'url', 'value' => 'https://x.test/c.sd7']])->execute();
            $this->fail('A stranger added a source.');
        } catch (DataException $e) {
            $this->assertSame('42501', $e->errorCode);
        }
        try {
            $owner->from('map_download_source')->insert([['map_id' => self::COMET, 'kind' => 'url', 'value' => 'https://x.test/c.sd7', 'asset' => 'a']])->execute();
            $this->fail('An asset on a url source was kept.');
        } catch (DataException $e) {
            $this->assertSame('23514', $e->errorCode);
        }
        // A stranger's delete touches nothing, as row level security does.
        $stranger->from('map_download_source')->delete()->eq('map_id', self::COMET)->execute();
        $this->assertSame(1, DB::table('map_download_source')->count());
        $owner->from('map_download_source')->delete()->eq('map_id', self::COMET)->execute();
        $this->assertSame(0, DB::table('map_download_source')->count());
        // Anon may not read the owners or the conflicts at all.
        foreach (['author_owner', 'map_source_conflict'] as $table) {
            try {
                Data::anon()->from($table)->select('*')->get();
                $this->fail('Anon read '.$table);
            } catch (DataException $e) {
                $this->assertSame('42501', $e->errorCode);
            }
        }
    }

    public function test_ownership_requests(): void
    {
        DB::table('profile')->insert(['user_id' => self::USER, 'display_name' => 'Requester', 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000']);
        $this->seedMap(self::COMET, 'Comet 1.0', 'comet');
        $user = Data::forUser(self::USER, 'aal1');

        $user->from('map_ownership_request')->insert([['requested_by' => self::USER, 'note' => 'mine', 'map_id' => self::COMET]])->execute();
        $this->assertSame(['Requester', 'open'], [DB::table('map_ownership_request')->value('requested_by_name'), DB::table('map_ownership_request')->value('state')]);
        try {
            $user->from('map_ownership_request')->insert([['requested_by' => self::USER, 'map_id' => self::COMET]])->execute();
            $this->fail('Two open requests for one map.');
        } catch (DataException $e) {
            $this->assertSame('23505', $e->errorCode);
        }
        $user->from('map_ownership_request')->insert([['requested_by' => self::USER, 'author_key' => 'beherith']])->execute();
        try {
            $user->from('map_ownership_request')->insert([['requested_by' => self::USER, 'author_key' => 'x', 'map_id' => self::COMET]])->execute();
            $this->fail('A request naming a map and an author.');
        } catch (DataException $e) {
            $this->assertSame('23514', $e->errorCode);
        }
        $this->assertCount(2, $user->from('map_ownership_request')->select('id')->get());

        // The service role reads them and decides, and the embed of the map works.
        $admin = Data::admin();
        $request = $admin->from('map_ownership_request')->select('map_id,state,map(slug)')->not('map_id', 'is', 'null')->maybeSingle();
        $this->assertSame(['map_id' => self::COMET, 'state' => 'open', 'map' => ['slug' => 'comet']], $request);
        // Production grants the service role no update on `author_owner`, so an upsert there is refused as it is in Postgres. MapOwnership deletes and inserts instead.
        try {
            $admin->from('author_owner')->upsert([['key' => 'beherith', 'user_id' => self::USER]], 'key')->execute();
            $this->fail('An upsert without the update grant.');
        } catch (DataException $e) {
            $this->assertSame('42501', $e->errorCode);
        }
    }

    public function test_approving_an_author_request_makes_the_requester_the_owner_and_lets_them_edit(): void
    {
        $this->grantCapability('can_moderate', self::STRANGER);
        $this->seedMap(self::COMET, 'Comet 1.0', 'comet');
        $this->seedCredits(self::COMET, [['Beh', 'beherith']]);
        $mapper = Data::forUser(self::USER, 'aal1');
        $this->assertFalse($mapper->rpc('can_edit_map', ['p_map_id' => self::COMET]));
        DB::table('map_ownership_request')->insert(['requested_by' => self::USER, 'requested_by_name' => 'Mapper', 'author_key' => 'beherith', 'state' => 'open', 'created_at' => '2026-10-01 10:00:00.000000']);
        $id = (string) DB::table('map_ownership_request')->value('id');

        $this->assertTrue(MapOwnership::decideRequest(Data::forUser(self::STRANGER, 'aal1'), Data::admin(), self::STRANGER, $id, true));

        $this->assertSame([self::USER], DB::table('author_owner')->where('key', 'beherith')->pluck('user_id')->all());
        $this->assertSame('approved', DB::table('map_ownership_request')->value('state'));
        $this->assertTrue($mapper->rpc('can_edit_map', ['p_map_id' => self::COMET]));
    }

    public function test_approving_a_second_author_request_replaces_the_owner(): void
    {
        $this->grantCapability('can_moderate', self::STRANGER);
        DB::table('author_owner')->insert(['key' => 'beherith', 'user_id' => self::STRANGER, 'created_at' => '2026-10-01 10:00:00.000000']);
        DB::table('map_ownership_request')->insert(['requested_by' => self::USER, 'requested_by_name' => 'Mapper', 'author_key' => 'beherith', 'state' => 'open', 'created_at' => '2026-10-01 10:00:00.000000']);
        $id = (string) DB::table('map_ownership_request')->value('id');

        $this->assertTrue(MapOwnership::decideRequest(Data::forUser(self::STRANGER, 'aal1'), Data::admin(), self::STRANGER, $id, true));

        $this->assertSame([self::USER], DB::table('author_owner')->where('key', 'beherith')->pluck('user_id')->all());
    }

    public function test_packs_and_clearing_a_map(): void
    {
        $this->seedMap(self::COMET, 'Comet 1.0', 'comet', ['archive_filename' => 'comet_v1.sd7']);
        $this->seedMap(self::DUNE, 'Dune 1.0', 'dune');
        $pack = '00000000-0000-4000-8000-0000000000bb';
        DB::table('map_pack')->insert(['id' => $pack, 'title' => 'Classics', 'created_at' => '2026-10-01 10:00:00.000000']);
        DB::table('map_pack_map')->insert(['pack_id' => $pack, 'map_name' => 'Dune 1.0', 'position' => 0]);
        $admin = Data::admin();

        $added = $admin->rpc('add_maps_to_pack', ['p_pack_id' => $pack, 'p_names' => ['COMET_V1.SD7', ' ', 'dune 1.0', 'nothing']]);
        $this->assertSame([
            ['wanted' => 'COMET_V1.SD7', 'map_name' => 'Comet 1.0'], ['wanted' => 'dune 1.0', 'map_name' => 'Dune 1.0'], ['wanted' => 'nothing', 'map_name' => null],
        ], $added);
        $entries = DB::table('map_pack_map')->where('pack_id', $pack)->orderBy('position')->get(['map_name', 'position'])->map(fn ($row) => (array) $row)->all();
        $this->assertSame([['map_name' => 'Dune 1.0', 'position' => 0], ['map_name' => 'Comet 1.0', 'position' => 1]], $entries);
        $this->assertSame(['dune', 'comet'], array_column(Packs::fetch($admin, $pack)['packs'][0]['maps'], 'slug'));
        $admin->from('map_pack_map')->delete()->eq('pack_id', $pack)->eq('map_name', 'Dune 1.0')->execute();
        $this->assertSame(['Comet 1.0'], DB::table('map_pack_map')->pluck('map_name')->all());

        $this->assertFalse($admin->rpc('clear_map_facts', ['p_map_id' => self::COMET]));
        DB::table('map_source_conflict')->insert(['map_id' => self::COMET, 'source_archive' => 'a', 'held_source_hash' => 'h', 'reported_source_hash' => 'x', 'at' => '2026-10-01 10:00:00.000000']);
        $this->assertTrue($admin->rpc('clear_map_facts', ['p_map_id' => self::COMET]));
        $this->assertFalse(DB::table('map')->where('id', self::COMET)->exists());
    }

    public function test_the_moderation_pages_read_and_write_maps(): void
    {
        $this->grantCapability();
        $this->seedMapLicence();
        $this->seedMap(self::COMET, 'Comet 1.0', 'comet', ['display_name' => 'Comet', 'featured_at' => '2026-10-02 10:00:00.000000', 'curated_tags' => '["classic"]']);
        $this->seedCredits(self::COMET, [['Beherith', 'beherith']]);
        $pack = '00000000-0000-4000-8000-0000000000bb';
        DB::table('map_pack')->insert(['id' => $pack, 'title' => 'Classics', 'created_at' => '2026-10-01 10:00:00.000000']);
        DB::table('map_pack_map')->insert(['pack_id' => $pack, 'map_name' => 'Comet 1.0', 'position' => 0]);

        $this->signedIn()->get('/moderation/maps')->assertOk()->assertSee('/moderation/maps/comet', false);
        $this->signedIn()->get('/moderation/maps/comet')->assertOk()->assertSee('classic');
        $this->signedIn()->get('/moderation/map-packs')->assertOk()->assertSee('Classics');
        $this->signedIn()->get('/moderation/map-packs/'.$pack)->assertOk()->assertSee('/moderation/maps/comet', false);
        $this->signedIn()->get('/moderation/authors')->assertOk()->assertSee('Beherith');

        $this->signedIn()->post('/moderation/maps/tags', ['map' => self::COMET, 'slug' => 'comet', 'tags' => 'classic, ffa'])->assertRedirect();
        $this->assertSame('["classic","ffa"]', DB::table('map')->where('id', self::COMET)->value('curated_tags'));
        $this->signedIn()->post('/moderation/maps/feature', ['id' => self::COMET, 'slug' => 'comet', 'featured' => 'false'])->assertRedirect();
        $this->assertNull(DB::table('map')->where('id', self::COMET)->value('featured_at'));
    }
}
