<?php

namespace Tests\Unit\Gallery;

use PHPUnit\Framework\TestCase;

/**
 * Below 640px a grid with no declared column grows to its longest word, which
 * makes every card wider than a phone (#740).
 */
class CardGridTest extends TestCase
{
    public function test_every_grid_of_gallery_cards_has_a_column_that_can_shrink(): void
    {
        $views = dirname(__DIR__, 3).'/resources/views/';
        $files = ['gallery/index', 'gallery/home', 'gallery/profile', 'components/maps/played-on'];

        foreach ($files as $file) {
            $source = (string) file_get_contents($views.$file.'.blade.php');
            // The grid that opens last before the first card.
            $before = preg_split('/<x-gallery\.(?:item|widget)-card /', $source)[0];
            preg_match_all('/<ul class="(grid [^"]*)"/', $before, $grids);

            $this->assertNotEmpty($grids[1], $file);
            $this->assertContains('grid-cols-1', explode(' ', end($grids[1])), $file);
        }
    }
}
