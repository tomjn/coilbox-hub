<?php

namespace Tests\Feature\Moderation;

use App\Domain\Moderation\MapModeration;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\SeedsModerationRows;

/**
 * The map moderation pages and their writes. The feature cases are ported
 * from `app/moderation/maps/actions.test.ts`.
 */
class MapsTest extends ModerationTestCase
{
    use SeedsModerationRows;

    private const MAP_ID = '0f8fad5b-0007-4000-8000-000000000042';

    protected function setUp(): void
    {
        parent::setUp();
        $this->grantCapability();
    }

    private function feature(array $form): TestResponse
    {
        return $this->signedIn()->from('/moderation/maps/comet')->post('/moderation/maps/feature', $form + ['_form' => 'f1']);
    }

    private function conflict(string $mapId, string $hash, ?string $by, string $at): void
    {
        DB::table('map_source_conflict')->insert(['map_id' => $mapId, 'source_archive' => 'comet.sd7', 'held_source_hash' => str_repeat('a', 64),
            'reported_source_hash' => $hash, 'reported_by' => $by, 'at' => $at]);
    }

    public function test_a_moderator_featuring_a_map_is_told_so_and_the_write_records_who(): void
    {
        $this->moderationMap(self::MAP_ID, 'Comet Catcher 1.8', 'comet');

        $this->feature(['id' => self::MAP_ID, 'slug' => 'comet', 'featured' => 'true'])
            ->assertRedirect('/moderation/maps/comet')
            ->assertSessionHas('toggle', ['form' => 'f1', 'ok' => true, 'message' => MapModeration::FEATURED_MESSAGES['featured']]);

        $row = DB::table('map')->find(self::MAP_ID);
        $this->assertSame(self::MODERATOR, $row->featured_by);
        $this->assertNotNull($row->featured_at);
    }

    public function test_unfeaturing_clears_both_columns_and_says_the_other_thing(): void
    {
        $this->moderationMap(self::MAP_ID, 'Comet Catcher 1.8', 'comet', ['featured_at' => '2026-10-01 00:00:00.000000', 'featured_by' => self::MODERATOR]);

        $this->feature(['id' => self::MAP_ID, 'slug' => 'comet', 'featured' => 'false'])
            ->assertSessionHas('toggle.message', MapModeration::FEATURED_MESSAGES['unfeatured']);

        $row = DB::table('map')->find(self::MAP_ID);
        $this->assertSame([null, null], [$row->featured_at, $row->featured_by]);
    }

    public function test_a_session_without_can_moderate_is_refused_before_any_write(): void
    {
        DB::table('user_capability')->delete();
        $this->moderationMap(self::MAP_ID, 'Comet Catcher 1.8', 'comet');

        $this->feature(['id' => self::MAP_ID, 'featured' => 'true'])
            ->assertSessionHas('toggle.message', MapModeration::FEATURED_MESSAGES['notAllowed']);
        $this->assertNull(DB::table('map')->find(self::MAP_ID)->featured_at);
    }

    public function test_a_signed_out_visitor_is_asked_to_sign_in(): void
    {
        $this->post('/moderation/maps/feature', ['id' => self::MAP_ID, 'featured' => 'true'])
            ->assertSessionHas('toggle.message', MapModeration::FEATURED_MESSAGES['signedOut']);
    }

    public function test_an_id_that_is_not_a_uuid_changes_nothing(): void
    {
        $this->moderationMap(self::MAP_ID, 'Comet Catcher 1.8', 'comet');

        $this->feature(['id' => 'not-a-uuid', 'featured' => 'true'])
            ->assertSessionHas('toggle.message', MapModeration::FEATURED_MESSAGES['notSent']);
        $this->assertNull(DB::table('map')->find(self::MAP_ID)->featured_at);
    }

    public function test_a_map_that_no_longer_exists_is_reported_as_not_found(): void
    {
        $this->feature(['id' => self::MAP_ID, 'featured' => 'true'])
            ->assertSessionHas('toggle.message', MapModeration::FEATURED_MESSAGES['notFound']);
    }

    public function test_clearing_a_map_forgets_it_and_its_reports(): void
    {
        $this->moderationMap(self::MAP_ID, 'Comet Catcher', 'comet');
        $this->conflict(self::MAP_ID, str_repeat('b', 64), null, '2026-08-19 12:00:00.000000');

        $this->signedIn()->post('/moderation/maps/clear', ['map' => self::MAP_ID, 'name' => 'Comet Catcher'])->assertRedirect('/moderation/maps')
            ->assertSessionHas('mapsState', ['ok' => true, 'message' => 'Forgot what the hub held about Comet Catcher. It comes back when a client reports it again.']);

        $this->assertSame([0, 0], [DB::table('map')->count(), DB::table('map_source_conflict')->count()]);
    }

