<?php

namespace Tests\Unit\Assets;

use App\Data\Data;
use App\Domain\Assets\AssetResolver;
use App\Domain\Assets\Cdn;
use App\Domain\Assets\Have;
use App\Support\Site;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Ported from `lib/assets/resolve.test.ts`. */
class AssetResolverTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> every query run since the last reset */
    private array $queries = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.asset_cdn_base' => null,
            'app.url' => 'https://hub.test',
        ]);
        DB::listen(function ($query) {
            $this->queries[] = $query->sql;
        });
    }

    private function buildpic(): array
    {
        return AssetResolver::unit('bar', 'armsolar');
    }

    private function render(string $angle = '270'): array
    {
        return AssetResolver::unit('bar', 'armsolar', 'render:'.$angle);
    }

    private function minimap(): array
    {
        return AssetResolver::map('Comet Catcher Remake 1.8');
    }

    private function unitRow(array $over = []): array
    {
        return [...[
            'game' => 'bar', 'unit_name' => 'armsolar', 'map_name' => null, 'variant' => 'buildpic',
            'tier' => 'static', 'path' => 'units/bar/buildpic/abc.webp', 'width' => 256, 'height' => 256,
            'moderation' => 'approved', 'world_height_min' => null, 'world_height_max' => null, 'bytes_missing_at' => null,
        ], ...$over];
    }

    private function mapRow(array $over = []): array
    {
        return [...[
            'game' => null, 'unit_name' => null, 'map_name' => 'Comet Catcher Remake 1.8', 'variant' => 'minimap',
            'tier' => 'bucket', 'path' => 'maps/minimap/def.webp', 'width' => 512, 'height' => 512,
            'moderation' => 'approved', 'world_height_min' => null, 'world_height_max' => null, 'bytes_missing_at' => null,
        ], ...$over];
    }

    /** Writes the rows to the `asset` table, then forgets the queries that took. @param list<array<string, mixed>> $rows */
    private function seedRows(array $rows): void
    {
        foreach (array_chunk($rows, 50) as $chunk) {
            DB::table('asset')->insert(array_map(fn (array $row) => [...[
                'id' => (string) Str::uuid(), 'source_hash' => 'raw', 'hash' => 'h', 'encode_profile' => 'webp-lossless-256',
                'origin' => 'extracted', 'mime' => 'image/webp', 'bytes' => 100, 'map_width' => null, 'map_height' => null,
                'source_archive' => 'a.sdz', 'seen_at' => '2026-09-01 10:00:00.000000', 'promoted_at' => null, 'uploaded_by' => null,
                'approval_source' => $row['moderation'] === 'approved' ? 'seed' : null,
                'created_at' => '2026-09-01 10:00:00.000000', 'updated_at' => '2026-09-01 10:00:00.000000',
                'rejection_kind' => null, 'blob_path' => null, 'blob_path_tier' => null, 'faction_key' => null,
            ], ...$row], $chunk));
        }
        $this->queries = [];
    }

    private function held(array ...$pairs): array
    {
        $held = [];
        foreach ($pairs as [$identity, $row]) {
            $held[Have::identityKey($identity)] = [...['world_height_min' => null, 'world_height_max' => null], ...$row];
        }

        return $held;
    }

    private function row(string $tier, string $path, string $moderation = 'approved', int $w = 256, int $h = 256): array
    {
        return ['tier' => $tier, 'path' => $path, 'width' => $w, 'height' => $h, 'moderation' => $moderation];
    }

    public function test_tier_urls(): void
    {
        $this->assertSame(Cdn::DEFAULT_BASE.'units/bar/buildpic/abc.webp', AssetResolver::assetTierUrl('static', 'units/bar/buildpic/abc.webp'));
        $this->assertSame(Site::url().'/assets/staged/units/bar/buildpic/abc.webp', AssetResolver::assetTierUrl('bucket', 'units/bar/buildpic/abc.webp'));
        $this->assertSame('https://hub.test/assets/staged/units/bar/buildpic/abc.webp', AssetResolver::assetTierUrl('bucket', '/units/bar/buildpic/abc.webp'));
        $this->assertSame(['static', 'bucket', 'placeholder'], AssetResolver::SOURCES);
    }

    public function test_an_approved_bucket_row_is_served_through_the_route(): void
    {
        $held = $this->held([$this->buildpic(), $this->row('bucket', 'units/bar/buildpic/abc.webp')]);

        $this->assertSame([
            'from' => 'bucket',
            'url' => 'https://hub.test/assets/staged/units/bar/buildpic/abc.webp',
            'served' => $this->buildpic(),
            'substituted' => false,
            'width' => 256,
            'height' => 256,
        ], AssetResolver::resolveAsset($this->buildpic(), $held));
    }

    public function test_a_pending_or_rejected_row_draws_the_placeholder_and_never_names_its_path(): void
    {
        foreach (['pending', 'rejected'] as $moderation) {
            foreach (['bucket', 'static'] as $tier) {
                $held = $this->held([$this->buildpic(), $this->row($tier, 'units/bar/buildpic/abc.webp', $moderation)]);
                $resolved = AssetResolver::resolveAsset($this->buildpic(), $held, ['width' => 4, 'height' => 4]);
                $this->assertSame('placeholder', $resolved['from']);
                $this->assertStringNotContainsString('abc.webp', json_encode($resolved));
                $this->assertNull(AssetResolver::servable($held, $this->buildpic()));
                // Nor does a pending buildpic stand in for a render.
                $this->assertSame('placeholder', AssetResolver::resolveAsset($this->render(), $held)['from']);
            }
        }
    }

    public function test_no_row_draws_a_placeholder(): void
    {
        $this->assertSame(
            ['from' => 'placeholder', 'name' => 'armsolar', 'keyedOn' => 'unit', 'footprint' => ['width' => 4, 'height' => 4], 'pending' => false],
            AssetResolver::resolveAsset($this->buildpic(), [], ['width' => 4, 'height' => 4]),
        );
        $this->assertSame(
            ['from' => 'placeholder', 'name' => 'Comet Catcher Remake 1.8', 'keyedOn' => 'map', 'footprint' => null, 'pending' => false],
            AssetResolver::resolveAsset($this->minimap(), []),
        );
    }

    public function test_somebody_elses_picture_is_not_this_identitys(): void
    {
        $held = $this->held([AssetResolver::unit('xta', 'armsolar'), $this->row('static', 'units/xta/buildpic/abc.webp')]);
        $this->assertSame('placeholder', AssetResolver::resolveAsset($this->buildpic(), $held)['from']);
    }

    public function test_the_rows_tier_says_where_the_bytes_are(): void
    {
        $held = $this->held([$this->buildpic(), $this->row('static', 'units/bar/buildpic/abc.webp')]);
        $this->assertSame([
            'from' => 'static',
            'url' => Cdn::DEFAULT_BASE.'units/bar/buildpic/abc.webp',
            'served' => $this->buildpic(),
            'substituted' => false,
            'width' => 256,
            'height' => 256,
        ], AssetResolver::resolveAsset($this->buildpic(), $held));
    }

    public function test_a_missing_render_is_served_the_buildpic_and_says_so(): void
    {
        $held = $this->held([$this->buildpic(), $this->row('static', 'units/bar/buildpic/abc.webp')]);
        $resolved = AssetResolver::resolveAsset($this->render(), $held);
        $this->assertSame('static', $resolved['from']);
        $this->assertSame($this->buildpic(), $resolved['served']);
        $this->assertTrue($resolved['substituted']);
    }

    public function test_a_render_the_hub_has_is_not_a_substitution(): void
    {
        $held = $this->held([$this->render(), $this->row('static', 'units/bar/render/270/ghi.webp', 'approved', 256, 192)]);
        $resolved = AssetResolver::resolveAsset($this->render(), $held);
        $this->assertSame($this->render(), $resolved['served']);
        $this->assertFalse($resolved['substituted']);
        $this->assertSame(192, $resolved['height']);
    }

    public function test_nothing_stands_in_for_a_maps_variants_or_a_buildpic_itself(): void
    {
        $this->assertNull(AssetResolver::buildpicSubstitute($this->minimap()));
        $this->assertNull(AssetResolver::buildpicSubstitute(AssetResolver::map('x', 'overlay:metal')));
        $this->assertNull(AssetResolver::buildpicSubstitute($this->buildpic()));
        $this->assertSame($this->buildpic(), AssetResolver::buildpicSubstitute($this->render()));
        $this->assertSame($this->buildpic(), AssetResolver::buildpicSubstitute($this->render('0')));
    }

    public function test_a_missing_buildpic_is_served_a_render_angled_first(): void
    {
        $held = $this->held([$this->render('side'), $this->row('static', 'units/bar/render/side.webp', 'approved', 512, 341)]);
        $resolved = AssetResolver::resolveAsset($this->buildpic(), $held);
        $this->assertSame($this->render('side'), $resolved['served']);
        $this->assertTrue($resolved['substituted']);

        $held = $this->held(
            [$this->render('top'), $this->row('static', 'units/bar/render/top.webp')],
            [$this->render('side'), $this->row('static', 'units/bar/render/side.webp')],
            [$this->render('angled'), $this->row('static', 'units/bar/render/angled.webp')],
        );
        $this->assertSame($this->render('angled'), AssetResolver::resolveAsset($this->buildpic(), $held)['served']);

        $held = $this->held(
            [$this->buildpic(), $this->row('static', 'units/bar/buildpic/abc.webp')],
            [$this->render('angled'), $this->row('static', 'units/bar/render/angled.webp')],
        );
        $this->assertSame($this->buildpic(), AssetResolver::resolveAsset($this->buildpic(), $held)['served']);
    }

    public function test_ladder_identities(): void
    {
        $all = [$this->buildpic(), $this->render('angled'), $this->render('front'), $this->render('side'), $this->render('top')];
        $this->assertSame($all, AssetResolver::ladderIdentities([$this->buildpic()]));
        $this->assertSame([$this->render(), $this->buildpic()], AssetResolver::ladderIdentities([$this->render()]));
        $this->assertSame(
            [$this->render(), ...$all, $this->render('90')],
            AssetResolver::ladderIdentities([$this->render(), $this->buildpic(), $this->render('90')]),
        );
        $this->assertSame([$this->minimap()], AssetResolver::ladderIdentities([$this->minimap()]));
        $this->assertSame(
            array_fill(0, 4, $this->buildpic()),
            array_merge(...array_map(AssetResolver::substituteIdentities(...), AssetResolver::substituteIdentities($this->buildpic()))),
        );
    }

    public function test_the_query_asks_for_approved_rows_and_keys_the_answer_by_identity(): void
    {
        $this->seedRows([$this->unitRow(), $this->mapRow(), $this->unitRow(['unit_name' => 'armwin', 'path' => 'units/bar/buildpic/other.webp'])]);
        $held = AssetResolver::fetchHeldAssets(Data::anon(), [$this->buildpic(), $this->minimap()]);

        // Only the pictures asked for come back.
        $this->assertCount(2, $held);
        $this->assertSame([
            'tier' => 'static', 'path' => 'units/bar/buildpic/abc.webp', 'width' => 256, 'height' => 256,
            'moderation' => 'approved', 'world_height_min' => null, 'world_height_max' => null,
        ], $held[Have::identityKey($this->buildpic())]);
        $this->assertSame('bucket', $held[Have::identityKey($this->minimap())]['tier']);
    }

    public function test_a_queued_picture_of_another_identity_is_not_reported(): void
    {
        $this->seedRows([$this->unitRow(['unit_name' => 'armwin', 'moderation' => 'pending'])]);
        $this->assertSame([], AssetResolver::fetchHeldAssets(Data::anon(), [$this->buildpic()]));
    }

    public function test_a_row_whose_bytes_are_lost_is_never_served(): void
    {
        $lost = '2026-09-14 12:00:00.000000';
        $this->seedRows([
            $this->unitRow(['variant' => 'render:270', 'tier' => 'bucket', 'path' => 'units/bar/render/270/r.webp', 'bytes_missing_at' => $lost]),
            $this->unitRow(),
            $this->mapRow(['bytes_missing_at' => $lost]),
        ]);
        $held = AssetResolver::fetchHeldAssets(Data::anon(), [$this->render(), $this->minimap()]);

        $render = AssetResolver::resolveAsset($this->render(), $held);
        $this->assertSame('static', $render['from']);
        $this->assertSame($this->buildpic(), $render['served']);
        $this->assertSame('placeholder', AssetResolver::resolveAsset($this->minimap(), $held)['from']);
    }

    public function test_a_height_overlay_carries_its_world_range_and_a_minimap_does_not(): void
    {
        $overlay = AssetResolver::map('Comet Catcher Remake 1.8', 'overlay:height');
        $this->seedRows([
            $this->mapRow(['variant' => 'overlay:height', 'path' => 'maps/overlay/height/def.webp', 'world_height_min' => -120.5, 'world_height_max' => 890]),
            $this->mapRow(),
        ]);
        $held = AssetResolver::fetchHeldAssets(Data::anon(), [$overlay, $this->minimap()]);

        $this->assertSame(-120.5, AssetResolver::servable($held, $overlay)['world_height_min']);
        $this->assertSame(890, AssetResolver::servable($held, $overlay)['world_height_max']);
        $this->assertNull(AssetResolver::servable($held, $this->minimap())['world_height_min']);
    }

    public function test_a_pending_row_comes_back_as_pending_and_nothing_else(): void
    {
        $this->seedRows([$this->unitRow(['moderation' => 'pending'])]);
        $held = AssetResolver::fetchHeldAssets(Data::anon(), [$this->buildpic()]);
        $this->assertSame([Have::identityKey($this->buildpic()) => ['moderation' => 'pending']], $held);

        $resolved = AssetResolver::resolveAsset($this->buildpic(), $held);
        $this->assertSame('placeholder', $resolved['from']);
        $this->assertTrue($resolved['pending']);
        $this->assertStringNotContainsString('abc.webp', json_encode($resolved));
        // A queued buildpic would stand in for a render, so the render waits on it too.
        $this->assertTrue(AssetResolver::resolveAsset($this->render(), $held)['pending']);
        $this->assertFalse(AssetResolver::resolveAsset($this->minimap(), $held)['pending']);
    }

    public function test_a_games_pending_unit_pictures_are_marked(): void
    {
        $this->seedRows([$this->unitRow(), $this->unitRow(['variant' => 'render:angled', 'moderation' => 'pending'])]);
        $held = AssetResolver::fetchGameUnitPictures(Data::anon(), 'bar');

        $this->assertSame('approved', $held[Have::identityKey($this->buildpic())]['moderation']);
        $this->assertSame(['moderation' => 'pending'], $held[Have::identityKey($this->render('angled'))]);
    }

    public function test_asking_for_nothing_costs_no_query(): void
    {
        $this->assertSame([], AssetResolver::fetchHeldAssets(Data::anon(), []));
        $this->assertSame([], $this->queries);
    }

    public function test_a_big_batch_is_all_found(): void
    {
        $identities = array_map(fn ($i) => AssetResolver::map('Map '.$i), range(0, 119));
        $this->seedRows(array_map(fn ($i) => $this->mapRow(['map_name' => 'Map '.$i, 'path' => 'maps/'.$i.'.webp']), range(0, 119)));

        $this->assertCount(120, AssetResolver::fetchHeldAssets(Data::anon(), $identities));
    }

    public function test_the_unit_read_answers_as_the_general_read_in_two_queries(): void
    {
        $this->seedRows([
            $this->unitRow(),
            $this->unitRow(['variant' => 'render:angled', 'path' => 'units/bar/render/angled.webp']),
            $this->unitRow(['game' => 'zk', 'unit_name' => 'armwin', 'path' => 'units/zk/buildpic/w.webp']),
            // A pairing nobody asked for, bar's armwin, is left out.
            $this->unitRow(['unit_name' => 'armwin', 'path' => 'units/bar/buildpic/w.webp']),
            $this->unitRow(['game' => 'zk', 'unit_name' => 'armsolar', 'moderation' => 'pending']),
            $this->unitRow(['game' => 'zk', 'unit_name' => 'corcom', 'bytes_missing_at' => '2026-09-14 12:00:00.000000']),
        ]);
        $identities = [$this->buildpic(), AssetResolver::unit('zk', 'armwin'), AssetResolver::unit('zk', 'armsolar'), AssetResolver::unit('zk', 'corcom')];
        $general = AssetResolver::fetchHeldAssets(Data::anon(), $identities);
        $this->queries = [];

        $held = AssetResolver::fetchHeldUnitAssets($identities);

        $this->assertCount(2, $this->queries);
        ksort($general);
        ksort($held);
        $this->assertSame($general, $held);
        $this->assertArrayNotHasKey(Have::identityKey(AssetResolver::unit('bar', 'armwin')), $held);
        $this->assertSame([], AssetResolver::fetchHeldUnitAssets([]));
    }

    public function test_a_query_that_errors_draws_placeholders(): void
    {
        $this->seedRows([$this->unitRow()]);
        $held = $this->withBrokenDatabase(fn () => AssetResolver::fetchHeldAssets(Data::anon(), [$this->buildpic()]));
        $this->assertSame([], $held);
        $resolved = AssetResolver::resolveAsset($this->buildpic(), $held, ['width' => 4, 'height' => 4]);
        $this->assertSame('placeholder', $resolved['from']);
        $this->assertSame('armsolar', $resolved['name']);
    }
}
