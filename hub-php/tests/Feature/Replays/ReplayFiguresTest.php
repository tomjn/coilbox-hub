<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\Figures;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/** The shared rule for figures from replays (#796) and the components that draw it. */
class ReplayFiguresTest extends TestCase
{
    public function test_the_games_behind_a_figure_are_said_with_the_analysed_share(): void
    {
        $this->assertSame('From 1 replay.', Figures::from(1));
        $this->assertSame('From 4,497 replays.', Figures::from(4497));
        $this->assertSame('From 112 analysed of 840 replays.', Figures::from(112, 840));
        $this->assertSame('From 1 analysed of 1 replay.', Figures::from(1, 1));
    }

    public function test_a_figure_with_no_games_behind_it_is_no_data_and_never_zero(): void
    {
        $this->assertSame('No data', Figures::rate(0, 0));
        $this->assertSame('0% (0 of 2)', Figures::rate(0, 2));
        $this->assertSame('67% (2 of 3)', Figures::rate(2, 3));
        $this->assertSame('won 3 of 5', Figures::record(3, 5));
        $this->assertSame('won 3 of 5, and 1 with no result', Figures::record(3, 5, 1));
        $this->assertSame('no data, 2 with no result', Figures::record(0, 0, 2));
        $this->assertSame('no data', Figures::record(0, 0));
    }

    public function test_a_block_draws_its_figures_with_the_games_behind_them(): void
    {
        $this->blade('<x-replays.figures title="Units finished" :games="112" :listed="840"><table></table><x-slot:note>Only people.</x-slot:note></x-replays.figures>')
            ->assertSee('Units finished')
            ->assertSee('<table></table>', false)
            ->assertSeeText('From 112 analysed of 840 replays. Only people.')
            ->assertDontSee('No data');
    }

    public function test_a_block_with_no_games_says_no_data_and_draws_no_figures(): void
    {
        $this->blade('<x-replays.figures title="Units finished" :games="0" :listed="840"><table></table></x-replays.figures>')
            ->assertSee('Units finished')
            ->assertSee('No data')
            ->assertDontSee('<table>', false)
            ->assertDontSee('analysed');
    }

    public function test_the_worked_out_line_gives_the_time_in_utc(): void
    {
        $html = Blade::render('<x-replays.worked-out :at="$at"/>', ['at' => '2026-11-28 09:30:00.000000']);

        $this->assertStringContainsString('Figures last worked out <time datetime="2026-11-28T09:30:00Z"', $html);
        $this->assertStringContainsString('>28 Nov 2026</time>.', $html);
        $this->assertStringContainsString('title="28 Nov 2026, 09:30 UTC"', $html);
        $this->assertSame('', trim(Blade::render('<x-replays.worked-out :at="null"/>')));
    }
}
