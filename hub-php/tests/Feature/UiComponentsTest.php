<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class UiComponentsTest extends TestCase
{
    public function test_the_page_header_draws_the_crumbs_title_lede_and_actions(): void
    {
        $html = Blade::render(<<<'BLADE'
            <x-ui.page-header title="Test game" :crumbs="[['label' => 'Games', 'href' => '/games'], ['label' => 'Test game']]">
                A made up game.
                <x-slot:actions><a href="/edit">Edit</a></x-slot:actions>
            </x-ui.page-header>
            BLADE);

        $this->assertStringContainsString('aria-label="Breadcrumb"', $html);
        $this->assertStringContainsString('href="/games"', $html);
        $this->assertMatchesRegularExpression('#aria-current="page"[^>]*>Test game</span>#', $html);
        $this->assertMatchesRegularExpression('#<h1 class="[^"]*">Test game</h1>#', $html);
        $this->assertStringContainsString('A made up game.', $html);
        $this->assertStringContainsString('<a href="/edit">Edit</a>', $html);
    }

    public function test_the_page_header_leaves_out_what_it_was_not_given(): void
    {
        $html = Blade::render('<x-ui.page-header title="Replays" />');

        $this->assertStringNotContainsString('Breadcrumb', $html);
        $this->assertStringNotContainsString('max-w-prose', $html);
        $this->assertStringContainsString('>Replays</h1>', $html);
    }

    public function test_the_games_breadcrumb_is_the_shared_one(): void
    {
        $html = Blade::render('<x-games.breadcrumb :crumbs="[[\'label\' => \'Games\', \'href\' => \'/games\'], [\'label\' => \'Test game\']]" />');

        $this->assertStringContainsString('aria-label="Breadcrumb"', $html);
        $this->assertStringContainsString('<ol', $html);
    }
}
