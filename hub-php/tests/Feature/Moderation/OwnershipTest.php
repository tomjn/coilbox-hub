<?php

namespace Tests\Feature\Moderation;

use App\Domain\Account\Caller;
use App\Domain\Games\Cached;
use App\Domain\Maps\MapEdits;
use App\Domain\Moderation\OwnershipRequests;
use App\Domain\Points\CommunityPoints;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;

/** `/moderation/ownership`, every kind of ownership request on one page (#732). */
class OwnershipTest extends ModerationTestCase
{
    use RefreshDatabase;

    private const GAME = 'aaaaaaaa-1111-4000-8000-000000000001';

    private const MAP = 'aaaaaaaa-1111-4000-8000-000000000002';

    private const OTHER_MAP = 'aaaaaaaa-1111-4000-8000-000000000003';

    private const WIDGET = 'bbbbbbbb-2222-4000-8000-000000000001';

    private const SKIN = 'cccccccc-3333-4000-8000-000000000001';

    /** Owns everything before any request is decided. */
    private const OWNER = 'dddddddd-0000-4000-8000-00000000000a';

    private const ASKER = 'dddddddd-0000-4000-8000-00000000000b';

    private const STRANGER = 'dddddddd-0000-4000-8000-00000000000c';

    private const AT = '2026-10-01 10:00:00.000000';

    /** What each kind's request is for, as the page names it. */
    private const WHAT = [
        'game' => 'Game: byar',
        'map' => 'Map: Comet Catcher',
        'author' => 'Every map by beherith',
        'widget' => 'Widget: Unit stats',
        'skin' => 'Skin: Core Prime',
        'server' => 'Lobby server: Beyond All Reason',
        'player' => 'Player page: account 4001 on Beyond All Reason',
    ];

    private int $server;

