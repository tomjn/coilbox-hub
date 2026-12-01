<?php

namespace Tests\Feature\Games;

use App\Domain\Games\Milestones;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\TestCase;

/**
 * The milestones each game's replays are timed against (#803): the general
 * ones worked out from the catalogue, and the units an owner or a moderator
 * adds on the edit page.
 */
class MilestonesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameCatalogue;

    private const MODERATOR = '33333333-3333-3333-3333-333333333333';

    protected function setUp(): void
    {
        parent::setUp();
        $this->useLocalCatalogue();
        $this->seedCatalogue();
        $this->withoutMiddleware(ValidateCsrfToken::class);

        $at = '2026-08-21 10:00:00.000000';
        $units = [
            ['armlab', 'Bot Lab', '["armck","armpw"]', '{"health":2900,"builder":true}'],
            ['armck', 'Construction Bot', '["armsolar","armllt"]', '{"maxVelocity":36,"builder":true}'],
            ['armca', 'Construction Aircraft', '["armsolar"]', '{"canFly":true,"builder":true}'],
            ['armpw', 'Peewee', '[]', '{"maxVelocity":81,"weapons":[{"range":180}]}'],
            ['armllt', 'Light Laser Tower', '[]', '{"weapons":[{"range":430}]}'],
            ['armatlas', 'Atlas', '[]', '{"canFly":true,"transportCapacity":1}'],
            ['armmex', 'Metal Extractor', '[]', '{"extractsMetal":0.001}'],
            ['armfus', 'Fusion Reactor', '[]', '{"energyMake":1000}'],
            ['armrad', 'Radar Tower', '[]', '{"radarDistance":2100}'],
        ];
        foreach ($units as $i => [$name, $full, $options, $stats]) {
            DB::table('game_unit')->insert([
                'id' => 10 + $i, 'game_id' => self::GAME, 'unit_name' => $name, 'full_name' => $full, 'faction_key' => 'arm',
                'build_options' => $options, 'stats' => $stats, 'facts_digest' => 'd'.$i, 'source_version' => '2.0',
                'removed_at' => null, 'last_seen_at' => $at, 'created_at' => $at, 'updated_at' => $at, 'snippet' => null, 'morph_targets' => '[]',
            ]);
        }
        // Solar Collector earns energy, at every release.
        DB::table('game_unit')->where('unit_name', 'armsolar')->update(['stats' => '{"energyMake":20}']);
    }

    private function as(string $userId): static
    {
        return $this->withSession(['supabase' => [
            'access_token' => 'access', 'refresh_token' => 'refresh', 'expires_at' => time() + 3600,
            'user_id' => $userId, 'aal' => 'aal2',
        ]]);
    }

    /** @return array<string, list<string>> */
    private static function byKey(array $milestones): array
    {
        return array_column($milestones, 'units', 'key');
    }

    public function test_each_kind_of_unit_is_read_from_its_facts(): void
    {
        $this->assertSame('factory', Milestones::kind(['builder' => true], ['a']));
        $this->assertSame('constructor', Milestones::kind(['maxVelocity' => 30], ['a']));
        $this->assertSame('constructor', Milestones::kind(['canFly' => true], ['a']));
        $this->assertNull(Milestones::kind(['maxVelocity' => 30], ['a'], startUnit: true));
        $this->assertSame('fighter', Milestones::kind(['maxVelocity' => 30, 'weapons' => [['range' => 1]]], []));
        $this->assertSame('defence', Milestones::kind(['weapons' => [['range' => 1]]], []));
        $this->assertSame('transport', Milestones::kind(['maxVelocity' => 90, 'transportCapacity' => 4], []));
        $this->assertSame('economy', Milestones::kind(['windGenerator' => 25], []));
        $this->assertSame('economy', Milestones::kind(['energyUpkeep' => -5], []));
        $this->assertNull(Milestones::kind(['radarDistance' => 2000], []));
        $this->assertNull(Milestones::kind([], []));
    }

    public function test_a_game_with_no_owner_choices_still_has_the_general_milestones(): void
    {
        $milestones = Milestones::of(self::GAME, null);

        $this->assertSame(['factory', 'constructor', 'fighter', 'defence', 'economy', 'transport'], array_column($milestones, 'key'));
        $this->assertSame([
            'factory' => ['armlab'],
            // The commander builds too, but it is the start unit.
            'constructor' => ['armca', 'armck'],
            'fighter' => ['armpw'],
            'defence' => ['armllt'],
            'economy' => ['armfus', 'armmex', 'armsolar'],
            'transport' => ['armatlas'],
        ], self::byKey($milestones));
        $this->assertSame('First factory', $milestones[0]['label']);
    }

    public function test_a_release_uses_its_own_facts_and_skips_units_it_does_not_have(): void
    {
        DB::table('game_milestone_unit')->insert([
            ['game_id' => self::GAME, 'unit_name' => 'armfus', 'label' => 'Fusion', 'created_at' => now(), 'updated_at' => now()],
            ['game_id' => self::GAME, 'unit_name' => 'armlab', 'label' => 'Lab', 'created_at' => now(), 'updated_at' => now()],
        ]);
        // Release 1.0 had only the commander and the bot lab, so the fusion milestone is skipped there.
        DB::table('game_unit_revision')->insert([
            'id' => 20, 'unit_id' => 10, 'version' => '1.0', 'full_name' => 'Bot Lab', 'faction_key' => 'arm',
            'build_options' => '["armpw"]', 'stats' => '{}', 'facts_digest' => 'x', 'recorded_at' => now(), 'morph_targets' => '[]',
        ]);

        $old = Milestones::of(self::GAME, '1.0');

        $this->assertSame(['factory' => ['armlab'], Milestones::UNIT_KEY.'armlab' => ['armlab']], self::byKey($old));
        $this->assertSame('Lab', $old[1]['label']);
        // A release reported in part, or not at all, has the current units.
        $this->assertArrayHasKey(Milestones::UNIT_KEY.'armfus', self::byKey(Milestones::of(self::GAME, '2.0')));
        $this->assertArrayHasKey(Milestones::UNIT_KEY.'armfus', self::byKey(Milestones::of(self::GAME, '9.9')));
    }

    public function test_a_partly_reported_release_uses_the_facts_it_reported(): void
    {
        // At release 2.0 the solar collector was reported with a gun.
        DB::table('game_unit_revision')->insert([
            'id' => 21, 'unit_id' => 2, 'version' => '2.0', 'full_name' => 'Solar Collector', 'faction_key' => 'arm',
            'build_options' => '[]', 'stats' => '{"weapons":[{"range":1}]}', 'facts_digest' => 'y', 'recorded_at' => now(), 'morph_targets' => '[]',
        ]);

        $units = self::byKey(Milestones::of(self::GAME, '2.0'));

        $this->assertSame(['armllt', 'armsolar'], $units['defence']);
        $this->assertSame(['armfus', 'armmex'], $units['economy']);
    }

    public function test_an_unknown_game_has_no_milestones(): void
    {
        $this->assertSame([], Milestones::of('00000000-0000-4000-8000-00000000ffff', null));
    }

    public function test_the_owner_adds_renames_and_removes_a_milestone_on_the_edit_page(): void
    {
        $this->fakeSupabaseRemainder();
        Http::fake(['https://sb.test/*' => Http::response([])]);

        $this->as(self::OWNER)->post('/games/BA/edit/milestones/add', ['_form' => 'milestones', 'unit_name' => 'armfus', 'milestone_label' => '  Fusion  '])
            ->assertRedirect('/games/BA/edit#milestones')->assertSessionHas('toggle.message', Milestones::MESSAGES['added']);
        $this->assertSame([['unit_name' => 'armfus', 'label' => 'Fusion']], Milestones::chosen(self::GAME));

        $this->as(self::OWNER)->get('/games/BA/edit')->assertOk()
            ->assertSee('id="milestones"', false)
            ->assertSee('First factory')
            ->assertSee('value="Fusion"', false)
            ->assertSee('Remove Fusion');

        $this->as(self::OWNER)->post('/games/BA/edit/milestones/rename', ['unit_name' => 'armfus', 'milestone_label' => 'Big power'])
            ->assertSessionHas('toggle.message', Milestones::MESSAGES['renamed']);
        $this->assertSame('Big power', Milestones::chosen(self::GAME)[0]['label']);

        $this->as(self::OWNER)->post('/games/BA/edit/milestones/remove', ['unit_name' => 'armfus'])
            ->assertSessionHas('toggle.message', Milestones::MESSAGES['removed']);
        $this->assertSame([], Milestones::chosen(self::GAME));
    }

    public function test_a_moderator_may_change_milestones(): void
    {
        $this->fakeSupabaseRemainder(['https://sb.test/rest/v1/rpc/is_moderator' => Http::response('true')]);

        $this->as(self::MODERATOR)->post('/games/BA/edit/milestones/add', ['unit_name' => 'armfus', 'milestone_label' => 'Fusion'])
            ->assertSessionHas('toggle.message', Milestones::MESSAGES['added']);
        $this->assertCount(1, Milestones::chosen(self::GAME));
    }

    public function test_a_stranger_or_a_signed_out_visitor_changes_nothing(): void
    {
        $this->fakeSupabaseRemainder();
        DB::table('game_milestone_unit')->insert(['game_id' => self::GAME, 'unit_name' => 'armfus', 'label' => 'Fusion', 'created_at' => now(), 'updated_at' => now()]);

        $this->as(self::STRANGER)->post('/games/BA/edit/milestones/add', ['unit_name' => 'armlab', 'milestone_label' => 'Lab'])
            ->assertSessionHas('toggle.message', Milestones::MESSAGES['notAllowed']);
        $this->as(self::STRANGER)->post('/games/BA/edit/milestones/rename', ['unit_name' => 'armfus', 'milestone_label' => 'Mine'])
            ->assertSessionHas('toggle.message', Milestones::MESSAGES['notAllowed']);
        $this->as(self::STRANGER)->post('/games/BA/edit/milestones/remove', ['unit_name' => 'armfus'])
            ->assertSessionHas('toggle.message', Milestones::MESSAGES['notAllowed']);
        $this->flushSession()->post('/games/BA/edit/milestones/remove', ['unit_name' => 'armfus'])
            ->assertSessionHas('toggle.message', Milestones::MESSAGES['signedOut']);

        $this->assertSame([['unit_name' => 'armfus', 'label' => 'Fusion']], Milestones::chosen(self::GAME));
        $this->as(self::STRANGER)->get('/games/BA/edit')->assertNotFound();
    }

    public function test_a_bad_label_an_unknown_unit_or_a_second_pick_of_one_unit_is_refused(): void
    {
        $this->fakeSupabaseRemainder();

        $this->as(self::OWNER)->post('/games/BA/edit/milestones/add', ['unit_name' => 'armfus', 'milestone_label' => '   '])
            ->assertSessionHas('toggle.message', Milestones::MESSAGES['noLabel']);
        $this->as(self::OWNER)->post('/games/BA/edit/milestones/add', ['unit_name' => 'armfus', 'milestone_label' => str_repeat('x', Milestones::LABEL_MAX + 1)])
            ->assertSessionHas('toggle.message', Milestones::MESSAGES['noLabel']);
        $this->as(self::OWNER)->post('/games/BA/edit/milestones/add', ['unit_name' => 'secret', 'milestone_label' => 'Not ours'])
            ->assertSessionHas('toggle.message', Milestones::MESSAGES['unknownUnit']);
        $this->as(self::OWNER)->post('/games/BA/edit/milestones/add', ['unit_name' => 'armold', 'milestone_label' => 'Retired'])
            ->assertSessionHas('toggle.message', Milestones::MESSAGES['unknownUnit']);
        $this->as(self::OWNER)->post('/games/BA/edit/milestones/add', ['unit_name' => '', 'milestone_label' => 'Nothing'])
            ->assertSessionHas('toggle.message', Milestones::MESSAGES['notSent']);
        $this->as(self::OWNER)->post('/games/BA/edit/milestones/rename', ['unit_name' => 'armfus', 'milestone_label' => 'Fusion'])
            ->assertSessionHas('toggle.message', Milestones::MESSAGES['missing']);

        $this->as(self::OWNER)->post('/games/BA/edit/milestones/add', ['unit_name' => 'armfus', 'milestone_label' => 'Fusion']);
        $this->as(self::OWNER)->post('/games/BA/edit/milestones/add', ['unit_name' => 'armfus', 'milestone_label' => 'Again'])
            ->assertSessionHas('toggle.message', Milestones::MESSAGES['already']);

        $this->assertSame([['unit_name' => 'armfus', 'label' => 'Fusion']], Milestones::chosen(self::GAME));
    }

    public function test_a_refused_milestone_keeps_its_label_and_leaves_the_details_links_alone(): void
    {
        $this->fakeSupabaseRemainder();
        Http::fake(['https://sb.test/*' => Http::response([])]);

        $this->as(self::OWNER)->post('/games/BA/edit/milestones/add', ['unit_name' => 'secret', 'milestone_label' => 'Kept label']);

        $this->as(self::OWNER)->get('/games/BA/edit')->assertOk()
            ->assertSee('name="milestone_label" value="Kept label"', false)
            ->assertDontSee('placeholder="Forum" value="Kept label"', false);
    }
}
