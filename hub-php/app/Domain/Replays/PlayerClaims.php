<?php

namespace App\Domain\Replays;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Claims on player pages, sent from Coilbox, and what a claimant hides
 * (#797). The hub cannot check a lobby sign in, so it takes Coilbox's word
 * that the hub user plays as the account. The first claim on an account is
 * approved at once and listed for moderators. A claim on an account somebody
 * else holds, or that somebody else is waiting for, or that a moderator took
 * from this user before, waits for a moderator on `/moderation/ownership`.
 *
 * Only the approved claim's settings count. Removing a claim, by its owner
 * or a moderator, brings back the page, its names and nothing else.
 */
final class PlayerClaims
{
    /** What {@see claim} answers, as the API sends it. */
    public const CLAIMED = 'claimed';

    public const WAITING = 'waiting';

    public const MESSAGES = [
        'saved' => 'Settings saved.',
        'removed' => 'The claim is removed.',
        'notRemoved' => 'The claim was not removed, because it changed hands. Reload the page to see who holds it.',
    ];

    /**
     * Claims the account for this hub user. Claiming again changes nothing,
     * and answers where the claim stands.
     *
     * @return self::CLAIMED|self::WAITING
     */
    public static function claim(string $userId, int $serverId, int $accountId): string
    {
        $name = DB::table('profile')->where('user_id', $userId)->value('display_name');

        return DB::transaction(function () use ($userId, $serverId, $accountId, $name) {
            // Every write to a server's claims locks its row first, so two
            // claims sent at once cannot both be approved.
            DB::table('lobby_server')->where('id', $serverId)->lockForUpdate()->first(['id']);
            $claims = self::onAccount($serverId, $accountId)->whereIn('state', ['open', 'approved'])->get(['user_id', 'state']);
            // A claim a moderator took away is not given back without one. Only the latest claim this user held counts, so a declined one changes nothing.
            $last = self::onAccount($serverId, $accountId)->where('user_id', $userId)->where('state', '<>', 'declined')->orderByDesc('id')->first(['state', 'decided_by']);
            $removed = $last !== null && $last->state === 'removed' && $last->decided_by !== $userId;
            if ($claims->contains(fn ($c) => $c->user_id === $userId && $c->state === 'approved')) {
                return self::CLAIMED;
            }
            if ($claims->contains(fn ($c) => $c->user_id === $userId)) {
                return self::WAITING;
            }
            $contested = $claims->isNotEmpty() || $removed;
            DB::table('player_claim')->insert([
                'lobby_server_id' => $serverId,
                'account_id' => $accountId,
                'user_id' => $userId,
                'requested_by_name' => is_string($name) && $name !== '' ? $name : 'Unknown',
                'state' => $contested ? 'open' : 'approved',
                'created_at' => self::now(),
            ]);

            return $contested ? self::WAITING : self::CLAIMED;
        });
    }

    /** The approved claim on this account, with its settings, or null when nobody holds it. */
    public static function of(int $serverId, int $accountId): ?object
    {
        return self::onAccount($serverId, $accountId)->where('state', 'approved')
            ->first(['id', 'user_id', 'requested_by_name', 'hide_page', 'hide_names', 'show_owner']);
    }

    /**
     * Leaves out players whose page is hidden, from a query that has the
     * `player` table, or anything with `lobby_server_id` and `account_id`,
     * under `$alias`. Every list of players uses it, so a hidden player
     * drops out of each the same way.
     */
    public static function leaveOutHidden(Builder $query, string $alias): Builder
    {
        return $query->whereNotExists(fn (Builder $q) => $q->from('player_claim as hidden_claim')
            ->whereColumn('hidden_claim.lobby_server_id', $alias.'.lobby_server_id')
            ->whereColumn('hidden_claim.account_id', $alias.'.account_id')
            ->where('hidden_claim.state', 'approved')->where('hidden_claim.hide_page', true));
    }

    /** Keeps the player's names, under `$alias`, that may be shown: all of them unless their claimant hid the old ones. */
    public static function shownNames(Builder $query, string $names, string $player): Builder
    {
        return $query->where(fn (Builder $w) => $w->whereColumn($names.'.name', $player.'.name')
            ->orWhereNotExists(fn (Builder $q) => $q->from('player_claim as names_claim')
                ->whereColumn('names_claim.lobby_server_id', $player.'.lobby_server_id')
                ->whereColumn('names_claim.account_id', $player.'.account_id')
                ->where('names_claim.state', 'approved')->where('names_claim.hide_names', true)));
    }

    /**
     * The claimant's choices. False when this user holds no approved claim
     * on the account.
     *
     * @param  array{hide_page: bool, hide_names: bool, show_owner: bool}  $settings
     */
    public static function save(string $userId, int $serverId, int $accountId, array $settings): bool
    {
        return DB::transaction(function () use ($userId, $serverId, $accountId, $settings) {
            // Under the server's lock, so a moderator cannot move the claim between the check and the write.
            DB::table('lobby_server')->where('id', $serverId)->lockForUpdate()->first(['id']);
            $held = fn () => self::onAccount($serverId, $accountId)->where('state', 'approved')->where('user_id', $userId);
            if (! $held()->exists()) {
                return false;
            }
            // Not the update's row count, which MariaDB gives as 0 when the settings did not change.
            $held()->update(['hide_page' => $settings['hide_page'], 'hide_names' => $settings['hide_names'], 'show_owner' => $settings['show_owner']]);

            return true;
        });
    }

    /**
     * Removes the approved claim. The caller has checked `$by` is its owner
     * or a moderator. `$holder` limits it to that account's claim, for an
     * owner, so a claim a moderator moved since the check is left alone.
     * Claims waiting for a moderator stay waiting. False when nothing was removed.
     */
    public static function remove(string $by, int $serverId, int $accountId, ?string $holder = null): bool
    {
        return DB::transaction(function () use ($by, $serverId, $accountId, $holder) {
            DB::table('lobby_server')->where('id', $serverId)->lockForUpdate()->first(['id']);
            $claim = self::onAccount($serverId, $accountId)->where('state', 'approved')
                ->when($holder !== null, fn ($q) => $q->where('user_id', $holder));

            return $claim->update(['state' => 'removed', 'decided_by' => $by, 'decided_at' => self::now()]) > 0;
        });
    }

    /**
     * The claims in one state, or in any of several states, oldest first, for the ownership page. `open`
     * is the waiting ones, `approved` every claim that stands, the first ones
     * included. `holder_user_id` is who holds the account now.
     *
     * @return list<array{id: int, label: string, slug: ?string, server_id: int, account_id: int, name: ?string, user_id: string, holder_user_id: ?string, requested_by_name: string, state: string, created_at: string, decided_by: ?string, decided_at: ?string}>
     */
    public static function requests(string|array $state, ?int $latest = null): array
    {
        $query = DB::table('player_claim as c')->join('lobby_server as s', 's.id', '=', 'c.lobby_server_id')
            ->leftJoin('player as p', fn ($j) => $j->on('p.lobby_server_id', '=', 'c.lobby_server_id')->on('p.account_id', '=', 'c.account_id'))
            ->leftJoin('player_claim as h', fn ($j) => $j->on('h.lobby_server_id', '=', 'c.lobby_server_id')->on('h.account_id', '=', 'c.account_id')
                ->where('h.state', '=', 'approved'))
            ->whereIn('c.state', (array) $state);
        $latest === null
            ? $query->orderBy('c.created_at')->orderBy('c.id')
            : $query->whereNotNull('c.decided_at')->orderByDesc('c.decided_at')->orderByDesc('c.id')->limit($latest);

        return $query
            ->get(['c.id', 'c.lobby_server_id', 'c.account_id', 's.label', 's.slug', 'p.name', 'c.user_id', 'h.user_id as holder', 'c.requested_by_name', 'c.state', 'c.created_at', 'c.decided_by', 'c.decided_at'])
            ->map(fn ($r) => [
                'id' => (int) $r->id,
                'server_id' => (int) $r->lobby_server_id,
                'account_id' => (int) $r->account_id,
                'label' => (string) $r->label,
                'slug' => $r->slug === null ? null : (string) $r->slug,
                'name' => $r->name === null ? null : (string) $r->name,
                'user_id' => (string) $r->user_id,
                'holder_user_id' => $r->holder === null ? null : (string) $r->holder,
                'requested_by_name' => (string) $r->requested_by_name,
                'state' => (string) $r->state,
                'created_at' => CarbonImmutable::parse((string) $r->created_at, 'UTC')->utc()->format('Y-m-d\TH:i:s\Z'),
                'decided_by' => $r->decided_by === null ? null : (string) $r->decided_by,
                'decided_at' => $r->decided_at === null ? null : CarbonImmutable::parse((string) $r->decided_at, 'UTC')->utc()->format('Y-m-d\TH:i:s.u\Z'),
            ])->all();
    }

    /**
     * A moderator's answer to a waiting claim. The caller has checked they
     * are one. Approving removes the claim that stood, with its settings, in
     * the same transaction. False when there was no waiting claim with that id.
     */
    public static function decide(string $moderatorId, int $id, bool $approve): bool
    {
        $serverId = DB::table('player_claim')->where('id', $id)->value('lobby_server_id');
        if ($serverId === null) {
            return false;
        }

        return DB::transaction(function () use ($moderatorId, $id, $approve, $serverId) {
            DB::table('lobby_server')->where('id', $serverId)->lockForUpdate()->first(['id']);
            $claim = DB::table('player_claim')->where('id', $id)->where('state', 'open')->first(['lobby_server_id', 'account_id']);
            if ($claim === null) {
                return false;
            }
            $decided = ['decided_by' => $moderatorId, 'decided_at' => self::now()];
            if ($approve) {
                self::onAccount((int) $claim->lobby_server_id, (int) $claim->account_id)->where('state', 'approved')
                    ->update(['state' => 'removed'] + $decided);
            }
            DB::table('player_claim')->where('id', $id)->update(['state' => $approve ? 'approved' : 'declined'] + $decided);

            return true;
        });
    }

    /** Claims waiting for a moderator, for the count on the moderation bar. */
    public static function waiting(): int
    {
        return DB::table('player_claim')->where('state', 'open')->count();
    }

    private static function onAccount(int $serverId, int $accountId): Builder
    {
        return DB::table('player_claim')->where('lobby_server_id', $serverId)->where('account_id', $accountId);
    }

    private static function now(): string
    {
        return CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
    }
}
