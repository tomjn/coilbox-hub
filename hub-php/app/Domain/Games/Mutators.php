<?php

namespace App\Domain\Games;

use App\Support\HubCache;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * The two reads that tie a mutator to its base game on the game page (#547).
 *
 * `game.base_game` is a shortname with no foreign key, because the base game
 * may not be on the hub. So the link back is a lookup that can come up empty,
 * and the page names the base game without a link when it does.
 *
 * Both reads keep to the games the viewer may see, so a hidden game is
 * neither listed as a mutator nor linked as a base game.
 *
 * A related game is `['shortname', 'title']`, the title being the display name
 * where one is held and the shortname otherwise.
 */
final class Mutators
{
    /** @param array<string, mixed> $row @return array{shortname: string, title: string} */
    private static function related(array $row): array
    {
        return ['shortname' => $row['shortname'], 'title' => Labels::gameTitle($row)];
    }

    /**
     * The base game as the hub holds it, or null when it is not there or
     * cannot be read.
     *
     * @return array{shortname: string, title: string}|null
     */
    public static function loadBaseGame(string $baseGame, ?Viewer $viewer = null): ?array
    {
        try {
            $row = ($viewer ?? Viewer::anyone())->games(DB::table('game as g'))
                ->where('g.shortname', $baseGame)->first(['g.shortname', 'g.display_name']);
        } catch (QueryException) {
            HubCache::doNotKeep();

            return null;
        }

        return $row === null ? null : self::related((array) $row);
    }

    /**
     * Every game built on this one, alphabetical by the title a reader sees,
     * with the shortname as the tiebreak. Empty when there are none or the
     * read fails.
     *
     * @return list<array{shortname: string, title: string}>
     */
    public static function loadMutators(string $shortname, ?Viewer $viewer = null): array
    {
        try {
            $rows = ($viewer ?? Viewer::anyone())->games(DB::table('game as g'))
                ->where('g.base_game', $shortname)->get(['g.shortname', 'g.display_name']);
        } catch (QueryException) {
            HubCache::doNotKeep();

            return [];
        }
        $games = $rows->map(fn ($row) => self::related((array) $row))->all();
        usort($games, fn (array $left, array $right) => Js::localeCompare($left['title'], $right['title'])
            ?: Js::localeCompare($left['shortname'], $right['shortname']));

        return $games;
    }
}
