<?php

namespace Tests\Feature\Games;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGameCatalogue;
use Tests\TestCase;

/**
 * A hidden game on the hub's pages (#990). Its public page, the listing and
 * the API leave it out for everybody, because they are cached as somebody
 * signed out. Its edit page opens for its owner and a moderator only.
 */
class HiddenGameAccessTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameCatalogue;

    private const MODERATOR = 'cccccccc-cccc-cccc-cccc-cccccccccccc';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedCatalogue();
        DB::table('game')->where('id', self::HIDDEN_GAME)->update(['owner_user_id' => self::OWNER]);
        DB::table('user_capability')->insert(['user_id' => self::MODERATOR, 'capability' => 'can_moderate', 'granted_at' => '2026-10-01 10:00:00.000000']);
    }

    public function test_the_listing_the_api_and_the_public_page_leave_a_hidden_game_out(): void
    {
        $this->get('/games')->assertOk()->assertSee('/games/BA', false)->assertDontSee('/games/HID', false);
        $this->assertSame(['BA'], array_column($this->getJson('/api/v1/games')->assertOk()->json('games'), 'shortname'));
        $this->get('/games/HID')->assertNotFound();
        $this->signedInAs(self::OWNER, 'aal2')->get('/games/HID')->assertNotFound();
    }

    public function test_the_edit_page_of_a_hidden_game_opens_for_its_owner_and_a_moderator_only(): void
    {
        $this->signedInAs(self::OWNER, 'aal2')->get('/games/HID/edit')->assertOk()->assertSee('This game is hidden.');
        $this->signedInAs(self::MODERATOR, 'aal2')->get('/games/HID/edit')->assertOk()->assertSee('This game is hidden.');
        $this->signedInAs(self::STRANGER, 'aal2')->get('/games/HID/edit')->assertNotFound();
    }
}
