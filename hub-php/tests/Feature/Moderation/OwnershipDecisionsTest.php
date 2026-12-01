<?php

namespace Tests\Feature\Moderation;

use App\Domain\Moderation\OwnershipRequests;
use Illuminate\Foundation\Testing\RefreshDatabase;

/**
 * What a moderator is told after deciding a game ownership request, when a
 * write or the check after it goes wrong. `OwnershipTest` covers the happy
 * paths against the local database.
 */
class OwnershipDecisionsTest extends ModerationTestCase
{
    use RefreshDatabase;

    private const GAME = '00000000-0000-4000-8000-000000000001';

    private const ASKER = 'dddddddd-0000-4000-8000-00000000000b';

    private function open(): array
    {
        return ['game_id' => self::GAME, 'state' => 'open', 'requested_by' => self::ASKER, 'game' => ['shortname' => 'byar']];
    }

    private function decide(bool $approve)
    {
        return $this->signedIn()->post('/moderation/ownership/decide', [
            'kind' => 'game', 'request_id' => '5', 'approve' => $approve ? 'true' : 'false', 'what' => 'Game: byar', 'asker' => 'Asker',
        ]);
    }

    public function test_an_approval_whose_owner_change_failed_says_ownership_did_not_move(): void
    {
        $this->supabase([
            'GET /rest/v1/game_ownership_request' => self::reply([$this->open()]),
            'PATCH /rest/v1/game_ownership_request' => self::reply([]),
            'PATCH /rest/v1/game?' => self::error(),
        ]);

        $this->decide(true)
            ->assertSessionHas('ownershipError', OwnershipRequests::NOT_MOVED)
            ->assertSessionMissing('ownershipDone');
    }

    public function test_an_approval_that_matched_no_game_says_ownership_did_not_move(): void
    {
        $this->supabase([
            'GET /rest/v1/game_ownership_request' => self::reply([$this->open()]),
            'PATCH /rest/v1/game_ownership_request' => self::reply([]),
            'PATCH /rest/v1/game?' => self::reply([]),
        ]);

        $this->decide(true)->assertSessionHas('ownershipError', OwnershipRequests::NOT_MOVED);
    }

    public function test_a_decision_the_hub_could_not_check_says_so_rather_than_calling_it_undecided(): void
    {
        $this->supabase([
            // The check after the decision reads only the state, and fails.
            'GET /rest/v1/game_ownership_request?select=state' => self::error(),
            'GET /rest/v1/game_ownership_request' => self::reply([$this->open()]),
            'PATCH /rest/v1/game_ownership_request' => self::reply([]),
        ]);

        $this->decide(false)
            ->assertSessionHas('ownershipError', OwnershipRequests::NOT_CHECKED)
            ->assertSessionMissing('ownershipDone');
    }

    public function test_a_decision_that_read_back_as_still_open_says_it_was_not_decided(): void
    {
        $this->supabase([
            'GET /rest/v1/game_ownership_request?select=state' => self::reply([['state' => 'open']]),
            'GET /rest/v1/game_ownership_request' => self::reply([$this->open()]),
            'PATCH /rest/v1/game_ownership_request' => self::reply([]),
        ]);

        $this->decide(false)->assertSessionHas('ownershipError', OwnershipRequests::NOT_DECIDED);
    }
}
