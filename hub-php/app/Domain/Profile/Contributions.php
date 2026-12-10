<?php

namespace App\Domain\Profile;

use App\Data\Client;
use App\Data\Data;
use App\Domain\Gallery\Cards;
use App\Domain\Gallery\GalleryQuery;
use App\Domain\Gallery\Items;
use App\Domain\Games\GameArt;
use App\Domain\Games\Viewer;
use App\Domain\Maps\Authors;
use App\Domain\Maps\Browse;
use App\Domain\Maps\Listing;
use App\Support\HubCache;
use App\Support\TextOrder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What an account has given the hub, for `/profile/<id>`, from the Next app's
 * `lib/profile/contributions.ts` and `lib/profile/cached.ts`.
 *
 * Everything is a public reading, so it is cached. Maps go through the same
 * licence gate as the catalog, so a profile never lists a map the catalog
 * would hide. A failed read throws rather than showing a short count.
 */
final class Contributions
{
    /** Gallery cards shown on a profile, newest first. One row of the gallery's grid. */
    public const RECENT_ITEMS = 3;

    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /** A profile address's id, lower cased, or null when it is not a UUID. */
    public static function parseAccountId(string $raw): ?string
    {
        $id = strtolower($raw);

        return preg_match(self::UUID, $id) === 1 ? $id : null;
    }

    /** @return array<string, mixed>|null */
    public static function cached(string $userId): ?array
    {
        // v3 lists owned maps and games and carries gallery card data, including unit pictures. An older entry lacks them.
        return HubCache::remember('profile:v3:'.$userId, [HubCache::ITEMS, HubCache::MAPS, HubCache::GAMES, HubCache::ASSETS], HubCache::HOURS, function () use ($userId) {
            return self::load(Data::anon(), Data::admin(), $userId);
        });
    }

    /**
     * Null when the account has no display name, which is no public profile.
     *
     * @return array{name: string, maps: array{count: int, recent: list<array{slug: string, label: string}>}, pictures: array{count: int}, games: array{count: int, recent: list<array{shortname: string, label: string}>}, items: array{count: int, recent: list<array<string, mixed>>, cards: array<string, mixed>}}|null
     */
    public static function load(Client $anon, Client $admin, string $userId): ?array
    {
        $name = Author::displayName($anon, $userId);
        if ($name === null || $name === '') {
            return null;
        }

        $maps = self::ownedMaps($anon, $admin, $userId);
        $cards = $maps['recent'];

        // Approved only, as anybody may see them.
        $pictures = DB::table('asset')->where('uploaded_by', $userId)->where('moderation', 'approved')->count();

        // Read as anybody, so a hidden game stays off the public profile.
        $games = Viewer::anyone()->games(DB::table('game as g'))->where('g.owner_user_id', $userId)
            ->orderByDesc('g.created_at')->limit(GalleryQuery::PAGE_SIZE)
            ->select(['g.shortname', 'g.display_name', 'g.logo_path', 'g.logo_hash', 'g.logo_staged_tier'])
            ->selectRaw('count(*) over () as listing_total')->get()->map(fn (object $row) => (array) $row)->all();

        $items = Items::live()->where('item.author_id', $userId)->select(Items::summaryColumns())
            ->selectRaw('count(*) over () as listing_total')->orderByDesc('item.created_at')->orderBy('item.id')
            ->limit(self::RECENT_ITEMS)->get()->all();
        $recentItems = array_map(Items::row(...), $items);

        return [
            'name' => $name,
            'maps' => [
                'count' => $maps['count'],
                'recent' => $cards,
                'pictures' => Listing::pictures($cards),
            ],
            'pictures' => ['count' => $pictures],
            'games' => [
                'count' => $games === [] ? 0 : (int) $games[0]['listing_total'],
                'recent' => array_map(fn ($row) => ['shortname' => $row['shortname'], 'label' => $row['display_name'] ?? $row['shortname'], 'logo' => GameArt::fromRow($row, 'logo')], $games),
            ],
            'items' => [
                'count' => $items === [] ? 0 : (int) $items[0]->listing_total,
                'recent' => $recentItems,
                'cards' => Cards::forPage($anon, $recentItems),
            ],
        ];
    }

    /**
     * The maps this account owns, as `can_edit_map` decides: each map a
     * moderator made theirs, and every map credited to an author they own.
     * A map owned both ways counts once. The newest come first.
     *
     * @return array{count: int, recent: list<array<string, mixed>>}
     */
    private static function ownedMaps(Client $anon, Client $admin, string $userId): array
    {
        $keys = self::ownedAuthorKeys($anon, $admin, $userId);
        $query = DB::table('map as m')->where('m.listed', true)->where(function (Builder $owned) use ($userId, $keys) {
            $owned->where('m.owner_user_id', $userId);
            foreach ($keys as $key) {
                $owned->orWhere(fn (Builder $credited) => Browse::creditedTo($credited, $key));
            }
        });
        $rows = TextOrder::orderBy($query->orderByDesc('m.created_at'), 'm.map_name')
            ->select(array_map(fn (string $column) => 'm.'.$column, Browse::CARD_COLUMNS))
            ->selectRaw('count(*) over () as listing_total')
            ->limit(GalleryQuery::PAGE_SIZE)->get()->all();

        return ['count' => $rows === [] ? 0 : (int) $rows[0]->listing_total, 'recent' => Browse::cards($rows)];
    }

    /**
     * The author keys this account owns, after any merge, so they match the
     * keys maps credit. Read with the secret key, since a browser
     * cannot read `author_owner`.
     *
     * @return list<string>
     */
    private static function ownedAuthorKeys(Client $anon, Client $admin, string $userId): array
    {
        $keys = array_map(fn ($row) => (string) $row['key'], $admin->from('author_owner')->select('key')->eq('user_id', $userId)->get());
        if ($keys === []) {
            return [];
        }
        $aliases = [];
        foreach ($anon->from('author_alias')->select('from_key,to_key')->in('from_key', $keys)->get() as $alias) {
            $aliases[(string) $alias['from_key']] = (string) $alias['to_key'];
        }

        return array_values(array_unique(array_map(fn (string $key) => Authors::resolve($key, $aliases), $keys)));
    }
}
