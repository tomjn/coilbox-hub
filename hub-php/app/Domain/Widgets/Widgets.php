<?php

namespace App\Domain\Widgets;

use App\Domain\Assets\StagedObjects;
use App\Domain\Gallery\Filters;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Widget listings (#710): single file LuaUI widgets their authors host, listed
 * by the address in the file's `@updateURL` header. The hub keeps what it saw
 * at the last fetch, never the file.
 */
final class Widgets
{
    /** The gallery's kind filter value for widgets. Not a container kind. */
    public const KIND = 'widget';

    /** Where the hub serves a widget's image, under the hash of its bytes so it can be cached for good. */
    public const IMAGE_PREFIX = '/assets/widgets/';

    public static function pagePath(string $id): string
    {
        return '/widget/'.rawurlencode($id);
    }

    /**
     * A listed widget's image bytes when its row names this hash, or null.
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
     * One listed widget, or null when there is none or it was taken down.
     *
     * @return array<string, mixed>|null
     */
    public static function find(string $id): ?array
    {
        $row = self::listed()->where('id', $id)->first();

        return $row === null ? null : self::shape([$row])[0];
    }

    /**
     * The listed widgets a gallery page shows for these filters, newest first,
     * or title order. Widgets have no map, tags or account, so any of those
     * filters leaves them out, as does a kind filter that does not name them.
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
        if ($filters->game !== null) {
            // A widget made for no particular game runs in any game, so it stays in (#720).
            // The second test reads every link, so a widget whose only game is hidden is not one for any game.
            $query->where(fn (Builder $q) => $q->whereIn('id', self::shownGames()
                ->where('g.shortname', $filters->game)->select('wg.widget_id'))
                ->orWhereNotIn('id', DB::table('widget_game')->select('widget_id')));
        }

        return self::shape(self::matching($query, $filters)->get()->all());
    }

    /** The author filter, search and sort of a gallery page, for widgets and skins. */
    public static function matching(Builder $query, Filters $filters): Builder
    {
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

        return $query;
    }

    /**
     * The newest listed widgets, for the landing page.
     *
     * @return list<array<string, mixed>>
     */
    public static function newest(int $limit): array
    {
        return self::shape(self::listed()->orderByDesc('created_at')->orderBy('id')->limit($limit)->get()->all());
    }

    /**
     * The shortnames of every game a listed widget is for, for the gallery's game chips.
     *
     * @return list<string>
     */
    public static function gameKeys(): array
    {
        return self::shownGames()
            ->join('widget as w', 'w.id', '=', 'wg.widget_id')->where('w.state', 'listed')
            ->distinct()->orderBy('g.shortname')->pluck('g.shortname')->map(fn ($s) => (string) $s)->all();
    }

    /** Whether any widget is listed, for the gallery's Kind chips. */
    public static function anyListed(): bool
    {
        return self::listed()->exists();
    }

    /**
     * The answer to `GET /api/v1/widgets/{id}`, which Coilbox reads to install from `source_url`.
     *
     * @param  array<string, mixed>  $widget  From {@see find()}.
     * @return array<string, mixed>
     */
    public static function api(array $widget): array
    {
        return [
            'id' => $widget['id'],
            'source_url' => $widget['source_url'],
            'title' => $widget['title'],
            'description' => $widget['description'],
            'author' => $widget['author'],
            'licence' => $widget['licence'],
            'games' => array_column($widget['games'], 'shortname'),
            'sha256' => $widget['sha256'],
            'size' => $widget['size'],
            'fetched_at' => $widget['fetched_at'],
        ];
    }

    /**
     * When fetches of a listing's address began failing, as the row holds it,
     * or null when the last one was good. An error older than the last good
     * fetch is history, not the state of the source.
     */
    public static function failingSince(object $row): ?string
    {
        if ($row->fetch_error === null || $row->fetch_error_at === null) {
            return null;
        }
        if ($row->fetched_at !== null && CarbonImmutable::parse((string) $row->fetch_error_at, 'UTC') < CarbonImmutable::parse((string) $row->fetched_at, 'UTC')) {
            return null;
        }

        return (string) $row->fetch_error_at;
    }

    private static function listed(): Builder
    {
        return DB::table('widget')->where('state', 'listed');
    }

    /** Widgets' games, without hidden ones. Their links are kept for when they are shown again. */
    private static function shownGames(): Builder
    {
        return DB::table('widget_game as wg')->join('game as g', 'g.id', '=', 'wg.game_id')->whereNull('g.hidden_at');
    }

    /**
     * @param  list<object>  $rows
     * @return list<array<string, mixed>>
     */
    private static function shape(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $games = [];
        $held = self::shownGames()
            ->whereIn('wg.widget_id', array_map(fn ($r) => $r->id, $rows))
            ->orderBy('g.shortname')->get(['wg.widget_id', 'g.shortname', 'g.display_name']);
        foreach ($held as $game) {
            $games[(string) $game->widget_id][] = [
                'shortname' => (string) $game->shortname,
                'name' => (string) ($game->display_name ?? $game->shortname),
            ];
        }
        $time = fn ($value) => $value === null ? null : CarbonImmutable::parse((string) $value, 'UTC')->utc()->format('Y-m-d\TH:i:s\Z');

        return array_map(fn ($row) => [
            'id' => (string) $row->id,
            'source_url' => (string) $row->source_url,
            'title' => (string) $row->title,
            'description' => $row->description,
            'author' => (string) $row->author,
            'licence' => $row->licence,
            'games' => $games[(string) $row->id] ?? [],
            'sha256' => $row->sha256,
            'size' => $row->size === null ? null : (int) $row->size,
            'fetched_at' => $time($row->fetched_at),
            'fetch_error' => $row->fetch_error,
            'unreachable_since' => $time(self::failingSince($row)),
            'image_url' => $row->image_path !== null && $row->image_hash !== null && $row->image_staged_tier === 'bucket'
                ? self::IMAGE_PREFIX.rawurlencode((string) $row->id).'/'.$row->image_hash : null,
            'owner_user_id' => $row->owner_user_id,
            'created_at' => $time($row->created_at),
        ], $rows);
    }
}
