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

    public function test_a_crumb_that_leaves_the_hub_is_not_a_link(): void
    {
        $crumbs = [
            ['label' => 'Root path', 'href' => '/games'],
            ['label' => 'Own host', 'href' => 'http://localhost/maps'],
            ['label' => 'Other host', 'href' => 'https://evil.example/'],
            ['label' => 'Protocol relative', 'href' => '//evil.example/'],
            ['label' => 'Backslash', 'href' => '/\\evil.example/'],
            ['label' => 'Script', 'href' => 'javascript:alert(1)'],
            ['label' => 'Current page'],
        ];
        $html = Blade::render('<x-ui.breadcrumb :crumbs="$crumbs" />', ['crumbs' => $crumbs]);

        $this->assertStringContainsString('href="/games"', $html);
        $this->assertStringContainsString('href="http://localhost/maps"', $html);
        $this->assertStringNotContainsString('evil.example', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertMatchesRegularExpression('#<span title="Other host"[^>]*>Other host</span>#', $html);
    }

    public function test_a_date_draws_no_space_before_the_text_after_it(): void
    {
        $html = Blade::render('(<x-ui.date-time value="2026-01-01T00:00:00Z" />). (<x-ui.date-time value="2026-01-02T00:00:00Z" />).');

        $this->assertStringContainsString('>1 Jan 2026</time>).', $html);
        $this->assertStringContainsString('>2 Jan 2026</time>).', $html);
        $this->assertStringContainsString('(<time datetime="2026-01-01T00:00:00Z"', $html);
    }

    public function test_on_a_phone_the_breadcrumb_leaves_out_the_current_page_and_its_separator(): void
    {
        $html = Blade::render('<x-ui.breadcrumb :crumbs="[[\'label\' => \'Games\', \'href\' => \'/games\'], [\'label\' => \'Test game\']]" />');

        $this->assertMatchesRegularExpression('#<li class="[^"]*max-sm:hidden[^"]*">\s*<span title="Test game"#', $html);
        $this->assertMatchesRegularExpression('#>Games</a>\s*<span aria-hidden="true" class="[^"]*max-sm:hidden[^"]*">/</span>#', $html);
    }

    public function test_a_single_crumb_shows_on_a_phone(): void
    {
        $html = Blade::render('<x-ui.breadcrumb :crumbs="[[\'label\' => \'Games\']]" />');

        $this->assertStringNotContainsString('max-sm:hidden', $html);
    }

    public function test_the_games_breadcrumb_is_the_shared_one(): void
    {
        $html = Blade::render('<x-games.breadcrumb :crumbs="[[\'label\' => \'Games\', \'href\' => \'/games\'], [\'label\' => \'Test game\']]" />');

        $this->assertStringContainsString('aria-label="Breadcrumb"', $html);
        $this->assertStringContainsString('<ol', $html);
    }
}
