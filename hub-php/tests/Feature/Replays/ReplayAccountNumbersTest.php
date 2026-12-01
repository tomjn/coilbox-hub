<?php

namespace Tests\Feature\Replays;

use App\Domain\Replays\LobbyServers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Concerns\ChecksReplays;
use Tests\Feature\Moderation\ModerationTestCase;

/**
 * `replays:account-numbers` (#831). The Splinter Faction replay is given a player
 * and a spectator with account numbers, checked the real way, then its seats'
 * numbers are removed to stand for a replay checked before #789.
 */
class ReplayAccountNumbersTest extends ModerationTestCase
{
    use ChecksReplays;
    use RefreshDatabase;

    private const HOST = 'lobby.springfightclub.com';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'hub.games_store' => 'mariadb', 'hub.maps_store' => 'mariadb', 'hub.pictures_store' => 'mariadb',
            'hub.mirrors_store' => 'mariadb', 'app.url' => 'https://hub.test',
            'hub.mirrors.secret_key' => self::fixtureKeys()['hub_secret_key'], 'hub.mirrors.next_secret_key' => '',
        ]);
        $this->replayMirror();
        Queue::fake();
    }

    /** The Splinter Faction file with account numbers on its player and on a spectator. */
    private static function withAccounts(): string
    {
        $b = gzdecode(self::file('sf-tumult'));
        $size = unpack('V', $b, 304)[1];
        $text = strtr(substr($b, 352, $size), [
            'name=Player;' => "name=Player;\nAccountId=4001;",
            '[ai0]' => "[player1]\n{\nname=Watcher;\nspectator=1;\nAccountId=4002;\n}\n[ai0]",
        ]);

        return gzencode(substr_replace(substr($b, 0, 352), pack('V', strlen($text)), 304, 4).$text.substr($b, 352 + $size));
    }

    /** Lists the replay, then makes it as an old one: no account numbers, no players. */
    private function oldReplay(string $gameId = self::SF, bool $onServer = true): void
    {
        $this->uploaded($gameId, 'sf-tumult', ['spectators' => ['Watcher']] + self::summary('sf-tumult'), 'Player', bytes: self::withAccounts());
        $this->check($gameId);
        $this->assertSame('listed', DB::table('replay')->where('game_id', $gameId)->value('state'));
        $this->assertSame([4001, 4002], DB::table('replay_player')->where('game_id', $gameId)->whereNotNull('account_id')->orderBy('number')->pluck('account_id')->map(fn ($n) => (int) $n)->all());

        if ($onServer) {
            $this->assertNull(LobbyServers::create('Spring', self::HOST, 8200, self::MODERATOR));
            $this->assertNull(LobbyServers::setSlug((int) DB::table('lobby_server')->where('label', 'Spring')->value('id'), 'spring'));
            DB::table('replay')->where('game_id', $gameId)->update(['lobby_host' => self::HOST, 'lobby_port' => 8200]);
        }
        DB::table('replay_player')->where('game_id', $gameId)->update(['account_id' => null]);
        DB::table('player_replay')->where('game_id', $gameId)->delete();
        DB::table('player_name')->delete();
        DB::table('player')->delete();
    }

    /** @return array<string, ?int> account numbers by seat kind and number */
    private static function seats(string $gameId = self::SF): array
    {
        $seats = [];
        foreach (DB::table('replay_player')->where('game_id', $gameId)->orderBy('kind')->orderBy('number')->get(['kind', 'number', 'account_id']) as $s) {
            $seats[$s->kind.$s->number] = $s->account_id === null ? null : (int) $s->account_id;
        }

        return $seats;
    }

    private static function requests(): int
    {
        return count(Http::recorded());
    }

    public function test_a_replay_listed_before_account_numbers_gets_them_and_its_players_from_the_command(): void
    {
        $this->oldReplay();
        $this->assertSame(['ai0' => null, 'player0' => null, 'spectator1' => null], self::seats());

        $this->artisan('replays:account-numbers')->expectsOutputToContain(self::SF.': 2 account numbers')->expectsOutputToContain('Read 1 replay, filled in 1.')->assertSuccessful();

        // The AI seat is numbered apart from the people, so it keeps none.
        $this->assertSame(['ai0' => null, 'player0' => 4001, 'spectator1' => 4002], self::seats());
        $players = DB::table('player')->orderBy('account_id')->pluck('account_id')->map(fn ($n) => (int) $n)->all();
        // Spectators have account numbers but are not players.
        $this->assertSame([4001], $players);
    }

    public function test_running_it_again_reads_nothing_and_changes_nothing(): void
    {
        $this->oldReplay();
        $this->artisan('replays:account-numbers')->assertSuccessful();
        $seats = self::seats();
        $players = DB::table('player')->orderBy('id')->get()->all();
        $sent = self::requests();

        $this->artisan('replays:account-numbers')->expectsOutputToContain('Read 0 replays, filled in 0.')->assertSuccessful();

        $this->assertSame($sent, self::requests());
        $this->assertSame($seats, self::seats());
        $this->assertEquals($players, DB::table('player')->orderBy('id')->get()->all());
    }

    public function test_the_dry_run_lists_the_replay_and_reads_and_writes_nothing(): void
    {
        $this->oldReplay();
        $sent = self::requests();

        $this->artisan('replays:account-numbers --dry-run')->expectsOutputToContain(self::SF)->expectsOutputToContain('Would read 1 replay.')->expectsOutput('Dry run: nothing was written.')->assertSuccessful();

        $this->assertSame($sent, self::requests());
        $this->assertSame(['ai0' => null, 'player0' => null, 'spectator1' => null], self::seats());
        $this->assertSame(0, DB::table('player')->count());
    }

    public function test_a_replay_with_no_lobby_server_gets_its_numbers_but_no_players(): void
    {
        $this->oldReplay(onServer: false);

        $this->artisan('replays:account-numbers')->assertSuccessful();

        $this->assertSame(['ai0' => null, 'player0' => 4001, 'spectator1' => 4002], self::seats());
        $this->assertSame(0, DB::table('player')->count());
    }

    public function test_a_seat_that_has_a_number_keeps_it(): void
    {
        $this->oldReplay();
        DB::table('replay_player')->where('game_id', self::SF)->where('kind', 'player')->update(['account_id' => 9]);

        $this->artisan('replays:account-numbers')->assertSuccessful();

        $this->assertSame(['ai0' => null, 'player0' => 9, 'spectator1' => 4002], self::seats());
    }

    public function test_a_removed_replay_is_not_read(): void
    {
        $this->oldReplay();
        DB::table('replay')->where('game_id', self::SF)->update(['state' => 'removed']);
        $sent = self::requests();

        $this->artisan('replays:account-numbers')->expectsOutputToContain('Read 0 replays, filled in 0.')->assertSuccessful();

        $this->assertSame($sent, self::requests());
        $this->assertSame(['ai0' => null, 'player0' => null, 'spectator1' => null], self::seats());
    }

    public function test_a_mirror_that_cannot_be_reached_is_a_failure_for_that_replay_and_the_run_goes_on(): void
    {
        $this->oldReplay();
        DB::table('mirror')->update(['base_url' => 'https://down.test']);
        Http::fake(['https://down.test/*' => fn () => throw new ConnectionException('timed out')]);

        $this->artisan('replays:account-numbers')->expectsOutputToContain(self::SF.': timed out')->expectsOutputToContain('Read 1 replay, filled in 0, 1 failed.')->assertFailed();

        $this->assertSame(['ai0' => null, 'player0' => null, 'spectator1' => null], self::seats());
    }

    public function test_numbers_are_not_kept_when_working_out_the_players_fails(): void
    {
        $this->oldReplay();
        DB::connection()->beforeExecuting(function (string $sql) {
            if (preg_match('/^insert .*into [`"]player[`"]/i', $sql)) {
                throw new RuntimeException('Cannot write players.');
            }
        });

        $this->artisan('replays:account-numbers')->expectsOutputToContain(self::SF.': Cannot write players.')->assertFailed();
        $this->assertSame(['ai0' => null, 'player0' => null, 'spectator1' => null], self::seats());
    }

    public function test_a_file_the_mirror_changed_is_an_error_and_writes_nothing(): void
    {
        $this->oldReplay();
        DB::table('replay')->where('game_id', self::SF)->update(['sha256' => str_repeat('a', 64)]);

        $this->artisan('replays:account-numbers')->expectsOutputToContain(self::SF.': The mirror gave a different file.')->assertFailed();

        $this->assertSame(['ai0' => null, 'player0' => null, 'spectator1' => null], self::seats());
    }
}
