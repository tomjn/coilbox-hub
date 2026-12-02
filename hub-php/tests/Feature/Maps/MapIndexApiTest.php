<?php

namespace Tests\Feature\Maps;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Moderation\ModerationTestCase;

/** `GET /api/v1/maps`, the public catalogue listing (#537). */
class MapIndexApiTest extends ModerationTestCase
{
    use RefreshDatabase;

    private const COMET = 'aaaaaaaa-0000-4000-8000-000000000001';

    private const DUNE = 'aaaaaaaa-0000-4000-8000-000000000002';

    private const EDEN = 'aaaaaaaa-0000-4000-8000-000000000003';

    private const OPEN = ['all_maps' => true, 'map_name' => null, 'redistribute_extracted' => 'allowed', 'redistribute_rendered' => 'allowed'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['hub.maps_store' => 'mariadb']);
    }

    /** @param array<string, mixed> $over */
    private function map(string $id, string $name, string $slug, array $over = []): void
    {
        DB::table('map')->insert([
            'id' => $id, 'map_name' => $name, 'slug' => $slug, 'display_name' => null, 'description' => null, 'map_version' => null,
            'archive_filename' => null, 'width_elmos' => 6144, 'height_elmos' => 6144, 'world_height_min' => -10.0,
            'world_height_max' => 300.0, 'min_wind' => null, 'max_wind' => null, 'tidal_strength' => null, 'void_water' => null,
            'void_ground' => null, 'water_coverage' => null, 'appearance' => '{}', 'curated_tags' => '[]', 'source_hash' => 'h',
            'source_archive' => $name, 'catalog_version' => 1, 'facts_digest' => 'd', 'submitted_by' => null,
            'seen_at' => '2026-10-01 10:00:00.000000', 'created_at' => '2026-10-01 10:00:00.000000',
            'updated_at' => '2026-10-01 10:00:00.000000', 'featured_at' => null, 'featured_by' => null, 'owner_user_id' => null, ...$over,
        ]);
    }

    private function catalogue(): void
    {
        $this->supabase([
            'GET /rest/v1/asset_licence' => self::reply([self::OPEN]),
            'GET /rest/v1/author_alias' => self::reply([]),
            'GET /rest/v1/asset' => self::reply([]),
        ]);
        $this->map(self::COMET, 'Comet 1.0', 'comet', [
            'display_name' => 'Comet', 'map_version' => '1.0', 'archive_filename' => 'comet_1.0.sd7', 'water_coverage' => 0.5,
            'description' => 'Rocky islands in a frozen sea', 'created_at' => '2026-10-02 10:00:00.000000',
        ]);
        $this->map(self::DUNE, 'Dune 1.0', 'dune', [
            'width_elmos' => 20000, 'featured_at' => '2026-11-01 10:00:00.000000', 'created_at' => '2026-10-03 10:00:00.000000',
        ]);
        $this->map(self::EDEN, 'Eden 1.0', 'eden', ['created_at' => '2026-10-01 10:00:00.000000']);
        DB::table('map_author')->insert([
            ['map_id' => self::COMET, 'credit_index' => 0, 'raw' => '[teh]Beherith', 'key' => 'beherith'],
            ['map_id' => self::COMET, 'credit_index' => 1, 'raw' => 'IceXuick', 'key' => 'icexuick'],
            ['map_id' => self::DUNE, 'credit_index' => 0, 'raw' => 'IceXuick', 'key' => 'icexuick'],
        ]);
        foreach ([self::COMET => 2, self::DUNE => 8] as $id => $count) {
            for ($i = 0; $i < $count; $i++) {
                DB::table('map_point')->insert(['map_id' => $id, 'kind' => 'start', 'ordinal' => $i, 'x' => 1.0, 'z' => 1.0]);
            }
        }
    }

    /** @return list<string> */
    private function names(string $query = ''): array
    {
        return array_column($this->get('/api/v1/maps'.$query)->assertOk()->json('maps'), 'map_name');
    }

    public function test_it_lists_every_map_with_the_items_envelope_and_needs_no_token(): void
    {
        $this->catalogue();

        $response = $this->get('/api/v1/maps')->assertOk();

        $response->assertJsonPath('format', 'coilbox-hub-maps-list')
            ->assertJsonPath('version', 1)
            ->assertJsonPath('page', 1)
            ->assertJsonPath('page_size', 24)
            ->assertJsonPath('total', 3);
        $this->assertSame(['Comet 1.0', 'Dune 1.0', 'Eden 1.0'], array_column($response->json('maps'), 'map_name'));
        $comet = $response->json('maps.0');
        $this->assertSame([
            'map_name', 'slug', 'display_name', 'width_elmos', 'height_elmos', 'start_positions', 'water_coverage', 'tags',
            'author_names', 'featured_at', 'map_version', 'archive_filename', 'picture',
        ], array_keys($comet));
        $this->assertSame('comet_1.0.sd7', $comet['archive_filename']);
        $this->assertSame('1.0', $comet['map_version']);
        $this->assertEquals(0.5, $comet['water_coverage']);
        $this->assertSame(2, $comet['start_positions']);
        $this->assertSame(['[teh]Beherith', 'IceXuick'], $comet['author_names']);
        $this->assertNull($comet['picture']);
        $this->assertNull($response->json('maps.2.archive_filename'));
    }

    public function test_a_held_minimap_is_the_picture_the_pictures_route_would_give(): void
    {
        $this->supabase([
            'GET /rest/v1/asset_licence' => self::reply([self::OPEN]),
            'GET /rest/v1/asset' => self::reply([[
                'game' => null, 'unit_name' => null, 'map_name' => 'Comet 1.0', 'variant' => 'minimap', 'tier' => 'static',
                'path' => 'maps/comet.webp', 'width' => 256, 'height' => 256, 'moderation' => 'approved',
                'world_height_min' => null, 'world_height_max' => null, 'bytes_missing_at' => null,
            ]]),
        ]);
        $this->map(self::COMET, 'Comet 1.0', 'comet');
        $this->map(self::DUNE, 'Dune 1.0', 'dune');

        $maps = $this->get('/api/v1/maps')->assertOk()->json('maps');

        $this->assertSame(['tier', 'path', 'url', 'width', 'height', 'served_variant', 'substituted'], array_keys($maps[0]['picture']));
        $this->assertSame(['static', 'maps/comet.webp', 256, false], [$maps[0]['picture']['tier'], $maps[0]['picture']['path'], $maps[0]['picture']['width'], $maps[0]['picture']['substituted']]);
        $this->assertNull($maps[1]['picture']);
    }

    public function test_it_filters_by_search_tag_and_author(): void
    {
        $this->catalogue();

        $this->assertSame(['Comet 1.0'], $this->names('?q=island'));
        $this->assertSame(['Comet 1.0'], $this->names('?tag=water+map'));
        $this->assertSame(['Dune 1.0'], $this->names('?tag=large'));
        $this->assertSame(['Comet 1.0', 'Dune 1.0'], $this->names('?author=IceXuick'));
        $this->assertSame(['Comet 1.0'], $this->names('?author=IceXuick&author=%5BBAR%5D+Beherith'));
        $this->assertSame([], $this->names('?author=Nobody'));
        $this->assertSame(['Comet 1.0'], $this->names('?tag=water+map&tag=small'));
        $this->assertSame([], $this->names('?tag=water+map&tag=large'));
    }

    public function test_it_sorts_by_name_newest_or_featured(): void
    {
        $this->catalogue();

        $this->assertSame(['Comet 1.0', 'Dune 1.0', 'Eden 1.0'], $this->names('?sort=name'));
        $this->assertSame(['Dune 1.0', 'Comet 1.0', 'Eden 1.0'], $this->names('?sort=newest'));
        $this->assertSame(['Dune 1.0', 'Comet 1.0', 'Eden 1.0'], $this->names('?sort=featured'));
    }

    public function test_it_leaves_out_a_map_taken_down_for_licence_reasons(): void
    {
        $this->catalogue();
        $this->supabase([
            'GET /rest/v1/asset_licence' => self::reply([
                self::OPEN,
                ['all_maps' => false, 'map_name' => 'Dune 1.0', 'redistribute_extracted' => 'forbidden', 'redistribute_rendered' => 'forbidden'],
            ]),
            'GET /rest/v1/author_alias' => self::reply([]),
            'GET /rest/v1/asset' => self::reply([]),
        ]);

        $response = $this->get('/api/v1/maps')->assertOk();

        $this->assertSame(['Comet 1.0', 'Eden 1.0'], array_column($response->json('maps'), 'map_name'));
        $response->assertJsonPath('total', 2);
    }

    public function test_it_refuses_a_bad_query_and_fails_when_the_licence_rule_cannot_be_read(): void
    {
        $this->catalogue();

        $this->get('/api/v1/maps?colour=red')->assertStatus(400)->assertJsonPath('error', 'Unknown query parameter: colour');
        $this->get('/api/v1/maps?sort=best')->assertStatus(400)->assertJsonPath('error', 'Unknown sort: best');
        $this->get('/api/v1/maps?q=a&q=b')->assertStatus(400);
        $this->get('/api/v1/maps?page=99999999999999999')->assertStatus(400);

        $this->supabase(['GET /rest/v1/asset_licence' => fn () => Http::response(['message' => 'down'], 503)]);
        $this->get('/api/v1/maps')->assertStatus(503)->assertJsonPath('error', 'The map catalogue could not be read just now.');
    }

    public function test_an_author_alias_that_cannot_be_read_is_a_503_not_a_short_list(): void
    {
        $this->catalogue();
        // The maps store is local here, so a missing table is how the alias read fails.
        Schema::drop('author_alias');

        $this->get('/api/v1/maps?author=IceXuick')->assertStatus(503)->assertJsonPath('error', 'The map catalogue could not be read just now.');
    }

    public function test_a_page_past_the_end_is_empty_with_the_total(): void
    {
        $this->catalogue();

        $this->get('/api/v1/maps?page=2')->assertOk()->assertJsonPath('maps', [])->assertJsonPath('total', 3)->assertJsonPath('page', 2);
    }

    public function test_tags_authors_and_pictures_are_read_once_per_page(): void
    {
        $this->catalogue();

        DB::enableQueryLog();
        $this->get('/api/v1/maps')->assertOk();

        $reads = fn (string $table) => count(array_filter(DB::getQueryLog(), fn (array $q) => preg_match('/from [`"]'.$table.'[`"]/', $q['query']) === 1));
        // The view reads credits once for the credit order and once for author names, whatever the number of maps.
        $this->assertSame(2, $reads('map_author'));
        // One lookup for approved pictures and one for pending ones, whatever the number of maps.
        $this->assertSame(2, count(array_filter($this->sent, fn (Request $r) => str_contains($r->url(), '/rest/v1/asset?'))));
    }

    public function test_several_author_filters_read_the_aliases_in_one_query(): void
    {
        $this->catalogue();
        DB::table('author_alias')->insert(['from_key' => 'icexuick', 'to_key' => 'beherith', 'set_at' => '2026-10-01 10:00:00.000000']);

        $reads = function (string $query) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->names($query);

            return count(array_filter(DB::getQueryLog(), fn (array $q) => preg_match('/from [`"]author_alias[`"]/', $q['query']) === 1));
        };

        // The view reads aliases itself, so compare with one author rather than counting from zero.
        $this->assertSame($reads('?author=IceXuick'), $reads('?author=IceXuick&author=Beherith&author=Other'));
    }

    public function test_the_developers_page_documents_the_listing(): void
    {
        $this->supabase();

        $this->get('/developers')->assertOk()
            ->assertSee('GET /api/v1/maps', false)
            ->assertSee('coilbox-hub-maps-list', false)
            ->assertSee('archive_filename', false);
    }

    public function test_submitting_a_map_still_needs_a_token_beside_the_open_listing(): void
    {
        $this->catalogue();

        $this->postJson('/api/v1/maps', [])->assertStatus(401);
        $this->call('OPTIONS', '/api/v1/maps')->assertStatus(204);
    }
}
