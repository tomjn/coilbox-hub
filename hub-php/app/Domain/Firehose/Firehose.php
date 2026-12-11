<?php

namespace App\Domain\Firehose;

use App\Domain\Assets\AssetResolver;
use App\Domain\Profile\Author;
use App\Jobs\AddMinimapToPost;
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
     * One post for one batch of maps. A post about one map shows its minimap,
     * added later if Coilbox has not sent it yet. An embed has room for only
     * one large picture, so a batch shows none.
     *
     * @param  list<array{id: string, name: string, slug: string, updated: bool, points: int}>  $maps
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
        $one = count($maps) === 1;
        self::post([
            'title' => $one ? 'New map' : 'New maps · '.count($maps),
            'url' => Site::absolute('/maps'),
            'description' => self::fit($lines, self::sender($userId, $points)),
            'color' => self::MAPS,
        ], $one ? $maps[0]['id'] : null);
    }

    /** A map's minimap was approved, so a post that went out without it can show it now. */
    public static function minimapApproved(string $mapName): void
    {
        if (! self::enabled()) {
            return;
        }
        $mapId = DB::table('map')->where('map_name', $mapName)->value('id');
        if ($mapId !== null) {
            // After the commit, so the edit reads the approved picture.
            AddMinimapToPost::dispatch((string) $mapId)->afterCommit();
        }
    }

    /**
     * Keeps a post that went out without its minimap, to edit when the minimap
     * is approved. The minimap is looked for again after the row is written, in
     * case it was approved while the post was going out and found no row.
     *
     * @param  array<string, mixed>  $embed  the embed as sent
     */
    public static function awaitMinimap(string $mapId, string $messageId, array $embed): void
    {
        DB::table('firehose_map_post')->upsert([[
            'map_id' => $mapId, 'message_id' => $messageId, 'embed' => json_encode($embed, JSON_THROW_ON_ERROR),
            'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]], ['map_id'], ['message_id', 'embed', 'created_at']);
        if (self::minimapUrl($mapId) !== null) {
            AddMinimapToPost::dispatch($mapId);
        }
    }

    /** The address of a map's minimap when the public may see it, else null. */
    public static function minimapUrl(string $mapId): ?string
    {
        $mapName = DB::table('map')->where('id', $mapId)->value('map_name');
        if ($mapName === null) {
            return null;
        }
        $identity = AssetResolver::map((string) $mapName);
        $row = AssetResolver::servable(AssetResolver::fetchHeldAssets([$identity]), $identity);

        return $row === null ? null : AssetResolver::assetTierUrl($row['tier'], $row['path']);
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
    private static function post(array $embed, ?string $mapId = null): void
    {
        if (! self::enabled()) {
            return;
        }
        $embed['timestamp'] = now('UTC')->toIso8601ZuluString();
        PostToDiscord::dispatch($embed, $mapId)->afterCommit();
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
