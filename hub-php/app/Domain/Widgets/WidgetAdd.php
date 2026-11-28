<?php

namespace App\Domain\Widgets;

use App\Domain\Games\GameArt;
use App\Domain\Games\RichText;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Adding a widget listing from its source address (#711), for the web form and
 * `POST /api/v1/widgets`. A refusal carries the HTTP status the API answers
 * with and, when another listing has the address, that listing.
 */
final class WidgetAdd
{
    /** The longest of each field, the same as a gallery item's title and description, and an author name. */
    public const MAX = ['title' => 120, 'description' => 2000, 'author' => 256, 'licence' => 256];

    /** As long as a map download address may be. */
    public const MAX_URL = 512;

    public function __construct(private readonly WidgetSource $source, private readonly WidgetAddress $address) {}

    /**
     * Checks the address and games, then fetches the file once. A gist page or
     * GitHub file page is swapped for the raw address, which `source_url` in
     * the answer holds.
     *
     * @param  mixed  $games  Game shortnames, or null for none.
     * @return array{ok: true, source_url: string, game_ids: list<string>, games: list<string>, fetch: array<string, mixed>}|array<string, mixed>
     */
    public function check(mixed $url, mixed $games): array
    {
        if (! is_string($url) || trim($url) === '') {
            return self::invalid('Give the widget\'s address as "source_url".');
        }
        $url = trim($url);
        if (strlen($url) > self::MAX_URL) {
            return self::tooLong();
        }
        if (! WidgetFile::isHttps($url)) {
            return self::refuse('not_https', 'The address must start with https://.');
        }
        $taken = self::taken($url);
        if ($taken !== null) {
            return $taken;
        }
        $picked = self::games($games);
        if (! $picked['ok']) {
            return $picked;
        }
        $found = $this->address->resolve($url);
        if (! $found['ok']) {
            return $found + ['status' => 422];
        }
        $resolved = $found['url'] !== $url;
        if ($resolved) {
            $url = $found['url'];
            if (strlen($url) > self::MAX_URL) {
                return self::tooLong();
            }
            $taken = self::taken($url);
            if ($taken !== null) {
                return $taken;
            }
        }
        $fetch = $this->source->check($url);
        if (! $fetch['ok']) {
            // The person gave another address, so say which one the refusal is about.
            if ($resolved) {
                $fetch['message'] = 'The hub read '.$url.'. '.$fetch['message'];
            }

            return $fetch + ['status' => 422];
        }

        return ['ok' => true, 'source_url' => $url, 'game_ids' => $picked['ids'], 'games' => $picked['shortnames'], 'fetch' => $fetch];
    }

    /**
     * The details, trimmed, with empty optional ones as null. All four by
     * default, or only the ones an owner may edit.
     *
     * @param  array<string, mixed>  $input
     * @param  list<string>|null  $fields  Keys of {@see MAX}.
     * @return array{ok: true, values: array{title: string, description: ?string, author: string, licence: ?string}}|array<string, mixed>
     */
    public static function details(array $input, ?array $fields = null): array
    {
        $values = [];
        foreach (array_intersect_key(self::MAX, array_flip($fields ?? array_keys(self::MAX))) as $field => $max) {
            $value = $input[$field] ?? null;
            if ($value !== null && ! is_string($value)) {
                return self::invalid('"'.$field.'" must be text.');
            }
            $value = $value === null ? '' : trim($value);
            if ($value === '' && in_array($field, ['title', 'author'], true)) {
                return self::invalid('Give the widget\'s '.$field.'.');
            }
            if (mb_strlen($value) > $max) {
                return self::invalid('The '.$field.' may be at most '.$max.' characters.');
            }
            $values[$field] = $value === '' ? null : $value;
        }

        return ['ok' => true, 'values' => $values];
    }

    /**
     * Writes the listing from a {@see check()} that passed.
     *
     * @param  array<string, mixed>  $checked
     * @param  array{title: string, description: ?string, author: string, licence: ?string}  $values
     * @return array{ok: true, id: string}|array<string, mixed>
     */
    public static function save(array $checked, array $values): array
    {
        $id = (string) Str::uuid();
        $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
        $fetch = $checked['fetch'];
        try {
            DB::transaction(function () use ($id, $now, $fetch, $checked, $values) {
                DB::table('widget')->insert($values + [
                    'id' => $id,
                    'source_url' => $checked['source_url'],
                    'source_key' => hash('sha256', $checked['source_url']),
                    // Adding a listing gives no ownership. The author asks for it (#713).
                    'owner_user_id' => null,
                    'state' => 'listed',
                    'sha256' => $fetch['sha256'],
                    'size' => $fetch['size'],
                    'etag' => $fetch['etag'],
                    'fetched_at' => $fetch['fetched_at'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                DB::table('widget_game')->insert(array_map(fn (string $game) => ['widget_id' => $id, 'game_id' => $game], $checked['game_ids']));
            });
        } catch (UniqueConstraintViolationException) {
            // Somebody added the same address since the check.
            return self::taken($checked['source_url']) ?? self::refuse('duplicate', 'Another listing already has that address.', 409);
        }

        return ['ok' => true, 'id' => $id];
    }

    /**
     * The games a person can pick, by name, with the logo and plain text
     * description the picker shows beside each.
     *
     * @return list<array{shortname: string, name: string, description: string, logo: ?string}>
     */
    public static function gameChoices(): array
    {
        return DB::table('game')->whereNull('hidden_at')->orderBy('shortname')
            ->get(['shortname', 'display_name', 'description', 'logo_path', 'logo_hash', 'logo_staged_tier'])
            ->map(fn ($g) => [
                'shortname' => (string) $g->shortname,
                'name' => (string) ($g->display_name ?? $g->shortname),
                'description' => $g->description === null ? '' : RichText::toPlainText((string) $g->description),
                'logo' => GameArt::fromRow((array) $g, 'logo'),
            ])
            ->sortBy(fn ($g) => mb_strtolower($g['name']))->values()->all();
    }

    /** The refusal when a listing, listed or removed, already has the address. */
    private static function taken(string $url): ?array
    {
        $row = DB::table('widget')->where('source_key', hash('sha256', $url))->first(['id', 'state']);
        if ($row === null) {
            return null;
        }
        if ($row->state !== 'listed') {
            return self::refuse('taken_down', 'A listing with that address was taken down, so it cannot be added again.', 409);
        }

        return self::refuse('duplicate', 'Another listing already has that address.', 409) + ['widget' => Widgets::find((string) $row->id)];
    }

    /**
     * The picked games' ids, or a refusal when the list names a game the hub
     * does not have. Most widgets run in any game, so none, or a missing list,
     * is a widget made for no particular game (#720).
     *
     * @return array{ok: true, ids: list<string>, shortnames: list<string>}|array<string, mixed>
     */
    public static function games(mixed $games): array
    {
        if ($games === null || $games === []) {
            return ['ok' => true, 'ids' => [], 'shortnames' => []];
        }
        if (! is_array($games) || ! array_is_list($games)) {
            return self::invalid('"games" must be a list of game shortnames.');
        }
        foreach ($games as $game) {
            if (! is_string($game) || $game === '') {
                return self::invalid('"games" must be a list of game shortnames.');
            }
        }
        $games = array_values(array_unique($games));
        $found = DB::table('game')->whereNull('hidden_at')->whereIn('shortname', $games)->pluck('id', 'shortname')->all();
        $missing = array_values(array_diff($games, array_map('strval', array_keys($found))));
        if ($missing !== []) {
            return self::refuse('unknown_game', 'The hub has no game called '.implode(', ', $missing).'.');
        }

        return ['ok' => true, 'ids' => array_map('strval', array_values($found)), 'shortnames' => $games];
    }

    /** @return array{ok: false, reason: string, message: string, status: int} */
    private static function refuse(string $reason, string $message, int $status = 422): array
    {
        return ['ok' => false, 'reason' => $reason, 'message' => $message, 'status' => $status];
    }

    /** @return array{ok: false, reason: string, message: string, status: int} */
    private static function tooLong(): array
    {
        return self::invalid('The address may be at most '.self::MAX_URL.' characters.');
    }

    /** @return array{ok: false, reason: string, message: string, status: int} */
    private static function invalid(string $message): array
    {
        return self::refuse('invalid', $message, 400);
    }
}
