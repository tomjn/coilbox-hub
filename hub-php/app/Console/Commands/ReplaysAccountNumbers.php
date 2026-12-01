<?php

namespace App\Console\Commands;

use App\Domain\Replays\Players;
use App\Domain\Replays\Replay;
use App\Domain\Replays\ReplayChecks;
use App\Domain\Replays\ReplayException;
use App\Domain\Replays\ReplayReader;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Reads listed replays' files again for the account numbers in their start
 * scripts (#831), for replays checked before the check kept them (#789). Then
 * works out their players. A replay with no lobby server stays without players
 * until a sender names one.
 *
 * Only seats with no number are filled, so a replay whose seats all have one is
 * not read, and a second run changes nothing.
 */
class ReplaysAccountNumbers extends Command
{
    protected $signature = 'replays:account-numbers {game_id? : One replay, else every one with a seat that has no account number} {--dry-run : List the replays and write nothing}';

    protected $description = 'Fill in the account numbers of listed replays from their files, then work out their players';

    public function handle(ReplayReader $reader): int
    {
        $dry = (bool) $this->option('dry-run');
        $query = DB::table('replay')->where('state', 'listed')->orderBy('game_id')
            ->whereExists(fn ($q) => $q->from('replay_player as p')->whereColumn('p.game_id', 'replay.game_id')
                ->where('p.kind', '<>', 'ai')->whereNull('p.account_id'));
        if ($this->argument('game_id') !== null) {
            $query->where('game_id', (string) $this->argument('game_id'));
        }

        $read = $filled = $failed = 0;
        foreach ($query->get() as $row) {
            $read++;
            if ($dry) {
                $this->line("{$row->game_id} {$row->map}");

                continue;
            }
            try {
                $bytes = ReplayChecks::fetch($row);
                if (hash('sha256', $bytes) !== $row->sha256) {
                    throw new RuntimeException('The mirror gave a different file.');
                }
                $replay = $reader->readBytes($bytes);
                // One transaction, so a failed refresh leaves the seats unfilled and the next run tries again.
                $count = DB::transaction(function () use ($row, $replay) {
                    $count = $this->fill($row->game_id, $replay);
                    if ($count > 0) {
                        Players::refresh($row->game_id);
                    }

                    return $count;
                });
                if ($count > 0) {
                    $filled++;
                }
                $this->line("{$row->game_id}: ".($count === 0 ? 'no account numbers in the file' : $count.($count === 1 ? ' account number' : ' account numbers')));
            } catch (RuntimeException|ReplayException|ConnectionException $e) {
                $this->error("{$row->game_id}: {$e->getMessage()}");
                $failed++;
            }
        }
        $this->line(($dry ? 'Would read ' : 'Read ').$read.($read === 1 ? ' replay' : ' replays').($dry ? '' : ", filled in {$filled}").($failed > 0 ? ", {$failed} failed" : '').'.');
        if ($dry) {
            $this->line('Dry run: nothing was written.');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /** Fills the seats with no number, matched by seat number as the check stores them. AI seats have their own numbering and are left alone. */
    private function fill(string $gameId, Replay $replay): int
    {
        $count = 0;
        foreach ($replay->script->players as $number => $player) {
            if ($player->accountId === null) {
                continue;
            }
            $count += DB::table('replay_player')->where('game_id', $gameId)->where('number', $number)
                ->where('kind', '<>', 'ai')->whereNull('account_id')->update(['account_id' => $player->accountId]);
        }

        return $count;
    }
}
