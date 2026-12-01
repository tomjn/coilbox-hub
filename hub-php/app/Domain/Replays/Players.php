<?php

namespace App\Domain\Replays;

use Illuminate\Support\Facades\DB;

/**
 * The players listed replays show (#792). A player is a lobby server and an
 * account number on it, never a name. Each listed replay whose server is known
 * has a `player_replay` row for every player seat with an account number, and
 * `player` and `player_name` are added up from those rows. Spectators, AIs and
 * seats with no account number make no player.
 *
 * {@see refresh} is the only writer. Call it after any change to a replay's
 * state, its address, or the server that address belongs to.
 */
final class Players
{
    /**
     * Makes the players hold what this replay says now: adds its seats when it
     * is listed on a known server, and takes them out otherwise. A player left
     * with no listed replay is removed. Safe to call again.
     */
    public static function refresh(string $gameId): void
    {
        DB::transaction(function () use ($gameId) {
            // Locked first, so two changes to one replay cannot both add it.
            $replay = DB::table('replay')->where('game_id', $gameId)->lockForUpdate()->first();
            $affected = DB::table('player_replay')->where('game_id', $gameId)->pluck('player_id')->map(fn ($id) => (int) $id)->all();
            DB::table('player_replay')->where('game_id', $gameId)->delete();

            $server = $replay?->state === 'listed' ? LobbyServers::of($gameId) : null;
            if ($server !== null) {
                // When the match started, or when it was sent for a replay that does not say.
                $playedAt = substr((string) ($replay->started_at ?? $replay->created_at), 0, 19);
                $seats = DB::table('replay_player')->where('game_id', $gameId)->where('kind', 'player')
                    ->whereNotNull('account_id')->orderBy('account_id')->orderBy('number')->get(['number', 'name', 'account_id']);
                $rows = [];
                foreach ($seats as $seat) {
                    $id = self::make((int) $server->id, (int) $seat->account_id, (string) $seat->name, $playedAt);
                    $affected[] = $id;
                    $rows[] = ['game_id' => $gameId, 'number' => (int) $seat->number, 'player_id' => $id, 'name' => (string) $seat->name, 'played_at' => $playedAt];
                }
                DB::table('player_replay')->insert($rows);
            }

            $affected = array_values(array_unique($affected));
            sort($affected);
            // One order for every writer, so two replays sharing players cannot deadlock.
            DB::table('player')->whereIn('id', $affected)->orderBy('id')->lockForUpdate()->pluck('id');
            foreach ($affected as $id) {
                self::recount($id);
            }
        });
    }

    /** Refreshes every listed replay that stands on this address, after the server it belongs to changes. */
    public static function refreshAddress(string $host, int $port): void
    {
        $ids = DB::table('replay')->where('lobby_host', $host)->where('lobby_port', $port)->where('state', 'listed')->orderBy('game_id')->pluck('game_id');
        foreach ($ids as $id) {
            self::refresh((string) $id);
        }
    }

    /**
     * The player with this account number on the server with this slug, or
     * null when there is none.
     */
    public static function find(string $slug, int $accountId): ?object
    {
        return DB::table('player as p')->join('lobby_server as s', 's.id', '=', 'p.lobby_server_id')
            ->where('s.slug', $slug)->where('p.account_id', $accountId)
            ->first(['p.id', 'p.lobby_server_id', 's.slug', 's.label', 'p.account_id', 'p.name', 'p.first_seen', 'p.last_seen', 'p.replays']);
    }

    /**
     * Every name a player was seen under, most recently seen first.
     *
     * @return list<array{name: string, first_seen: string, last_seen: string, replays: int}>
     */
    public static function names(int $playerId): array
    {
        return DB::table('player_name')->where('player_id', $playerId)->orderByDesc('last_seen')->orderBy('name')->get()
            ->map(fn ($n) => [
                'name' => (string) $n->name, 'first_seen' => (string) $n->first_seen,
                'last_seen' => (string) $n->last_seen, 'replays' => (int) $n->replays,
            ])->all();
    }

    /** The player's id, made if it is new. The row is locked until the transaction ends. */
    private static function make(int $serverId, int $accountId, string $name, string $playedAt): int
    {
        $key = ['lobby_server_id' => $serverId, 'account_id' => $accountId];
        DB::table('player')->insertOrIgnore([$key + ['name' => $name, 'first_seen' => $playedAt, 'last_seen' => $playedAt, 'replays' => 0]]);

        return (int) DB::table('player')->where($key)->lockForUpdate()->value('id');
    }

    /** Adds up one player's names and dates from their replays, or removes them when none are left. */
    private static function recount(int $id): void
    {
        $names = DB::table('player_replay')->where('player_id', $id)->groupBy('name')
            ->selectRaw('name, min(played_at) as first_seen, max(played_at) as last_seen, count(distinct game_id) as replays')
            ->orderBy('name')->get();
        DB::table('player_name')->where('player_id', $id)->delete();
        if ($names->isEmpty()) {
            DB::table('player')->where('id', $id)->delete();

            return;
        }
        DB::table('player_name')->insert($names->map(fn ($n) => [
            'player_id' => $id, 'name' => $n->name, 'first_seen' => $n->first_seen, 'last_seen' => $n->last_seen, 'replays' => (int) $n->replays,
        ])->all());

        $latest = DB::table('player_replay')->where('player_id', $id)->orderByDesc('played_at')->orderByDesc('game_id')->value('name');
        DB::table('player')->where('id', $id)->update([
            'name' => $latest,
            'first_seen' => $names->min('first_seen'),
            'last_seen' => $names->max('last_seen'),
            'replays' => DB::table('player_replay')->where('player_id', $id)->distinct()->count('game_id'),
        ]);
    }
}
