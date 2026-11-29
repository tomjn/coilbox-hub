<?php

namespace Tests\Unit\Gallery;

use App\Domain\Container\Container;
use App\Domain\Gallery\Labels;
use PHPUnit\Framework\TestCase;

/** Ported from the Next app's `lib/gallery/label.test.ts`. */
class LabelsTest extends TestCase
{
    public function test_the_kinds_read_as_a_sentence_in_the_plural(): void
    {
        $this->assertSame(
            'Singleplayer presets, challenges, setup packs, scenarios, base blueprints, unit tweak projects, unit builder modules and widgets',
            Labels::kindsPlural(),
        );
    }

    public function test_the_kinds_read_as_a_sentence_in_the_singular_for_sharing_one_thing(): void
    {
        $this->assertSame(
            'singleplayer preset, challenge, setup pack, scenario, base blueprint, unit tweak project or unit builder module',
            Labels::kindsSingular(),
        );
    }

    public function test_a_challenge_is_named_by_its_mode_as_coilbox_names_it(): void
    {
        $this->assertSame('Conquest challenge', Labels::item('challenge', 'conquest'));
        $this->assertSame('Warpath challenge', Labels::item('challenge', 'warpath'));
        $this->assertSame('Challenge', Labels::item('challenge'));
    }

    public function test_neither_sentence_can_fall_behind_the_kinds_the_gallery_carries(): void
    {
        foreach (Container::GALLERY_KINDS as $kind) {
            $this->assertStringContainsString(
                mb_strtolower(Labels::kindPlural($kind)),
                mb_strtolower(Labels::kindsPlural()),
            );
        }
    }
}
