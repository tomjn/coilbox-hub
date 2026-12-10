<?php

namespace Tests\Unit\Assets;

use App\Domain\Assets\Asset;
use Tests\TestCase;

/**
 * Ported from `lib/assets/asset.test.ts`.
 */
class AssetTest extends TestCase
{
    private function sorted(array $list): array
    {
        sort($list);

        return $list;
    }

    public function test_a_moderator_may_only_choose_between_the_two_real_kinds(): void
    {
        $this->assertSame(['editorial', 'safety'], $this->sorted(Asset::MODERATOR_REJECTION_KINDS));
        $this->assertFalse(Asset::isModeratorRejectionKind('unrecorded'));
    }

    public function test_the_vocabulary_names_the_top_render(): void
    {
        $this->assertContains('top', Asset::unitRenderAngles());
        $this->assertSame('render:top', Asset::unitTopRenderVariant());
        $this->assertTrue(Asset::isMapVariant('overlay:height'));
        $this->assertFalse(Asset::isMapVariant('buildpic'));
    }
}
