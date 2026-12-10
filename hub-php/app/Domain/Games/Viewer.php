<?php

namespace App\Domain\Games;

use Illuminate\Database\Query\Builder;

/**
 * Who is looking at the game catalogue, and so which hidden games and
 * releases they may see (#990). These are the rules Postgres had as
 * `game_row_visible` and `game_version_visible`:
 *
 * - Anybody sees a game that is not hidden.
 * - A signed in owner also sees their own hidden game.
 * - A moderator who has entered their code sees every game.
 * - A release shows when neither it nor its game is hidden, or to the game's
 *   owner, or to a moderator.
 */
final class Viewer
{
    public function __construct(
        public readonly ?string $userId = null,
        public readonly bool $moderator = false,
    ) {}

    /** Somebody signed out, which is what every cached page is read as. */
    public static function anyone(): self
    {
        return new self;
    }

    /** Leaves out the games this viewer may not see. `$game` is the alias of `game`. */
    public function games(Builder $query, string $game = 'g'): Builder
    {
        if ($this->moderator) {
            return $query;
        }

        return $query->where(function (Builder $visible) use ($game) {
            $visible->whereNull($game.'.hidden_at');
            if ($this->userId !== null) {
                $visible->orWhere($game.'.owner_user_id', $this->userId);
            }
        });
    }

    /**
     * Leaves out the releases this viewer may not see. The query must join
     * the release's game as `$game`.
     */
    public function versions(Builder $query, string $game = 'g', string $version = 'v'): Builder
    {
        if ($this->moderator) {
            return $query;
        }

        return $query->where(function (Builder $visible) use ($game, $version) {
            $visible->where(fn (Builder $shown) => $shown->whereNull($game.'.hidden_at')->whereNull($version.'.hidden_at'));
            if ($this->userId !== null) {
                $visible->orWhere($game.'.owner_user_id', $this->userId);
            }
        });
    }

    /**
     * Leaves out the unit revisions this viewer may not see: those of a
     * hidden game or of a hidden release. The query must join the unit's game
     * as `$game` and the revision as `$revision`. A revision whose release
     * has no `game_version` row shows, as it did in Postgres.
     */
    public function revisions(Builder $query, string $game = 'g', string $revision = 'r'): Builder
    {
        if ($this->moderator) {
            return $query;
        }

        return $query->where(function (Builder $visible) use ($game, $revision) {
            $visible->where(fn (Builder $shown) => $shown->whereNull($game.'.hidden_at')->whereNotExists(
                fn (Builder $hidden) => $hidden->from('game_version as hv')->whereColumn('hv.game_id', $game.'.id')
                    ->whereColumn('hv.version', $revision.'.version')->whereNotNull('hv.hidden_at'),
            ));
            if ($this->userId !== null) {
                $visible->orWhere($game.'.owner_user_id', $this->userId);
            }
        });
    }
}