    public function test_a_clear_the_database_refused_says_the_facts_are_still_held(): void
    {
        $this->moderationMap(self::MAP_ID, 'Comet Catcher', 'comet');

        $this->signedIn()->post('/moderation/maps/clear', ['map' => self::MAP_ID, 'name' => 'Comet Catcher'])
            ->assertSessionHas('mapsState', fn (array $state) => $state['ok'] === false && str_contains($state['message'], 'still holds'));
        $this->assertSame(1, DB::table('map')->count());
    }

    public function test_tags_that_matched_no_map_are_not_reported_as_saved(): void
    {
        $this->signedIn()->post('/moderation/maps/tags', ['map' => self::MAP_ID, 'slug' => 'comet', 'tags' => 'big'])
            ->assertSessionHas('tagsState', ['ok' => false, 'message' => 'The tags were not saved. The map may have left the catalog, or the hub could not save them.']);
    }

    public function test_a_forget_or_tags_form_that_could_not_be_sent_says_so(): void
    {
        $this->moderationMap(self::MAP_ID, 'Comet Catcher', 'comet');
        $this->conflict(self::MAP_ID, str_repeat('b', 64), null, '2026-08-19 12:00:00.000000');

        $this->signedIn()->post('/moderation/maps/clear', ['map' => 'not-a-uuid'])
            ->assertSessionHas('mapsState', ['ok' => false, 'message' => 'The map was not forgotten. Reload the page and try again.']);
        $this->signedIn()->post('/moderation/maps/tags', ['map' => 'not-a-uuid', 'slug' => 'comet', 'tags' => 'big'])
            ->assertSessionHas('tagsState', ['ok' => false, 'message' => 'The tags were not saved. Reload the page and try again.']);
        $this->assertSame([1, '[]'], [DB::table('map')->count(), DB::table('map')->value('curated_tags')]);
    }

    public function test_saving_tags_writes_the_parsed_field(): void
    {
        $this->moderationMap(self::MAP_ID, 'Comet Catcher', 'comet');

        $this->signedIn()->post('/moderation/maps/tags', ['map' => self::MAP_ID, 'slug' => 'comet', 'tags' => 'Asymmetric, 1v1 , 1v1'])
            ->assertRedirect('/moderation/maps/comet')
            ->assertSessionHas('tagsState', ['ok' => true, 'message' => 'Saved: asymmetric, 1v1.']);

        $this->assertSame(['asymmetric', '1v1'], json_decode((string) DB::table('map')->find(self::MAP_ID)->curated_tags, true));
    }

    public function test_the_conflict_queue_lists_the_most_reported_map_first_and_finds_by_name(): void
    {
        $this->moderationMap('one', 'Comet Catcher 1.8', 'comet');
        $this->moderationMap('two', 'Tangerine 1.1', 'tangerine');
        $this->moderationMap(self::MAP_ID, 'Isis 1.3', 'isis', ['display_name' => 'Isis', 'featured_at' => '2026-10-01 00:00:00.000000']);
        $this->conflict('two', str_repeat('b', 64), null, '2026-08-19 12:00:00.000000');
        $this->conflict('one', str_repeat('b', 64), self::MODERATOR, '2026-08-19 11:00:00.000000');
        $this->conflict('one', str_repeat('c', 64), self::MODERATOR, '2026-08-19 10:00:00.000000');

        $html = $this->signedIn()->get('/moderation/maps?q=comet')->assertOk()->getContent();

        $this->assertLessThan(strpos($html, 'Tangerine 1.1'), strpos($html, '2 reports.'));
        $this->assertStringContainsString('by an account that has closed', $html);
        $this->assertStringContainsString('href="/moderation/trail?account='.self::MODERATOR.'"', $html);
        $this->assertStringContainsString('held aaaaaaaaaaaa', $html);
        $this->assertStringContainsString('>Isis</a>', $html);
        $this->assertMatchesRegularExpression('#href="/moderation/maps"\s+aria-current="page"#', $html);
    }

    public function test_a_search_finds_maps_by_part_of_their_name(): void
    {
        $this->moderationMap('four', 'Cometary 3', 'cometary');

        $this->signedIn()->get('/moderation/maps?q=comet')->assertOk()->assertSee('Cometary 3');
    }

    public function test_one_map_shows_its_curated_tags_for_editing_and_its_derived_tags_read_only(): void
    {
        $this->moderationMap(self::MAP_ID, 'Comet Catcher 1.8', 'comet', [
            'curated_tags' => '["1v1"]', 'featured_at' => '2026-10-01 00:00:00.000000', 'width_elmos' => 12000, 'water_coverage' => 0.5,
        ]);

        $html = $this->signedIn()->get('/moderation/maps/comet')->assertOk()->getContent();

        $this->assertStringContainsString('value="1v1"', $html);
        $this->assertStringContainsString('Worked out from the measurements, and not editable: large, water map.', $html);
        $this->assertStringContainsString('Featured, so the catalog lists this above the rest.', $html);
        $this->assertStringContainsString('>Unfeature</button>', $html);
        $this->assertStringContainsString('href="/moderation/maps"', $html);
    }

    public function test_a_map_that_does_not_exist_is_a_404(): void
    {
        $this->signedIn()->get('/moderation/maps/nope')->assertNotFound();
    }
}
