<?php

namespace App\Domain\Skins;

use App\Domain\Assets\StagedObjects;
use App\Domain\Gallery\Filters;
use App\Domain\Widgets\Widgets;
use App\Support\Site;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Skin listings (#974): Coilbox skins their authors publish as GitHub repos.
 * The hub keeps what the repo's `skin.json` said at the last fetch, never the
 * skin's files.
 */
final class Skins
{
    /** The gallery's kind filter value for skins. Not a container kind. */
    public const KIND = 'skin';

    /** Where the hub serves a skin's picture, under the hash of its bytes so it can be cached for good. */
    public const IMAGE_PREFIX = '/assets/skins/';

    public static function pagePath(string $id): string
    {
        return '/skin/'.rawurlencode($id);
    }

    /**
     * A listed skin's picture bytes when its row names this hash, or null.
     *
     * @return array{bytes: string, mime: string}|null
     */
    public static function image(string $id, string $hash): ?array
    {
        $row = self::listed()->where('id', $id)->where('image_hash', $hash)->where('image_staged_tier', 'bucket')->first(['image_path']);
        $bytes = $row === null ? null : StagedObjects::download((string) $row->image_path);
        // The bytes are written before the row, so a replacement mid upload is not served under the old hash.
        if ($bytes === null || hash('sha256', $bytes) !== $hash) {
            return null;
        }

        return ['bytes' => $bytes, 'mime' => str_ends_with((string) $row->image_path, '.png') ? 'image/png' : 'image/webp'];
    }

    /**
     * One listed skin, or null when there is none or it was taken down.
     *
     * @return array<string, mixed>|null
     */
    public static function find(string $id): ?array
    {
        $row = self::listed()->where('id', $id)->first();

        return $row === null ? null : self::shape($row);
    }

    /**
     * One removed skin, or null. Only a moderator may be shown it (#978).
     *
     * @return array<string, mixed>|null
     */
    public static function findRemoved(string $id): ?array
    {
        $row = DB::table('skin')->where('id', $id)->where('state', 'removed')->first();

        return $row === null ? null : self::shape($row);
    }

    /**
     * Whether the account may have the listing fetched again, see why a fetch
     * failed (#976) and change its picture (#977): its owner or a moderator.
     *
     * @param  array<string, mixed>  $skin  From {@see find()}.
     * @param  callable(): bool  $moderator
     */
    public static function mayManage(array $skin, ?string $userId, callable $moderator): bool
    {
        return $userId !== null && ($skin['owner_user_id'] === $userId || $moderator());
    }

    /**
     * The listed skins a gallery page shows for these filters, newest first, or
     * title order. A skin is for no particular game, so a game filter keeps it,
     * as it does a widget made for none. Skins have no map, tags or account, so
     * any of those filters leaves them out.
     *
     * @return list<array<string, mixed>>
     */
    public static function forGallery(Filters $filters): array
    {
        if (($filters->kind !== [] && ! in_array(self::KIND, $filters->kind, true))
            || $filters->map !== null || $filters->tag !== [] || $filters->account !== []) {
            return [];
        }
        $query = self::listed();
        if ($filters->author !== []) {
            $query->whereIn('author', $filters->author);
        }
        if ($filters->q !== null) {
            // LOWER on both sides, because MariaDB compares these columns case sensitively.
            $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($filters->q)).'%';
            $query->where(fn (Builder $q) => $q->whereRaw("LOWER(title) LIKE ? ESCAPE '!'", [$like])
                ->orWhereRaw("LOWER(description) LIKE ? ESCAPE '!'", [$like]));
        }
        $filters->sort === 'title'
            ? $query->orderBy('title')->orderBy('id')
            : $query->orderByDesc('created_at')->orderBy('id');

        return $query->get()->map(self::shape(...))->all();
    }

    /**
     * The newest listed skins, for the landing page.
     *
     * @return list<array<string, mixed>>
     */
    public static function newest(int $limit): array
    {
        return self::listed()->orderByDesc('created_at')->orderBy('id')->limit($limit)->get()->map(self::shape(...))->all();
    }

    /** Whether any skin is listed, for the gallery's Kind chips. */
    public static function anyListed(): bool
    {
        return self::listed()->exists();
    }

    /**
     * The answer to `GET /api/v1/skins/{id}`, as `docs/skin-listings.md` says.
     *
     * @param  array<string, mixed>  $skin  From {@see find()}.
     * @return array<string, mixed>
     */
    public static function api(array $skin): array
    {
        return [
            'id' => $skin['id'],
            'repo' => $skin['repo'],
            'title' => $skin['title'],
            'description' => $skin['description'],
            'author' => $skin['author'],
            'licence' => $skin['licence'],
            'image_url' => $skin['image_url'] === null ? null : Site::url().$skin['image_url'],
            'page_url' => Site::url().self::pagePath($skin['id']),
        ];
    }

    private static function listed(): Builder
    {
        return DB::table('skin')->where('state', 'listed');
    }

    /** @return array<string, mixed> */
    private static function shape(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'repo' => (string) $row->source_repo,
            'title' => (string) $row->title,
            'description' => $row->description,
            'author' => $row->author,
            'licence' => $row->licence,
            'created_at' => self::iso((string) $row->created_at),
            'image_url' => $row->image_path !== null && $row->image_hash !== null && $row->image_staged_tier === 'bucket'
                ? self::IMAGE_PREFIX.rawurlencode((string) $row->id).'/'.$row->image_hash : null,
            'owner_user_id' => $row->owner_user_id,
            'fetch_error' => $row->fetch_error,
            'failing_since' => ($since = Widgets::failingSince($row)) === null ? null : self::iso($since),
        ];
    }

    private static function iso(string $time): string
    {
        return CarbonImmutable::parse($time, 'UTC')->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
