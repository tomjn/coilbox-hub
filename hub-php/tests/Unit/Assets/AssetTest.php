<?php

namespace Tests\Unit\Assets;

use App\Data\Tables;
use App\Domain\Assets\Asset;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Ported from `lib/assets/asset.test.ts`. The database's rules write the
 * vocabularies down a second time, in {@see Tables}, and these prove the two
 * copies still agree.
 */
class AssetTest extends TestCase
{
    /** The constraint an asset row breaks, or null. */
    private function assetViolation(array $row): ?string
    {
        return (new ReflectionMethod(Tables::class, 'assetViolation'))->invoke(null, $row);
    }

    private function sorted(array $list): array
    {
        sort($list);

        return $list;
    }

    public function test_the_database_and_the_hub_agree_on_every_list(): void
    {
        $asset = Tables::ONE_OF['asset'];
        $this->assertSame($this->sorted(Asset::TIERS), $this->sorted($asset['tier']));
        $this->assertSame($this->sorted(Asset::MODERATION_STATES), $this->sorted($asset['moderation']));
        $this->assertSame($this->sorted(Asset::origins()), $this->sorted($asset['origin']));
        $this->assertSame($this->sorted(Asset::APPROVAL_SOURCES), $this->sorted($asset['approval_source']));
        $this->assertSame($this->sorted(Asset::REJECTION_KINDS), $this->sorted($asset['rejection_kind']));
        $this->assertSame($this->sorted(Asset::EVENT_ACTIONS), $this->sorted(Tables::ONE_OF['asset_event']['action']));
    }

    public function test_the_database_takes_exactly_the_map_variants_the_hub_knows(): void
    {
        $map = fn (string $variant) => ['map_name' => 'Delta', 'map_width' => 8, 'map_height' => 8, 'variant' => $variant]
            + ($variant === 'overlay:height' ? ['world_height_min' => 0, 'world_height_max' => 1] : []);
        foreach (Asset::mapVariants() as $variant) {
            $this->assertNull($this->assetViolation($map($variant)), $variant);
        }
        $this->assertSame('asset_map_variant_check', $this->assetViolation($map('buildpic')));
    }

    public function test_a_moderator_may_only_choose_between_the_two_real_kinds(): void
    {
        $this->assertSame(['editorial', 'safety'], $this->sorted(Asset::MODERATOR_REJECTION_KINDS));
        $this->assertFalse(Asset::isModeratorRejectionKind('unrecorded'));
    }

    public function test_the_unit_variant_rule_is_the_same_in_both_places(): void
    {
        $unit = fn (string $variant) => ['game' => 'BA', 'unit_name' => 'armcom', 'variant' => $variant];
        $this->assertNull($this->assetViolation($unit(Asset::unitBuildpicVariant())));
        $this->assertNull($this->assetViolation($unit(Asset::unitRenderVariantPrefix().'top')));
        $this->assertSame('asset_unit_variant_check', $this->assetViolation($unit('minimap')));
    }

    public function test_the_vocabulary_names_the_top_render(): void
    {
        $this->assertContains('top', Asset::unitRenderAngles());
        $this->assertSame('render:top', Asset::unitTopRenderVariant());
        $this->assertTrue(Asset::isMapVariant('overlay:height'));
        $this->assertFalse(Asset::isMapVariant('buildpic'));
    }
}