    /** @var array<string, int> each kind's open request */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
        ]);
        DB::table('game')->insert([
            'id' => self::GAME, 'shortname' => 'byar', 'display_name' => 'Beyond All Reason', 'links' => '[]', 'conquest_factions' => '[]',
            'owner_user_id' => self::OWNER, 'created_at' => self::AT, 'updated_at' => self::AT,
        ]);
        foreach ([self::MAP => ['Comet Catcher', 'comet-catcher'], self::OTHER_MAP => ['Tabula', 'tabula']] as $id => [$name, $slug]) {
            DB::table('map')->insert([
                'id' => $id, 'map_name' => $name, 'slug' => $slug, 'width_elmos' => 6144, 'height_elmos' => 6144, 'world_height_min' => -10.0,
                'world_height_max' => 300.0, 'appearance' => '{}', 'curated_tags' => '[]', 'source_hash' => 'h', 'source_archive' => $name,
                'catalog_version' => 1, 'facts_digest' => 'd', 'seen_at' => self::AT, 'created_at' => self::AT, 'updated_at' => self::AT,
                'owner_user_id' => $id === self::MAP ? self::OWNER : null,
            ]);
        }
        DB::table('map_author')->insert(['map_id' => self::OTHER_MAP, 'credit_index' => 0, 'raw' => 'Beherith', 'key' => 'beherith']);
        DB::table('author_owner')->insert(['key' => 'beherith', 'user_id' => self::OWNER, 'created_at' => self::AT]);
        $source = 'https://gist.githubusercontent.com/someone/abc/raw/unit_stats.lua';
        DB::table('widget')->insert([
            'id' => self::WIDGET, 'source_url' => $source, 'source_key' => hash('sha256', $source),
            'title' => 'Unit stats', 'description' => 'Shows unit stats', 'author' => 'Someone', 'licence' => 'GPL-2.0-or-later',
            'owner_user_id' => self::OWNER, 'state' => 'listed', 'sha256' => str_repeat('ab', 32), 'size' => 100,
            'fetched_at' => self::AT, 'created_at' => self::AT, 'updated_at' => self::AT,
        ]);
        DB::table('skin')->insert([
            'id' => self::SKIN, 'source_repo' => 'someone/core-prime', 'source_key' => hash('sha256', 'someone/core-prime'),
            'title' => 'Core Prime', 'owner_user_id' => self::OWNER, 'state' => 'listed', 'created_at' => self::AT, 'updated_at' => self::AT,
        ]);
        $this->server = DB::table('lobby_server')->insertGetId([
            'label' => 'Beyond All Reason', 'slug' => 'bar', 'created_by' => self::MODERATOR, 'created_at' => self::AT, 'owner_user_id' => self::OWNER,
        ]);
        foreach ([self::OWNER => 'Old Owner', self::ASKER => 'Asker', self::STRANGER => 'Stranger', self::MODERATOR => 'Moddy'] as $id => $name) {
            DB::table('profile')->insert(['user_id' => $id, 'display_name' => $name, 'created_at' => self::AT, 'updated_at' => self::AT]);
        }
        DB::table('user_capability')->insert(['user_id' => self::MODERATOR, 'capability' => 'can_moderate', 'granted_at' => self::AT]);

        // One open request of each kind, a day apart, so the newest is the player claim's.
        $request = fn (string $state, string $day, string $note) => [
            'requested_by' => self::ASKER, 'requested_by_name' => 'Asker', 'note' => $note, 'state' => $state, 'created_at' => "2026-11-{$day} 10:00:00.000000",
        ];
        $this->ids = [
            'game' => DB::table('game_ownership_request')->insertGetId(['game_id' => self::GAME] + $request('open', '10', 'I run the game')),
            'map' => DB::table('map_ownership_request')->insertGetId(['map_id' => self::MAP] + $request('open', '11', 'I made the map')),
            'author' => DB::table('map_ownership_request')->insertGetId(['author_key' => 'beherith'] + $request('open', '12', 'I am Beherith')),
            'widget' => DB::table('widget_ownership_request')->insertGetId(['widget_id' => self::WIDGET] + $request('open', '13', 'I wrote it')),
            'skin' => DB::table('skin_ownership_request')->insertGetId(['skin_id' => self::SKIN, 'created_at' => '2026-11-13 12:00:00.000000'] + $request('open', '13', 'I made the skin')),
            'server' => DB::table('lobby_server_ownership_request')->insertGetId(['lobby_server_id' => $this->server] + $request('open', '14', 'I run the server')),
        ];
        // A player claim has no note. The owner's claim stands, and the asker's waits on it.
        $claim = fn (string $userId, string $name, string $state, string $day) => [
            'lobby_server_id' => $this->server, 'account_id' => 4001, 'user_id' => $userId, 'requested_by_name' => $name,
            'state' => $state, 'created_at' => "2026-11-{$day} 10:00:00.000000",
        ];
        DB::table('player_claim')->insert($claim(self::OWNER, 'Old Owner', 'approved', '01'));
        $this->ids['player'] = DB::table('player_claim')->insertGetId($claim(self::ASKER, 'Asker', 'open', '15'));
    }

    private function as(string $userId): static
    {
        return $this->signedInAs($userId);
    }

    private function decide(string $kind, bool $approve, string $as = self::MODERATOR, array $extra = []): TestResponse
    {
        return $this->as($as)->post('/moderation/ownership/decide', ['kind' => $kind, 'request_id' => (string) $this->ids[$kind], 'approve' => $approve ? 'true' : 'false'] + $extra);
    }

    /** Who owns the thing each kind's request is for. */
    private function owner(string $kind): ?string
    {
        return match ($kind) {
            'game' => DB::table('game')->where('id', self::GAME)->value('owner_user_id'),
            'map' => DB::table('map')->where('id', self::MAP)->value('owner_user_id'),
            'author' => DB::table('author_owner')->where('key', 'beherith')->value('user_id'),
            'widget' => DB::table('widget')->where('id', self::WIDGET)->value('owner_user_id'),
            'skin' => DB::table('skin')->where('id', self::SKIN)->value('owner_user_id'),
            'server' => DB::table('lobby_server')->where('id', $this->server)->value('owner_user_id'),
            'player' => DB::table('player_claim')->where('state', 'approved')->value('user_id'),
        };
    }

    private function state(string $kind): string
    {
        $table = ['game' => 'game_ownership_request', 'map' => 'map_ownership_request', 'author' => 'map_ownership_request', 'widget' => 'widget_ownership_request', 'skin' => 'skin_ownership_request', 'server' => 'lobby_server_ownership_request', 'player' => 'player_claim'][$kind];

        return (string) DB::table($table)->where('id', $this->ids[$kind])->value('state');
    }

    /** @return array<string, array{string}> */
    public static function kinds(): array
    {
        return array_combine(array_keys(OwnershipRequests::KINDS), array_map(fn ($kind) => [$kind], array_keys(OwnershipRequests::KINDS)));
    }

    public function test_every_kind_in_the_list_has_a_test_name_for_what_it_asks_for(): void
    {
        $this->assertSame(array_keys(OwnershipRequests::KINDS), array_keys(self::WHAT));
    }

    public function test_every_open_request_shows_newest_first_with_its_link_asker_note_and_owner(): void
    {
        $response = $this->as(self::MODERATOR)->get('/moderation/ownership')->assertOk()
            ->assertSee('<title>Ownership requests - Moderation - Coilbox Hub</title>', false)
            ->assertSeeInOrder(array_reverse(array_values(self::WHAT)))
            ->assertSee('href="/games/byar"', false)
            ->assertSee('href="/map/comet-catcher"', false)
            ->assertSee('href="/maps?author=beherith"', false)
            ->assertSee('href="/widget/'.self::WIDGET.'"', false)
            ->assertSee('href="/skin/'.self::SKIN.'"', false)
            ->assertSee('href="/servers/bar"', false)
            ->assertSee('Asked by Asker')
            ->assertSee(['I run the game', 'I made the map', 'I am Beherith', 'I wrote it', 'I made the skin', 'I run the server'])
            ->assertSee('Owned by Old Owner.');
        $this->assertMatchesRegularExpression('#href="/moderation/ownership"\s+aria-current="page"#', $response->getContent());
        foreach ($this->ids as $kind => $id) {
            $response->assertSee('name="kind" value="'.$kind.'"', false)->assertSee('name="request_id" value="'.$id.'"', false);
        }
    }

    #[DataProvider('kinds')]
    public function test_the_kind_filter_shows_only_that_kind(string $kind): void
    {
        $response = $this->as(self::MODERATOR)->get('/moderation/ownership?kind='.$kind)->assertOk()->assertSee(self::WHAT[$kind])
            // A decision comes back to the same filter.
            ->assertSee('name="show_kind" value="'.$kind.'"', false);
        foreach (self::WHAT as $other => $what) {
            if ($other !== $kind) {
                $response->assertDontSee($what);
            }
        }
    }

    public function test_the_state_filter_shows_decided_requests_without_buttons(): void
    {
        $this->decide('game', true)->assertRedirect('/moderation/ownership');
        $this->decide('widget', false)->assertRedirect('/moderation/ownership');

        $this->as(self::MODERATOR)->get('/moderation/ownership')->assertOk()
            ->assertDontSee(self::WHAT['game'])->assertDontSee(self::WHAT['widget'])->assertSee(self::WHAT['map']);
        $this->as(self::MODERATOR)->get('/moderation/ownership?state=approved')->assertOk()
            ->assertSee(self::WHAT['game'])->assertSee('Owned by Asker.')->assertDontSee(self::WHAT['widget'])->assertDontSee(self::WHAT['map'])
            ->assertDontSee('/moderation/ownership/decide');
        $declined = $this->as(self::MODERATOR)->get('/moderation/ownership?state=declined&kind=widget')->assertOk()
            ->assertSee(self::WHAT['widget'])->assertDontSee(self::WHAT['game'])->assertDontSee('/moderation/ownership/decide');
        // Each chip keeps the other filter, and the widget chip turns the kind filter off.
        $this->assertMatchesRegularExpression('#href="/moderation/ownership\?kind=widget&amp;state=declined"\s+aria-current="true"#', $declined->getContent());
        $declined->assertSee('href="/moderation/ownership?state=declined"', false)->assertSee('href="/moderation/ownership?kind=widget"', false);
        $this->as(self::MODERATOR)->get('/moderation/ownership?state=declined&kind=map')->assertOk()->assertSee('No request has been declined.');
    }

    public function test_an_unknown_filter_falls_back_to_every_open_request(): void
    {
        $this->as(self::MODERATOR)->get('/moderation/ownership?kind=planet&state=lost')->assertOk()->assertSee(array_values(self::WHAT));
    }

    #[DataProvider('kinds')]
    public function test_approving_moves_ownership_to_the_asker(string $kind): void
    {
        $this->decide($kind, true, extra: ['show_kind' => $kind])->assertRedirect('/moderation/ownership?kind='.$kind);

        $this->assertSame('approved', $this->state($kind));
        $this->assertSame(self::ASKER, $this->owner($kind));
        // A decided request cannot be decided again.
        $this->decide($kind, false)->assertSessionHas('ownershipError', OwnershipRequests::NOT_DECIDED);
        $this->assertSame('approved', $this->state($kind));
    }

    #[DataProvider('kinds')]
    public function test_declining_leaves_the_owner_alone(string $kind): void
    {
        $this->decide($kind, false)->assertRedirect('/moderation/ownership');

        $this->assertSame('declined', $this->state($kind));
        $this->assertSame(self::OWNER, $this->owner($kind));
    }

    #[DataProvider('kinds')]
    public function test_an_id_with_trailing_letters_decides_nothing(string $kind): void
    {
        $this->as(self::MODERATOR)->post('/moderation/ownership/decide', ['kind' => $kind, 'request_id' => $this->ids[$kind].'abc', 'approve' => 'true'])
            ->assertSessionMissing('ownershipDone');

        $this->assertSame('open', $this->state($kind));
        $this->assertSame(self::OWNER, $this->owner($kind));
    }

    public function test_each_kind_chip_counts_its_requests_whatever_the_filter(): void
    {
        $html = $this->as(self::MODERATOR)->get('/moderation/ownership?kind=game')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#>All <span[^>]*>7</span></a>#', $html);
        foreach (OwnershipRequests::KINDS as $label) {
            $this->assertMatchesRegularExpression('#>'.$label.' <span[^>]*>1</span></a>#', $html);
        }
    }

    public function test_a_request_for_something_owned_says_approving_takes_it_from_the_owner(): void
    {
        $html = $this->as(self::MODERATOR)->get('/moderation/ownership?kind=game')->assertOk()
            ->assertSee('Owned by Old Owner. Approving takes it from them.')->getContent();

        // A second click, because nothing gives it back.
        $this->assertMatchesRegularExpression('#<details\s*>\s*<summary[^>]*>Approve and replace Old Owner.*?name="approve" value="true"[^>]*>Yes, give it to Asker</button>.*?</details>#s', $html);
    }

    /**
     * Profile names are unique, but a request keeps the name its asker had when
     * they asked, so it can match the current owner's name while being another account.
     */
    #[DataProvider('kinds')]
    public function test_a_request_from_an_account_sharing_the_owners_name_still_warns_before_replacing(string $kind): void
    {
        foreach (['game_ownership_request', 'map_ownership_request', 'widget_ownership_request', 'skin_ownership_request', 'lobby_server_ownership_request', 'player_claim'] as $table) {
            DB::table($table)->update(['requested_by_name' => 'Old Owner']);
        }

        $html = $this->as(self::MODERATOR)->get('/moderation/ownership?kind='.$kind)->assertOk()
            ->assertSee('Owned by Old Owner. Approving takes it from them.')->getContent();

        $this->assertMatchesRegularExpression('#<details\s*>\s*<summary[^>]*>Approve and replace Old Owner.*?name="approve" value="true"[^>]*>Yes, give it to Old Owner</button>.*?</details>#s', $html);
    }

    #[DataProvider('kinds')]
    public function test_the_asker_already_owning_it_shows_no_replace_warning(string $kind): void
    {
        $table = ['game' => 'game', 'map' => 'map', 'widget' => 'widget', 'skin' => 'skin', 'server' => 'lobby_server'][$kind] ?? null;
        match ($kind) {
            'author' => DB::table('author_owner')->where('key', 'beherith')->update(['user_id' => self::ASKER]),
            'server' => DB::table($table)->where('id', $this->server)->update(['owner_user_id' => self::ASKER]),
            'player' => DB::table('player_claim')->where('state', 'approved')->update(['user_id' => self::ASKER]),
            default => DB::table($table)->where('owner_user_id', self::OWNER)->update(['owner_user_id' => self::ASKER]),
        };

        $this->as(self::MODERATOR)->get('/moderation/ownership?kind='.$kind)->assertOk()
            ->assertSee('Owned by Asker.')->assertDontSee('Approving takes it from them')->assertDontSee('Approve and replace');
    }

    public function test_a_kind_that_could_not_be_read_shows_no_count_and_no_total(): void
    {
        Schema::drop('widget_ownership_request');

        $html = $this->as(self::MODERATOR)->get('/moderation/ownership')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('#>Games <span[^>]*>1</span></a>#', $html);
        $this->assertMatchesRegularExpression('#>Widgets\s*</a>#', $html);
        $this->assertMatchesRegularExpression('#>All\s*</a>#', $html);
    }

    public function test_a_decision_says_what_happened(): void
    {
        $this->decide('game', true, extra: ['what' => 'Game: byar', 'asker' => 'Asker'])->assertSessionHas('ownershipDone', 'Approved. Asker now owns Game: byar.');
        $this->assertSame(self::MODERATOR, DB::table('game_ownership_request')->where('id', $this->ids['game'])->value('decided_by'));
        $this->decide('widget', false, extra: ['what' => 'Widget: Unit stats', 'asker' => 'Asker'])->assertSessionHas('ownershipDone', "Declined Asker's request for Widget: Unit stats.");

        $this->as(self::MODERATOR)->get('/moderation/ownership')->assertSee("Declined Asker's request for Widget: Unit stats.");
    }

    public function test_a_request_decided_already_is_not_reported_as_decided_again(): void
    {
        $this->decide('game', false);

        $this->decide('game', true, extra: ['what' => 'Game: byar', 'asker' => 'Asker'])
            ->assertSessionMissing('ownershipDone')
            ->assertSessionHas('ownershipError', OwnershipRequests::NOT_DECIDED);
        $this->assertSame(self::OWNER, $this->owner('game'));
    }

    public function test_a_game_request_declined_by_another_moderator_at_the_same_moment_stays_declined(): void
    {
        $declined = false;
        // The other moderator's answer lands after this one read the request and before it is decided.
        DB::beforeExecuting(function (string $sql) use (&$declined): void {
            if ($declined || ! str_starts_with($sql, 'update') || ! str_contains($sql, 'game_ownership_request')) {
                return;
            }
            $declined = true;
            DB::table('game_ownership_request')->where('id', $this->ids['game'])->update(['state' => 'declined', 'decided_by' => self::STRANGER]);
        });

        $this->decide('game', true, extra: ['what' => 'Game: byar', 'asker' => 'Asker'])
            ->assertSessionMissing('ownershipDone')
            ->assertSessionHas('ownershipError', OwnershipRequests::NOT_DECIDED);

        $this->assertTrue($declined);
        $this->assertSame('declined', $this->state('game'));
        $this->assertSame(self::STRANGER, DB::table('game_ownership_request')->where('id', $this->ids['game'])->value('decided_by'));
        $this->assertSame(self::OWNER, $this->owner('game'));
        $this->assertSame(0, DB::table('community_point')->where('kind', CommunityPoints::GAME_OWNER)->count());
    }

    public function test_approving_an_author_covers_every_map_credited_to_them(): void
    {
        $this->decide('author', true);

        $this->assertSame([self::ASKER], DB::table('author_owner')->where('key', 'beherith')->pluck('user_id')->all());
        $this->assertTrue(MapEdits::canEdit(Caller::account(self::ASKER, 'aal1'), self::OTHER_MAP));
    }

    public function test_approving_a_game_clears_its_cached_page_so_the_new_owner_gets_the_edit_controls(): void
    {
        $page = Cached::gamePage('byar');
        $this->assertSame(self::OWNER, $page['owner_user_id'] ?? null);

        $this->decide('game', true);

        $this->assertSame(self::ASKER, Cached::gamePage('byar')['owner_user_id'] ?? null);
    }

    public function test_approving_a_game_moves_its_owner_points(): void
    {
        $this->decide('game', true);

        $this->assertSame(100, CommunityPoints::total(self::ASKER));
        $this->assertSame(0, CommunityPoints::total(self::OWNER));
    }

    public function test_a_non_moderator_is_refused_the_page(): void
    {
        $this->as(self::STRANGER)->get('/moderation/ownership')->assertNotFound();
        $this->get('/moderation/ownership')->assertNotFound();
    }

    #[DataProvider('kinds')]
    public function test_a_non_moderator_decides_nothing(string $kind): void
    {
        $this->decide($kind, true, self::STRANGER)->assertRedirect('/moderation/ownership');
        $this->flushSession()->post('/moderation/ownership/decide', ['kind' => $kind, 'request_id' => (string) $this->ids[$kind], 'approve' => 'true'])
            ->assertRedirect('/moderation/ownership');

        $this->assertSame('open', $this->state($kind));
        $this->assertSame(self::OWNER, $this->owner($kind));
    }

    public function test_the_old_decide_routes_are_gone(): void
    {
        foreach (['/moderation/games/decide', '/moderation/maps/decide-ownership', '/moderation/widgets/decide-ownership'] as $path) {
            $this->assertTrue($this->as(self::MODERATOR)->post($path, ['request_id' => (string) $this->ids['game'], 'approve' => 'true'])->isClientError(), $path);
        }
        $this->assertSame('open', $this->state('game'));
    }

    public function test_the_games_and_maps_pages_no_longer_show_requests(): void
    {
        $games = $this->as(self::MODERATOR)->get('/moderation/games')->assertOk()->assertSee('<title>Games - Moderation - Coilbox Hub</title>', false);
        $maps = $this->as(self::MODERATOR)->get('/moderation/maps')->assertOk();
        foreach ([$games, $maps] as $page) {
            $page->assertDontSee('Ownership requests')->assertDontSee('decide')->assertDontSee('Asker')
                ->assertSee('<a href="/moderation/ownership"', false);
            foreach (self::WHAT as $what) {
                $page->assertDontSee($what);
            }
        }
    }
}
