<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\AutohostKeys;
use App\Domain\Replays\FileSummary;
use App\Domain\Replays\ReplayReader;
use App\Domain\Replays\ReplaySeeders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\ChecksReplays;
use Tests\Feature\Moderation\ModerationTestCase;

/** A SPADS autohost sends replays with a key, and the hub builds the summary from the file (#751). */
class AutohostReplayTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;

    private const GAME_ID = '9f2c4b1ad07e5386c1f4a92b6e8d0375';

    private const SHA = '77ab12c4d0e9f8a7b6c5d4e3f2a1b0c9d8e7f6a5b4c3d2e1f0a9b8c7d6e5f4a3';

    private const MF = '4c6cd26ab1dba4f017aa9248910cc3e0';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.games_store' => 'mariadb',
            'hub.maps_store' => 'mariadb',
            'hub.pictures_store' => 'mariadb',
            'hub.mirrors_store' => 'mariadb',
            'hub.mirrors.secret_key' => self::fixtureKeys()['hub_secret_key'],
            'hub.mirrors.next_secret_key' => '',
            'hub.mirrors.reservation' => 86400,
            'app.url' => 'https://hub.test',
        ]);
        $this->replayMirror();
        Queue::fake();
        // Some test files without RefreshDatabase leave this account in auth_user through bearer requests.
        DB::table('auth_user')->where('id', self::USER)->delete();
        DB::table('auth_user')->insert([
            'id' => self::USER, 'email' => 'host@example.test', 'email_confirmed_at' => '2026-01-01 00:00:00.000000',
            'app_metadata' => '{}', 'user_metadata' => '{}', 'is_anonymous' => false,
            'created_at' => '2026-01-01 00:00:00.000000', 'copied_at' => '2026-11-19 00:00:00.000000', 'copy_hash' => str_repeat('0', 40),
        ]);
    }

    private function key(): string
    {
        ReplaySeeders::grant(self::USER, self::MODERATOR);

        return AutohostKeys::create(self::USER, 'SF autohost 1', self::MODERATOR);
    }

    /** @param array<string, mixed> $body */
    private function send(string $key, array $body = []): TestResponse
    {
        return $this->call('POST', '/api/v1/replays/uploads', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$key, 'CONTENT_TYPE' => 'application/json'],
            json_encode($body + ['game_id' => self::GAME_ID, 'sha256' => self::SHA, 'size' => 684112]));
    }

    public function test_an_autohost_key_sends_a_replay_with_no_name_or_summary(): void
    {
        $key = $this->key();

        $this->send($key)->assertCreated()->assertJsonPath('upload.game_id', self::GAME_ID);

        $row = DB::table('replay')->where('game_id', self::GAME_ID)->first();
        $this->assertSame(self::USER, $row->uploader);
        $this->assertNull($row->summary);
        $sender = DB::table('replay_sender')->first();
        $this->assertSame(['SF autohost 1', 1], [$sender->name, (int) $sender->seeded]);
        $this->assertNotNull(DB::table('autohost_key')->value('last_used_at'));

        $this->call('GET', '/api/v1/replays/'.self::GAME_ID.'/uploads/status', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$key])
            ->assertOk()->assertJsonPath('replay.state', 'uploading');
    }

    public function test_a_key_is_refused_once_revoked_or_once_its_account_loses_the_grant(): void
    {
        $key = $this->key();
        AutohostKeys::revoke((string) DB::table('autohost_key')->value('id'));
        $this->send($key)->assertStatus(401);

        $key = AutohostKeys::create(self::USER, 'again', self::MODERATOR);
        ReplaySeeders::revoke(self::USER);
        $this->send($key)->assertStatus(401);
        $this->assertSame(0, DB::table('autohost_key')->count());
        $this->assertNull(AutohostKeys::create(self::USER, 'no grant', self::MODERATOR));
        $this->assertSame(0, DB::table('replay')->count());
    }

    public function test_an_unknown_key_and_a_key_on_another_route_are_refused(): void
    {
        $key = $this->key();

        $this->send(AutohostKeys::PREFIX.'nope')->assertStatus(401);
        $this->call('GET', '/api/v1/profile', [], [], [], ['HTTP_AUTHORIZATION' => 'Bearer '.$key])->assertStatus(401);
    }

    public function test_a_built_summary_matches_coilbox_s_on_real_replays(): void
    {
        foreach (['bar-tangerine', 'sf-tumult'] as $fixture) {
            $want = self::summary($fixture);
            $built = FileSummary::of((new ReplayReader)->read(base_path('tests/Fixtures/replays/'.$fixture.'.sdfz')));

            $this->assertSame(array_keys($want), array_keys($built), $fixture);
            foreach (array_diff(array_keys($want), ['units', 'players']) as $key) {
                $this->assertEquals($want[$key], $built[$key], $fixture.' '.$key);
            }
            // Factions come from the catalogue, which these tests do not load.
            $seats = fn (array $players) => collect($players)->map(fn ($p) => [$p['name'], $p['team'], $p['ally_team']])->sort()->values()->all();
            $this->assertSame($seats($want['players']), $seats($built['players']), $fixture.' players');
        }
    }

    public function test_a_bar_replay_names_its_units_from_its_unit_list(): void
    {
        $want = array_column(self::summary('bar-tangerine')['units'], 'name', 'unit_def_id');
        $built = FileSummary::of((new ReplayReader)->read(base_path('tests/Fixtures/replays/bar-tangerine.sdfz')));

        // Coilbox lists the units in build orders. The hub adds the start units picks name.
        $shared = 0;
        foreach ($built['units'] as $unit) {
            if (isset($want[$unit['unit_def_id']])) {
                $this->assertSame($want[$unit['unit_def_id']], $unit['name']);
                $shared++;
            }
        }
        $this->assertSame(count($want), $shared);
    }

    /**
     * A Splinter Faction release with `$count` units, named so that sorting
     * puts `u001` first, with a revision each.
     *
     * @param  list<string>|null  $startUnits
     */
    private function sfRelease(int $count, bool $full, ?array $startUnits = null): void
    {
        $now = '2026-11-20 10:00:00.000000';
        DB::table('game')->insert(['id' => 'aaaaaaaa-0000-4000-8000-000000000001', 'shortname' => 'sf', 'display_name' => 'SplinterFaction',
            'links' => '[]', 'conquest_factions' => '[]', 'start_units' => $startUnits === null ? null : json_encode($startUnits),
            'created_at' => $now, 'updated_at' => $now]);
        DB::table('game_version')->insert(['game_id' => 'aaaaaaaa-0000-4000-8000-000000000001', 'version' => '0.1.95',
            'first_seen_at' => $now, 'last_seen_at' => $now, 'reported_in_full' => $full]);
        for ($i = $count; $i >= 1; $i--) {
            $name = sprintf('u%03d', $i);
            $stats = json_encode(['metalCost' => $i, 'energyCost' => 10 * $i, 'buildTime' => 100]);
            $id = DB::table('game_unit')->insertGetId(['game_id' => 'aaaaaaaa-0000-4000-8000-000000000001', 'unit_name' => $name, 'full_name' => 'Unit '.$i,
                'build_options' => '[]', 'stats' => $stats, 'facts_digest' => 'd', 'morph_targets' => '[]',
                'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
            DB::table('game_unit_revision')->insert(['unit_id' => $id, 'version' => '0.1.95', 'full_name' => 'Unit '.$i,
                'build_options' => '[]', 'stats' => $stats, 'facts_digest' => 'd', 'morph_targets' => '[]', 'recorded_at' => $now]);
        }
    }

    /** @return array<int, string> the built summary's names by unit def id */
    private static function sfNames(): array
    {
        $built = FileSummary::of((new ReplayReader)->read(base_path('tests/Fixtures/replays/sf-tumult.sdfz')));

        return array_column($built['units'], 'name', 'unit_def_id');
    }

    /** @return list<string> the catalogue names `sfRelease` gives the units the fixture's faction picks name */
    private static function sfPickedNames(): array
    {
        $replay = (new ReplayReader)->read(base_path('tests/Fixtures/replays/sf-tumult.sdfz'));
        $names = [];
        foreach ($replay->stream->luaMessagesOf('faction_pick') as $message) {
            if ($message->value?->unitDefId !== null) {
                $names[] = sprintf('U%03d', $message->value->unitDefId);
            }
        }

        return array_values(array_unique($names));
    }

    public function test_another_game_s_units_are_named_by_sorted_order_from_a_full_release(): void
    {
        // Upper case start units, as a game may list them. The engine's names are lower case.
        $picked = self::sfPickedNames();
        $this->assertNotSame([], $picked);
        $this->sfRelease(140, true, $picked);

        $built = FileSummary::of((new ReplayReader)->read(base_path('tests/Fixtures/replays/sf-tumult.sdfz')));
        $units = array_column($built['units'], null, 'unit_def_id');

        foreach (array_column(self::summary('sf-tumult')['units'], 'unit_def_id') as $id) {
            $this->assertSame(sprintf('u%03d', $id), $units[$id]['name']);
        }
        $this->assertSame(['unit_def_id' => 9, 'name' => 'u009', 'display_name' => 'Unit 9', 'metal' => 9, 'energy' => 90, 'build_time' => 100, 'category' => null], $units[9]);
    }

    public function test_another_game_s_units_stay_unnamed_when_the_catalogue_cannot_be_trusted(): void
    {
        $this->sfRelease(140, true);
        $this->assertSame([], self::sfNames(), 'a game with no start units to check picks against');

        DB::table('game_unit_revision')->delete();
        DB::table('game_unit')->delete();
        DB::table('game_version')->delete();
        DB::table('game')->delete();
        $this->sfRelease(140, false, self::sfPickedNames());
        $this->assertSame([], self::sfNames(), 'a release not reported in full');

        DB::table('game_unit_revision')->delete();
        DB::table('game_unit')->delete();
        DB::table('game_version')->delete();
        DB::table('game')->delete();
        $this->sfRelease(100, true, self::sfPickedNames());
        $this->assertSame([], self::sfNames(), 'fewer units than the highest id');
    }

    public function test_a_faction_pick_on_a_unit_that_is_not_a_start_unit_drops_the_catalogue_names(): void
    {
        $this->sfRelease(140, true, ['fedcommander', 'lozcommander']);

        $this->assertSame([], self::sfNames());
    }

    public function test_a_replay_sent_with_no_summary_is_listed_with_the_built_one(): void
    {
        $this->uploaded(self::BAR, 'bar-tangerine', [], 'SF autohost 1');
        DB::table('replay')->update(['summary' => null]);
        DB::table('replay_sender')->update(['seeded' => true]);

        $this->check(self::BAR);

        $row = DB::table('replay')->where('game_id', self::BAR)->first();
        $this->assertSame('listed', $row->state);
        $this->assertEquals(self::summary('bar-tangerine')['build_orders'], json_decode($row->summary, true)['build_orders']);
        $this->assertSame(6, DB::table('replay_player')->where('game_id', self::BAR)->where('kind', 'player')->count());
        $this->assertNotSame(0, DB::table('replay_team')->where('game_id', self::BAR)->count());
    }

    public function test_a_replay_sent_with_no_summary_is_still_refused_when_unfinished(): void
    {
        $this->uploaded(self::MF, 'mf-valles', [], 'SF autohost 1');
        DB::table('replay')->update(['summary' => null]);

        $this->check(self::MF);

        $this->assertDatabaseMissing('replay', ['game_id' => self::MF]);
        $refusal = DB::table('replay_refusal')->first();
        $this->assertSame('no_game_over', $refusal->reason);
        $this->assertNull($refusal->summary);
    }
}
