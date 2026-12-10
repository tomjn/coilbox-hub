<?php

namespace Tests\Unit\Games;

use App\Domain\Account\Caller;
use App\Domain\Games\Editor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\SeedsGameUnitFacts;
use Tests\TestCase;

/**
 * Who may change a game, `lib/games/editor.test.ts`. What is proved here is the
 * question every page and action asks before it shows a form or spends the
 * secret key.
 */
class EditorTest extends TestCase
{
    use RefreshDatabase;
    use SeedsGameUnitFacts;

    private const OWNER = 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa';

    private const STRANGER = 'bbbbbbbb-bbbb-bbbb-bbbb-bbbbbbbbbbbb';

    private const MODERATOR = 'cccccccc-cccc-cccc-cccc-cccccccccccc';

    protected function setUp(): void
    {
        parent::setUp();
        $this->insertGame('BA', ['owner_user_id' => self::OWNER]);
        $this->insertGame('ZK');
        DB::table('user_capability')->insert(['user_id' => self::MODERATOR, 'capability' => 'can_moderate', 'granted_at' => '2026-10-01 10:00:00.000000']);
    }

    /** @return array{id: string}|null */
    private function ask(string $userId, string $shortname): ?array
    {
        return Editor::editableGame(Caller::account($userId, 'aal1'), $userId, $shortname);
    }

    public function test_the_owner_may_change_their_own_game(): void
    {
        $this->assertSame(['id' => $this->gameId('BA')], $this->ask(self::OWNER, 'BA'));
    }

    public function test_the_owner_may_not_change_a_game_they_do_not_own(): void
    {
        $this->assertNull($this->ask(self::OWNER, 'ZK'));
    }

    public function test_a_moderator_may_change_a_game_somebody_else_owns(): void
    {
        $this->assertSame(['id' => $this->gameId('BA')], $this->ask(self::MODERATOR, 'BA'));
    }

    public function test_a_moderator_may_change_a_game_nobody_owns(): void
    {
        $this->assertSame(['id' => $this->gameId('ZK')], $this->ask(self::MODERATOR, 'ZK'));
    }

    public function test_a_signed_in_account_that_is_neither_owner_nor_moderator_may_change_nothing(): void
    {
        $this->assertNull($this->ask(self::STRANGER, 'BA'));
        $this->assertNull($this->ask(self::STRANGER, 'ZK'));
    }

    public function test_a_moderator_asking_about_a_game_that_does_not_exist_gets_nothing(): void
    {
        $this->assertNull($this->ask(self::MODERATOR, 'NOPE'));
    }

    public function test_a_database_that_cannot_answer_is_not_a_yes(): void
    {
        $this->assertNull($this->withBrokenDatabase(fn () => $this->ask(self::MODERATOR, 'BA')));
    }
}
