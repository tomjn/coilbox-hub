<?php

namespace Tests\Feature\Gallery;

use App\Domain\Account\AccountRows;
use App\Domain\Account\Caller;
use App\Domain\Account\Capabilities;
use App\Domain\Account\NotAllowed;
use App\Domain\Container\Container;
use App\Domain\Gallery\GalleryQuery;
use App\Domain\Gallery\Items;
use App\Domain\Gallery\ItemWrites;
use App\Domain\Moderation\Accounts;
use App\Domain\Moderation\Reports;
use App\Domain\Profile\Author;
use App\Domain\Profile\Profiles;
use App\Support\TextOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use InvalidArgumentException;
use Tests\Concerns\SearchesCommittedRows;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * Published items, reports, profiles and moderator capabilities in the
 * database (#601): the gallery, `/i/{id}`, `/export`, the items API,
 * publishing, editing, reporting, featuring, the moderator checks and the
 * account directory.
 */
class LocalItemsTest extends ModerationTestCase
{
    use RefreshDatabase;
    use SearchesCommittedRows;

    private const OWNER = 'aaaaaaaa-0000-4000-8000-00000000000a';

    private const STRANGER = 'bbbbbbbb-0000-4000-8000-00000000000b';

    private const ITEM = '11111111-1111-4111-8111-111111111111';

    private const WITHDRAWN = '22222222-2222-4222-8222-222222222222';

    private const MAP = 'dddddddd-0000-4000-8000-00000000000d';

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.url' => 'https://hub.test']);
        DB::table('map')->insert([
            'id' => self::MAP, 'map_name' => 'Comet Catcher Remake', 'slug' => 'comet-catcher-remake', 'width_elmos' => 6144, 'height_elmos' => 6144,
            'world_height_min' => -10.0, 'world_height_max' => 300.0, 'appearance' => '{}', 'curated_tags' => '[]', 'source_hash' => 'h',
            'source_archive' => 'Comet Catcher Remake', 'catalog_version' => 1, 'facts_digest' => 'd',
            'seen_at' => '2026-10-01 10:00:00.000000', 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000',
        ]);
        foreach ([self::OWNER => 'Owner', self::STRANGER => 'Stranger', self::MODERATOR => 'Moddy'] as $id => $name) {
            DB::table('profile')->insert(['user_id' => $id, 'display_name' => $name, 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000']);
        }
        DB::table('user_capability')->insert(['user_id' => self::MODERATOR, 'capability' => 'can_moderate', 'granted_at' => '2026-10-01 10:00:00.000000']);
        $this->item(self::ITEM, ['title' => 'Lobster rush', 'description' => 'Fast eco opening', 'tags' => '["eco","8v8"]', 'game_key' => 'bar']);
        $this->item(self::WITHDRAWN, ['title' => 'Old plan', 'deleted_at' => '2026-11-02 10:00:00.000000', 'created_at' => '2026-11-02 09:00:00.000000']);
    }

    /** @param array<string, mixed> $over */
    private function item(string $id, array $over = []): void
    {
        DB::table('item')->insert($over + [
            'id' => $id, 'kind' => 'preset', 'kind_version' => Container::SUPPORTED_KIND_VERSIONS['preset'], 'title' => 'An item',
            'description' => '', 'game_name' => 'Beyond All Reason', 'map_name' => 'Comet Catcher Remake', 'tags' => '[]',
            'container' => json_encode(self::container()), 'author_id' => self::OWNER, 'author_name' => 'Owner',
            'created_at' => '2026-11-01 10:00:00.000000', 'updated_at' => '2026-11-01 10:00:00.000000', 'import_count' => 0,
        ]);
    }

    /** A preset's container, with an empty object in it. */
    private static function container(): object
    {
        return (object) [
            'format' => 'coilbox', 'container' => 1, 'kind' => 'preset', 'kindVersion' => Container::SUPPORTED_KIND_VERSIONS['preset'],
            'payload' => (object) [
                'gameName' => 'Beyond All Reason', 'mapName' => 'Comet Catcher Remake', 'startPosType' => 2,
                'modOptionValues' => new \stdClass, 'participants' => [],
            ],
        ];
    }

    private function presetCode(): string
    {
        return Container::encodeCode('preset', Container::SUPPORTED_KIND_VERSIONS['preset'], self::container()->payload);
    }

    /** A signed in session as somebody, the way HubSession stores one. */
    private function as(string $userId): static
    {
        return $this->signedInAs($userId, 'aal1', ['email' => 'x@example.test']);
    }

    public function test_the_gallery_the_api_the_container_and_the_export_read_the_database(): void
    {
        $this->get('/gallery')->assertOk()->assertSee('Lobster rush')->assertDontSee('Old plan');
        $this->getJson('/api/v1/items')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('items.0.id', self::ITEM);
        $this->getJson('/api/v1/items/'.self::ITEM)->assertOk()->assertJsonPath('item.title', 'Lobster rush');
        $this->get('/api/v1/items/'.self::WITHDRAWN)->assertNotFound();

        $container = $this->get('/i/'.self::ITEM)->assertOk()->getContent();
        $this->assertStringContainsString('"modOptionValues":{}', $container);
        $this->get('/i/'.self::WITHDRAWN)->assertNotFound();

        $export = $this->get('/export')->assertOk();
        $this->assertSame(1, $export->json('count'));
        $this->assertSame(['eco', '8v8'], $export->json('items.0.tags'));
        $this->assertStringContainsString('"modOptionValues":{}', $export->getContent());

        $this->get('/item/'.self::ITEM)->assertOk()->assertSee('Lobster rush');
    }

    public function test_the_author_on_a_card_and_an_item_page_links_to_their_profile(): void
    {
        $this->get('/gallery')->assertOk()->assertSee('href="/profile/'.self::OWNER.'"', false);
        $this->get('/item/'.self::ITEM)->assertOk()->assertSee('href="/profile/'.self::OWNER.'"', false);
    }

    public function test_an_item_page_says_what_the_item_is_under_its_title(): void
    {
        $this->get('/item/'.self::ITEM)->assertOk()->assertSee('Preset for Beyond All Reason, on Comet Catcher Remake');
    }

    public function test_the_author_is_told_their_edit_is_saved(): void
    {
        $this->as(self::OWNER)->followingRedirects()
            ->post('/item/'.self::ITEM.'/edit', ['title' => 'Lobster rush 2', 'description' => 'New words', 'tags' => ''])
            ->assertOk()->assertSee('Your changes are saved.');
        $this->as(self::OWNER)->get('/item/'.self::ITEM)->assertDontSee('Your changes are saved.');
    }

    public function test_saving_a_withdrawn_item_lands_on_its_withdrawn_page_with_the_saved_message(): void
    {
        $this->as(self::OWNER)->post('/item/'.self::WITHDRAWN.'/edit', ['title' => 'Old plan 2', 'description' => '', 'tags' => ''])
            ->assertRedirect('/item/'.self::WITHDRAWN.'/withdrawn');
        $this->as(self::OWNER)->followingRedirects()
            ->post('/item/'.self::WITHDRAWN.'/edit', ['title' => 'Old plan 3', 'description' => '', 'tags' => ''])
            ->assertOk()->assertSee('Your changes are saved.')->assertSee('Old plan 3');
    }

    public function test_search_tags_and_facets_filter(): void
    {
        $this->item('33333333-3333-4333-8333-333333333333', ['title' => 'Turtle', 'tags' => '["tech"]', 'game_key' => 'zk', 'map_name' => '']);
        $ids = fn (array $params) => GalleryQuery::applyFilters(Items::live(), GalleryQuery::parseFilters($params))->pluck('item.id')->all();

        $this->assertSame([self::ITEM], $ids(['q' => 'lobst']));
        // MariaDB's full text index does not stem words, as Postgres did (#989).
        $this->assertSame([], $ids(['q' => 'lobsters']));
        $this->assertSame([self::ITEM], $ids(['q' => 'opening -turtle']));
        $this->assertSame([], $ids(['q' => 'plan']));
        $this->assertSame([self::ITEM], $ids(['tag' => ['8v8', 'nothing']]));

        $facets = Items::facets();
        usort($facets, fn (array $a, array $b) => TextOrder::compare($a['value'], $b['value']));
        $this->assertSame([
            ['facet' => 'game', 'value' => 'bar'],
            ['facet' => 'map', 'value' => 'Comet Catcher Remake'],
            ['facet' => 'kind', 'value' => 'preset'],
            ['facet' => 'game', 'value' => 'zk'],
        ], $facets);
    }

    public function test_publishing_from_coilbox_writes_the_item_with_the_authors_name(): void
    {
        $response = $this->call('POST', '/api/v1/items', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->hubToken(self::OWNER), 'CONTENT_TYPE' => 'application/json'],
            json_encode(['code' => $this->presetCode(), 'title' => 'Fresh', 'tags' => ['Eco']]));

        $response->assertCreated();
        $id = $response->json('item.id');
        $row = DB::table('item')->where('id', $id)->first();
        $this->assertSame('Owner', $row->author_name);
        $this->assertSame(self::OWNER, $row->author_id);
        $this->assertSame(['eco'], json_decode($row->tags, true));
        $this->assertNull($row->mode);
        $this->get('/i/'.$id)->assertOk()->assertJsonPath('payload.mapName', 'Comet Catcher Remake');
    }

    public function test_publishing_from_the_website_writes_the_item(): void
    {
        $this->as(self::OWNER)->post('/publish', ['code' => $this->presetCode(), 'title' => 'From the site'])
            ->assertRedirect('/publish')->assertSessionHas('publish.published.id');

        $this->assertSame('From the site', DB::table('item')->where('id', session('publish.published.id'))->value('title'));
    }

    public function test_publishing_past_twenty_in_an_hour_is_refused(): void
    {
        $now = now('UTC')->format('Y-m-d H:i:s.u');
        for ($i = 0; $i < ItemWrites::PUBLISH_PER_HOUR; $i++) {
            $this->item(sprintf('44444444-4444-4444-8444-%012d', $i), ['created_at' => $now]);
            RateLimiter::hit(ItemWrites::publishKey(self::OWNER), 3600);
        }

        $response = $this->call('POST', '/api/v1/items', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->hubToken(self::OWNER), 'CONTENT_TYPE' => 'application/json'],
            json_encode(['code' => $this->presetCode(), 'title' => 'One too many']));

        $response->assertStatus(429);
        $this->assertSame('Could not publish it: Too many published in the last hour. Try again later.', $response->json('error'));
    }

    public function test_somebody_who_is_not_the_author_or_a_moderator_cannot_edit_withdraw_or_delete_an_item(): void
    {
        $this->as(self::STRANGER)->post('/item/'.self::ITEM.'/edit', ['title' => 'Hacked', 'description' => 'x', 'tags' => ''])->assertRedirect();
        $this->as(self::STRANGER)->post('/item/'.self::ITEM.'/withdraw', ['withdrawn' => 'true'])->assertRedirect();
        $this->as(self::STRANGER)->get('/item/'.self::ITEM.'/edit')->assertNotFound();

        $this->assertNull(ItemWrites::update(self::ITEM, self::STRANGER, false, ['title' => 'Hacked']));
        $this->assertNull(ItemWrites::update(self::ITEM, self::STRANGER, false, ['deleted_at' => '2026-12-01T10:00:00Z']));
        // Nor may they read the author's withdrawn item.
        $this->assertSame([], Items::visibleTo(self::STRANGER, false)->where('item.id', self::WITHDRAWN)->pluck('id')->all());
        $this->as(self::STRANGER)->get('/item/'.self::WITHDRAWN.'/withdrawn')->assertNotFound();
        // Publishing names the signed in account, whatever the body says.
        $this->call('POST', '/api/v1/items', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$this->hubToken(self::STRANGER), 'CONTENT_TYPE' => 'application/json'],
            json_encode(['code' => $this->presetCode(), 'title' => 'As them', 'author_id' => self::OWNER]))->assertStatus(400);

        $row = DB::table('item')->where('id', self::ITEM)->first();
        $this->assertSame('Lobster rush', $row->title);
        $this->assertNull($row->deleted_at);
        $this->assertSame(2, DB::table('item')->count());
    }

    public function test_the_author_edits_withdraws_and_puts_back_their_item(): void
    {
        $this->as(self::OWNER)->get('/item/'.self::WITHDRAWN.'/edit')->assertOk()->assertSee('Old plan');
        $this->as(self::OWNER)->post('/item/'.self::ITEM.'/edit', ['title' => 'Lobster rush 2', 'description' => 'New words', 'tags' => 'Eco, team'])
            ->assertRedirect('/item/'.self::ITEM);
        $row = DB::table('item')->where('id', self::ITEM)->first();
        $this->assertSame('Lobster rush 2', $row->title);
        $this->assertSame(['eco', 'team'], json_decode($row->tags, true));
        $this->assertNotSame('2026-11-01 10:00:00.000000', $row->updated_at);

        $this->as(self::OWNER)->post('/item/'.self::ITEM.'/withdraw', ['withdrawn' => 'true'])->assertRedirect('/item/'.self::ITEM.'/withdrawn');
        $this->assertNotNull(DB::table('item')->where('id', self::ITEM)->value('deleted_at'));
        $this->as(self::OWNER)->post('/item/'.self::ITEM.'/withdraw', ['withdrawn' => 'false']);
        $this->assertNull(DB::table('item')->where('id', self::ITEM)->value('deleted_at'));

        // A container cannot be changed after publishing.
        $this->expectException(InvalidArgumentException::class);
        ItemWrites::update(self::ITEM, self::OWNER, false, ['container' => self::container()]);
    }

    public function test_a_moderator_edits_withdraws_and_features_any_item(): void
    {
        $this->assertSame([self::WITHDRAWN], Items::visibleTo(self::MODERATOR, true)->where('item.id', self::WITHDRAWN)->pluck('id')->all());
        $this->assertSame(['id' => self::ITEM, 'deleted_at' => null], ItemWrites::update(self::ITEM, self::MODERATOR, true, ['title' => 'Tidied']));
        $this->as(self::MODERATOR)->get('/item/'.self::WITHDRAWN.'/withdrawn')->assertOk()->assertSee('Old plan');

        $this->as(self::MODERATOR)->post('/item/'.self::ITEM.'/feature', ['id' => self::ITEM, 'featured' => 'true'])->assertRedirect();
        $row = DB::table('item')->where('id', self::ITEM)->first();
        $this->assertSame('Tidied', $row->title);
        $this->assertNotNull($row->featured_at);
        $this->assertSame(self::MODERATOR, $row->featured_by);
        $this->getJson('/api/v1/items')->assertJsonPath('items.0.featured_at', fn ($at) => $at !== null);

        // A withdrawn item is not featured, and taking one off works on any.
        $this->assertFalse(ItemWrites::feature(self::WITHDRAWN, Caller::account(self::MODERATOR, 'aal1'), true));
        $this->assertTrue(ItemWrites::feature(self::ITEM, Caller::account(self::MODERATOR, 'aal1'), false));
        $this->assertNull(DB::table('item')->where('id', self::ITEM)->value('featured_at'));
    }

    public function test_somebody_who_is_not_a_moderator_cannot_feature(): void
    {
        $this->as(self::STRANGER)->post('/item/'.self::ITEM.'/feature', ['id' => self::ITEM, 'featured' => 'true'])
            ->assertSessionHas('featureState', ['ok' => false, 'message' => 'Only a moderator can feature a gallery item.']);
        $this->assertNull(DB::table('item')->where('id', self::ITEM)->value('featured_at'));
    }

    public function test_reports_are_taken_from_anybody_once_and_handled_by_a_moderator(): void
    {
        $this->post('/item/'.self::ITEM.'/report', ['reason' => 'Spam'])->assertRedirect();
        $this->post('/item/'.self::ITEM.'/report', ['reason' => 'Spam again'])->assertRedirect();
        $this->assertSame(1, DB::table('report')->count());
        $this->assertTrue(Reports::file(['map_id' => self::MAP, 'kind' => 'crashes_engine', 'reason' => 'Crashes', 'reporter_id' => null]));
        $this->assertSame(2, DB::table('report')->count());

        // Only a moderator reads them.
        $this->get('/moderation')->assertNotFound();
        $this->as(self::STRANGER)->get('/moderation')->assertNotFound();

        $this->as(self::MODERATOR)->get('/moderation')->assertOk()->assertSee('Spam')->assertSee('Lobster rush')->assertSee('Crashes')->assertSee('Comet Catcher Remake');
        $report = DB::table('report')->whereNotNull('item_id')->value('id');
        $this->as(self::MODERATOR)->post('/moderation/reports', ['report_id' => $report, 'item_id' => self::ITEM, 'withdraw' => 'true'])->assertRedirect('/moderation');

        $this->assertNotNull(DB::table('item')->where('id', self::ITEM)->value('deleted_at'));
        $this->assertSame(self::MODERATOR, DB::table('report')->where('id', $report)->value('handled_by'));
    }

    public function test_capability_access_follows_the_session_and_its_second_factor(): void
    {
        $this->hubToken(self::MODERATOR);
        DB::table('auth_factor')->insert(['id' => 'f', 'user_id' => self::MODERATOR, 'friendly_name' => 'Phone', 'secret' => 'x', 'status' => 'verified', 'created_at' => '2026-10-01 10:00:00.000000', 'updated_at' => '2026-10-01 10:00:00.000000']);

        $aal1 = Caller::account(self::MODERATOR, 'aal1');
        $this->assertSame('verify', Capabilities::access($aal1, 'can_moderate'));
        $this->assertFalse(Capabilities::isModerator($aal1));
        $this->assertFalse(Capabilities::granted($aal1, 'can_moderate'));

        $aal2 = Caller::account(self::MODERATOR, 'aal2');
        $this->assertSame('granted', Capabilities::access($aal2, 'can_moderate'));
        $this->assertTrue(Capabilities::isModerator($aal2));
        $this->assertSame('none', Capabilities::access($aal2, 'can_seed_unit_assets'));

        $this->assertSame('none', Capabilities::access(Caller::account(self::STRANGER, 'aal1'), 'can_moderate'));
        $this->assertFalse(Capabilities::isModerator(Caller::nobody()));
        $this->assertSame('none', Capabilities::access(Caller::server(), 'can_moderate'));
    }

    public function test_the_current_author_name_is_the_display_name_or_unknown(): void
    {
        $this->hubToken(self::MODERATOR);

        $this->assertSame('Moddy', Author::currentName(self::MODERATOR));
        $this->assertSame('Stranger', Author::currentName(self::STRANGER));
        $this->assertSame('Unknown', Author::currentName('99999999-9999-4999-8999-999999999999'));
        $this->assertSame('Unknown', Author::currentName(null));
    }

    public function test_the_account_directory_lists_accounts_with_names_and_capabilities(): void
    {
        foreach ([self::OWNER => '2026-10-02 10:00:00.500000', self::MODERATOR => '2026-10-03 10:00:00.000000', self::STRANGER => '2026-10-01 10:00:00.000000'] as $id => $created) {
            $this->hubToken($id);
            DB::table('auth_user')->where('id', $id)->update(['created_at' => $created]);
        }
        $moderator = Caller::account(self::MODERATOR, 'aal1');
        $rows = Accounts::page($moderator, null, 0);
        $this->assertSame([self::MODERATOR, self::OWNER, self::STRANGER], array_column($rows, 'id'));
        $this->assertSame(['id' => self::MODERATOR, 'display_name' => 'Moddy', 'created_at' => '2026-10-03 10:00:00.000000', 'capabilities' => ['can_moderate']], array_replace($rows[0], ['created_at' => $rows[0]['created_at']->format('Y-m-d H:i:s.u')]));
        $this->assertSame('2026-10-02 10:00:00.500000', $rows[1]['created_at']->format('Y-m-d H:i:s.u'));
        $this->assertSame([self::STRANGER], array_column(Accounts::page($moderator, 'STRAN', 0), 'id'));
        $this->assertSame([self::OWNER], array_column(Accounts::page($moderator, self::OWNER, 0), 'id'));

        $this->as(self::MODERATOR)->get('/moderation/users')->assertOk()->assertSee('Moddy')->assertSee('Stranger');

        foreach ([Caller::account(self::STRANGER, 'aal1'), Caller::nobody(), Caller::server()] as $refused) {
            try {
                Accounts::page($refused, null, 0);
                $this->fail('a caller who does not moderate listed the accounts');
            } catch (NotAllowed) {
            }
        }
    }

    public function test_display_names_are_renamed_once_in_any_case_and_read_by_anybody(): void
    {
        $this->as(self::OWNER)->post('/account/rename', ['displayName' => 'STRANGER'])
            ->assertSessionHas('rename.error', 'That name is already in use, in any mix of capital and small letters. Choose another.');
        $this->as(self::OWNER)->post('/account/rename', ['displayName' => 'Owner the Second'])->assertSessionHas('rename.saved', 'Owner the Second');
        $this->assertSame('Owner the Second', DB::table('profile')->where('user_id', self::OWNER)->value('display_name'));

        // Nobody renames somebody else, and anybody reads a name.
        $this->assertSame('Stranger', Profiles::name(self::STRANGER));
        $this->expectException(NotAllowed::class);
        Profiles::rename(Caller::account(self::OWNER, 'aal1'), self::STRANGER, 'Taken');
    }

    public function test_a_new_account_gets_a_profile_as_the_sign_up_trigger_gave_one(): void
    {
        $fresh = 'eeeeeeee-0000-4000-8000-00000000000e';
        // `Owner` is taken in any case, so the next number.
        $this->assertSame('owner 2', Profiles::seed(['id' => $fresh, 'email' => 'x@example.test', 'user_metadata' => ['full_name' => ' owner ']]));
        $this->assertSame('owner 2', Profiles::seed(['id' => $fresh, 'user_metadata' => ['full_name' => 'Somebody else']]));

        $other = 'ffffffff-0000-4000-8000-00000000000f';
        $this->assertSame('mail', Profiles::seed(['id' => $other, 'email' => 'mail@example.test', 'user_metadata' => ['name' => 'x']]));
        $this->assertSame('Coilbox user 12345678', Profiles::base('12345678-9abc-4000-8000-000000000000', [], 'a@example.test'));
    }

    public function test_a_bearer_request_gives_a_new_coilbox_account_its_profile(): void
    {
        $fresh = 'eeeeeeee-0000-4000-8000-00000000000e';
        $token = $this->hubToken($fresh, ['email' => 'pilot@example.test', 'user_metadata' => ['preferred_username' => 'Pilot']]);

        $this->call('GET', '/api/v1/profile', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$token])->assertOk()->assertJsonPath('display_name', 'Pilot');
    }

    public function test_deleting_an_account_takes_its_items_profile_and_capabilities(): void
    {
        DB::table('report')->insert(['id' => '55555555-5555-4555-8555-555555555555', 'item_id' => self::ITEM, 'reason' => 'x', 'created_at' => '2026-11-01 10:00:00.000000', 'reporter_id' => self::OWNER]);
        DB::table('report')->insert(['id' => '66666666-6666-4666-8666-666666666666', 'map_id' => self::MAP, 'kind' => 'other', 'reason' => 'y', 'created_at' => '2026-11-01 10:00:00.000000', 'reporter_id' => self::OWNER]);

        AccountRows::forget(self::OWNER);

        $this->assertSame(0, DB::table('item')->where('author_id', self::OWNER)->count());
        $this->assertSame(0, DB::table('profile')->where('user_id', self::OWNER)->count());
        $this->assertSame(['66666666-6666-4666-8666-666666666666'], DB::table('report')->pluck('id')->all());
        $this->assertNull(DB::table('report')->value('reporter_id'));

        AccountRows::forget(self::MODERATOR);
        $this->assertSame(0, DB::table('user_capability')->count());
    }

    public function test_an_item_page_draws_the_good_participants_beside_bad_ones(): void
    {
        $bad = [];
        foreach ([['x'], (object) ['a' => 'x'], [['x']]] as $value) {
            $bad[] = ['kind' => 'you', 'name' => $value];
            $bad[] = ['kind' => 'ai', 'name' => $value];
            $bad[] = ['kind' => 'ai', 'ai' => ['name' => $value, 'shortName' => $value]];
            $bad[] = ['kind' => 'ai', 'allyTeam' => $value, 'side' => $value, 'color' => $value, 'team' => $value, 'ai' => $value];
            $bad[] = ['kind' => 'ai', 'spectator' => $value];
        }
        $container = self::container();
        $container->payload->participants = [...$bad, ['kind' => 'ai', 'allyTeam' => 1, 'ai' => ['name' => 'Goodbot', 'shortName' => 'BARb']]];
        $container->payload->startPosType = ['x'];
        DB::table('item')->where('id', self::ITEM)->update(['container' => json_encode($container)]);

        $this->get('/item/'.self::ITEM)->assertOk()->assertSee('Goodbot')->assertSee('playing across 2 teams');
        $this->as(self::OWNER)->get('/item/'.self::ITEM)->assertOk()->assertSee('Goodbot');
        $this->get('/item/'.self::ITEM.'/opengraph-image')->assertOk();
        $this->get('/gallery')->assertOk()->assertSee('Lobster rush');
        $this->get('/api/v1/items')->assertOk();
        $this->get('/i/'.self::ITEM)->assertOk();
    }
}
