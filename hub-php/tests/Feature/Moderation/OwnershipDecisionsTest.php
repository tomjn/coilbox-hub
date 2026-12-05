<?php

namespace Tests\Feature\Moderation;

use App\Domain\Moderation\OwnershipRequests;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGameCatalogue;

/**
 * What a moderator is told after deciding a game ownership request. `OwnershipTest`
 * covers the happy paths against the local database.
 */
class OwnershipDecisionsTest extends ModerationTestCase
{
    use SeedsGameCatalogue;

    private const ASKER = 'dddddddd-0000-4000-8000-00000000000b';

    protected function setUp(): void
    {
        parent::setUp();
        $this->grantCapability();
        $this->seedCatalogue();
    }

    private function request(string $state): void
    {
        DB::table('game_ownership_request')->insert(['id' => 5, 'game_id' => self::GAME, 'requested_by' => self::ASKER, 'requested_by_name' => 'Asker',
            'state' => $state, 'created_at' => '2026-10-01 00:00:00.000000']);
    }

    private function decide(bool $approve)
    {
        return $this->signedIn()->post('/moderation/ownership/decide', [
            'kind' => 'game', 'request_id' => '5', 'approve' => $approve ? 'true' : 'false', 'what' => 'Game: byar', 'asker' => 'Asker',
        ]);
    }

    public function test_declining_an_open_request_says_so_and_leaves_the_owner_alone(): void
    {
        $this->request('open');

        $this->decide(false)
            ->assertSessionHas('ownershipDone', "Declined Asker's request for Game: byar.")
            ->assertSessionMissing('ownershipError');

        $this->assertSame('declined', DB::table('game_ownership_request')->find(5)->state);
        $this->assertSame(self::OWNER, DB::table('game')->where('id', self::GAME)->value('owner_user_id'));
    }

    public function test_a_decision_another_moderator_made_the_other_way_says_it_was_not_decided(): void
    {
        $this->request('approved');

        $this->decide(false)
            ->assertSessionHas('ownershipError', OwnershipRequests::NOT_DECIDED)
            ->assertSessionMissing('ownershipDone');

        $this->assertSame('approved', DB::table('game_ownership_request')->find(5)->state);
    }
}
