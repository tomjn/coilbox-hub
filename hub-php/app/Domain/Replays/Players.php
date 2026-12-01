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
    /** The kind {@see Figures::stamp} keeps a player's time under, named `server id:account`. */
    private const FIGURES = 'player';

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
            $old = DB::table('player_replay as r')->join('player as p', 'p.id', '=', 'r.player_id')->where('r.game_id', $gameId)
                ->orderBy('r.number')->get(['p.lobby_server_id', 'p.account_id', 'r.number', 'r.name', 'r.played_at']);
            DB::table('player_replay')->where('game_id', $gameId)->delete();

            $server = $replay?->state === 'listed' ? LobbyServers::of($gameId) : null;
            // When the match started, or when it was sent for a replay that does not say.
            $playedAt = $replay === null ? '' : substr((string) ($replay->started_at ?? $replay->created_at), 0, 19);
            $seats = $server === null ? collect() : DB::table('replay_player')->where('game_id', $gameId)->where('kind', 'player')
                ->whereNotNull('account_id')->orderBy('number')->get(['number', 'name', 'account_id']);

            $keys = $before = $after = [];
            foreach ($old as $p) {
                $keys[$p->lobby_server_id.':'.$p->account_id] = [(int) $p->lobby_server_id, (int) $p->account_id];
                $before[$p->lobby_server_id.':'.$p->account_id][] = [(int) $p->number, (string) $p->name, substr((string) $p->played_at, 0, 19)];
            }
            foreach ($seats as $seat) {
                $keys[$server->id.':'.$seat->account_id] = [(int) $server->id, (int) $seat->account_id];
                $after[$server->id.':'.$seat->account_id][] = [(int) $seat->number, (string) $seat->name, $playedAt];
            }
            if ($keys === []) {
                return;
            }
            $stamp = $playedAt !== '' ? $playedAt : gmdate('Y-m-d H:i:s');
            usort($keys, fn ($a, $b) => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            // An upsert takes each row's write lock whether or not it was there, and
            // every writer takes them in server and account order, so two replays
            // sharing players cannot deadlock. A player made here only to be
            // counted again is removed by its recount.
            DB::table('player')->upsert(array_map(fn ($k) => [
                'lobby_server_id' => $k[0], 'account_id' => $k[1], 'name' => '', 'first_seen' => $stamp, 'last_seen' => $stamp, 'replays' => 0,
            ], $keys), ['lobby_server_id', 'account_id'], ['account_id']);
            $ids = [];
            foreach (DB::table('player')->where(function ($q) use ($keys) {
                foreach ($keys as $k) {
                    $q->orWhere(fn ($w) => $w->where('lobby_server_id', $k[0])->where('account_id', $k[1]));
                }
            })->get(['id', 'lobby_server_id', 'account_id']) as $p) {
                $ids[$p->lobby_server_id.':'.$p->account_id] = (int) $p->id;
            }

            DB::table('player_replay')->insert($seats->map(fn ($seat) => [
                'game_id' => $gameId, 'number' => (int) $seat->number, 'player_id' => $ids[$server->id.':'.$seat->account_id],
                'name' => (string) $seat->name, 'played_at' => $playedAt,
            ])->all());
            foreach ($ids as $id) {
                self::recount($id);
            }
            // In the order of the keys, for the same reason as the upsert.
            $left = DB::table('player')->whereIn('id', array_values($ids))->pluck('id')->flip();
            foreach ($keys as [$serverId, $accountId]) {
                $key = $serverId.':'.$accountId;
                if (! isset($left[$ids[$key]])) {
                    DB::table('replay_figures_time')->where('kind', self::FIGURES)->where('name', $key)->delete();
                } elseif (($before[$key] ?? []) !== ($after[$key] ?? []) || Figures::workedOut(self::FIGURES, $key) === null) {
                    Figures::stamp(self::FIGURES, $key);
                }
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

    /** The player with this account number on this server, or null when there is none. */
    public static function onServer(int $serverId, int $accountId): ?object
    {
        return DB::table('player')->where('lobby_server_id', $serverId)->where('account_id', $accountId)->first(['id']);
    }

    /** When this player's replays last changed, in UTC, or null for a player not counted since #793. */
    public static function workedOut(object $player): ?string
    {
        return Figures::workedOut(self::FIGURES, $player->lobby_server_id.':'.$player->account_id);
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
