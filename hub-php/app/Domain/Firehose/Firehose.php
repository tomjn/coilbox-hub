<?php

namespace App\Domain\Firehose;

use App\Domain\Profile\Author;
use App\Jobs\PostToDiscord;
use App\Support\Site;
use Illuminate\Support\Facades\DB;

/**
 * Posts to the Discord firehose channel set in `services.discord.firehose_webhook`.
 * Each post is queued to go after the database commits, so a submission that
 * fails posts nothing and a slow Discord never slows the hub.
 */
final class Firehose
{
    /** The left edge colour of each kind of post. */
    private const MAPS = 0x3BA55D;

    private const FACTS = 0x5865F2;

    private const REPLAYS = 0xEB459E;

    /** Discord's documented limit on an embed's description. */
    private const DESCRIPTION_LIMIT = 4096;

    /**
     * One post for one batch of maps.
     *
     * @param  list<array{name: string, slug: string, updated: bool, points: int}>  $maps
     */
    public static function maps(?string $userId, array $maps): void
    {
        if ($maps === []) {
            return;
        }
        $points = array_sum(array_column($maps, 'points'));
        $lines = array_map(
            fn (array $map) => '['.self::escape($map['name']).']('.Site::absolute('/map/'.rawurlencode($map['slug'])).')'.($map['updated'] ? ' (updated)' : ''),
            $maps,
        );
        self::post([
            'title' => 'New maps · '.count($maps),
            'url' => Site::absolute('/maps'),
            'description' => self::fit($lines, self::sender($userId, $points)),
            'color' => self::MAPS,
        ]);
    }

    public static function gameFacts(?string $userId, string $shortname, string $name, ?string $release, int $points): void
    {
        self::post([
            'title' => 'New game facts · '.$name.($release === null ? '' : ' '.$release),
            'url' => Site::absolute('/games/'.rawurlencode($shortname)),
            'description' => self::sender($userId, $points),
            'color' => self::FACTS,
        ]);
    }

    public static function replay(string $gameId): void
    {
        $replay = DB::table('replay')->where('game_id', $gameId)->first(['uploader', 'game', 'game_version', 'map']);
        if ($replay === null) {
            return;
        }
        $game = trim(($replay->game ?? '').' '.($replay->game_version ?? ''));
        self::post([
            'title' => 'New replay · '.($replay->map ?? 'unknown map'),
            'url' => Site::absolute('/replays/'.$gameId),
            'description' => ($game === '' ? '' : self::escape($game)."\n").self::sender($replay->uploader, 0),
            'color' => self::REPLAYS,
        ]);
    }

    /** @param  array<string, mixed>  $embed */
    private static function post(array $embed): void
    {
        if (! self::enabled()) {
            return;
        }
        $embed['timestamp'] = now('UTC')->toIso8601ZuluString();
        PostToDiscord::dispatch($embed)->afterCommit();
    }

    private static function enabled(): bool
    {
        return (string) config('services.discord.firehose_webhook') !== '';
    }

    /** "Sent by" and the account's name linked to its profile, with the points it earned when there are any. */
    private static function sender(?string $userId, int $points): string
    {
        $name = $userId === null ? null : DB::table('profile')->where('user_id', $userId)->value('display_name');
        $who = $name === null
            ? 'somebody without a profile'
            : '['.self::escape($name).']('.Site::absolute(Author::profileHref($userId, $name)).')';

        return 'Sent by '.$who.($points > 0 ? " +{$points}🏅" : '');
    }

    /**
     * The lines, then the last line, cut to fit Discord's limit with a count of
     * the lines left out.
     *
     * @param  list<string>  $lines
     */
    private static function fit(array $lines, string $last): string
    {
        $kept = [];
        $room = self::DESCRIPTION_LIMIT - mb_strlen($last) - 2;
        foreach ($lines as $i => $line) {
            $more = '… and '.(count($lines) - $i).' more';
            $left = count($lines) - $i - 1;
            $needs = mb_strlen($line) + 1 + ($left > 0 ? mb_strlen($more) + 1 : 0);
            if ($needs > $room) {
                $kept[] = $more;
                break;
            }
            $kept[] = $line;
            $room -= mb_strlen($line) + 1;
        }

        return implode("\n", $kept)."\n\n".$last;
    }

    /** Stops a name formatting the post or breaking a link. */
    private static function escape(string $text): string
    {
        return addcslashes($text, '\\*_~`|[]()<>#');
    }
}
