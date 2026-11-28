<?php

namespace Tests\Feature\Widgets;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** The migration that takes ownership back from whoever added a widget listing (#713). */
class ClearWidgetAdderOwnersTest extends TestCase
{
    use RefreshDatabase;

    private const ADDER = 'dddddddd-0000-4000-8000-00000000000a';

    private const AUTHOR = 'dddddddd-0000-4000-8000-00000000000b';

    private function widget(string $id, ?string $owner): void
    {
        $url = 'https://widgets.example/'.$id.'.lua';
        DB::table('widget')->insert([
            'id' => $id, 'source_url' => $url, 'source_key' => hash('sha256', $url), 'title' => 'W', 'author' => 'A',
            'owner_user_id' => $owner, 'state' => 'listed', 'created_at' => '2026-11-28 10:00:00.000000', 'updated_at' => '2026-11-28 10:00:00.000000',
        ]);
    }

    public function test_it_clears_owners_no_approved_request_gave(): void
    {
        $this->widget('w-added', self::ADDER);
        $this->widget('w-approved', self::AUTHOR);
        $this->widget('w-declined', self::ADDER);
        $this->widget('w-none', null);
        foreach ([['w-approved', self::AUTHOR, 'approved'], ['w-declined', self::ADDER, 'declined'], ['w-added', self::AUTHOR, 'approved']] as [$widget, $by, $state]) {
            DB::table('widget_ownership_request')->insert([
                'widget_id' => $widget, 'requested_by' => $by, 'requested_by_name' => 'X', 'state' => $state, 'created_at' => '2026-11-28 10:00:00.000000',
            ]);
        }

        (require database_path('migrations/2026_12_17_120000_clear_widget_adder_owners.php'))->up();

        $this->assertSame(
            ['w-added' => null, 'w-approved' => self::AUTHOR, 'w-declined' => null, 'w-none' => null],
            DB::table('widget')->orderBy('id')->pluck('owner_user_id', 'id')->all(),
        );
    }
}
