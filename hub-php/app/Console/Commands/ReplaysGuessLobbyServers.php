<?php

namespace App\Console\Commands;

use App\Domain\Replays\LobbyServers;
use Illuminate\Console\Command;

/**
 * Gives listed replays whose senders named no lobby server the one their game
 * is taken to be on (#847), for replays shared before senders named one (#789).
 * Then works out their players. The rule is {@see LobbyServers::guessFor}. A
 * game whose server is not in the list is skipped.
 *
 * A replay given a server is no longer without one, so a second run changes nothing.
 */
class ReplaysGuessLobbyServers extends Command
{
    protected $signature = 'replays:guess-lobby-servers {--dry-run : List the replays and the server each would get, and write nothing}';

    protected $description = 'Give listed replays with no lobby server the one their game is played on, then work out their players';

    public function handle(): int
    {
        $dry = (bool) $this->option('dry-run');
        $given = $skipped = 0;
        foreach (LobbyServers::unnamed()->get(['game_id', 'game']) as $row) {
            $address = $dry ? LobbyServers::guessFor($row->game) : LobbyServers::guess($row->game_id);
            $game = $row->game ?? 'no game';
            if ($address === null) {
                $skipped++;
                $named = LobbyServers::guessedAddress($row->game);
                $this->line("{$row->game_id} {$game}: skipped, ".(LobbyServers::guessFor($row->game) === null
                    ? "no server in the list has {$named['host']}:{$named['port']}"
                    : 'it changed while the command ran, so run it again'));

                continue;
            }
            $given++;
            $this->line("{$row->game_id} {$game}: {$address['host']}:{$address['port']}");
        }
        $this->line(($dry ? 'Would give ' : 'Gave ').$given.($given === 1 ? ' replay' : ' replays').' a lobby server'.($skipped > 0 ? ", skipped {$skipped}" : '').'.');
        if ($dry) {
            $this->line('Dry run: nothing was written.');
        }

        return self::SUCCESS;
    }
}
