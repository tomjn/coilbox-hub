<?php

namespace Tests\Feature\Games;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class StageStripTest extends TestCase
{
    private function stage(string $name, string $label, ?string $from, array $conditions): array
    {
        return ['unit_name' => $name, 'label' => $label, 'current' => false, 'from' => $from, 'conditions' => $conditions, 'unlocks' => [], 'removed_at' => null, 'found' => true];
    }

    public function test_a_stage_lists_its_terms_as_name_and_value_pairs(): void
    {
        $html = Blade::render('<x-games.stage-strip game="BA" :stages="$stages" :pictures="[]" />', ['stages' => [
            $this->stage('armpw', 'Pawn', null, []),
            $this->stage('armpw2', 'Pawn II', 'armpw', ['time' => 30]),
        ]]);

        $this->assertStringContainsString('Reached from Pawn on these terms:', $html);
        $this->assertMatchesRegularExpression('#<dt>[^<]+</dt><dd class="text-neutral-200">30</dd>#', $html);
    }

    public function test_a_stage_with_no_terms_says_so(): void
    {
        $html = Blade::render('<x-games.stage-strip game="BA" :stages="$stages" :pictures="[]" />', ['stages' => [
            $this->stage('armpw', 'Pawn', null, []),
            $this->stage('armpw2', 'Pawn II', 'armpw', []),
        ]]);

        $this->assertStringContainsString('Reached from Pawn, on terms the extraction did not report.', $html);
    }
}
