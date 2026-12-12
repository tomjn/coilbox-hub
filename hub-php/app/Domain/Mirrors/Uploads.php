<?php

namespace App\Domain\Mirrors;

use App\Domain\Account\Caller;
use App\Domain\Account\Capabilities;
use App\Domain\Engines\Engines;
use App\Domain\Engines\EngineUploaders;
use App\Domain\Replays\ReplayListing;
use App\Support\Bearer;
use App\Support\Site;
use App\Support\Values;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reserves an upload slot on a mirror and issues the token that lets Coilbox
 * use it. Only a signed in account reaches {@see begin()} and
 * {@see reservation()}, through {@see start()} and {@see status()}, which
 * take the account from its bearer token.
 */
final class Uploads
{
    /** A cap on the JSON facts in a request. It is not a limit on archive size. */
    public const MAX_BODY_BYTES = 16384;

    private const UUID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /** @return array{status: int, body: array<string, mixed>} */
    public static function start(Bearer $auth, string $raw): array
    {
        $decoded = json_decode($raw, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            return self::fail(400, 'The request body must be JSON.', 'bad_request');
        }
        // Engine uploads are refused before the facts are checked, so someone without the grant learns that first.
        if (is_array($decoded) && ($decoded['kind'] ?? null) === 'engine' && ! self::isModerator($auth->caller) && ! EngineUploaders::has($auth->userId)) {
            return self::notEngineUploader();
        }
        $facts = UploadFacts::parse($decoded);
        if (is_string($facts)) {
            return self::fail(400, $facts, 'bad_request');
        }

        $keys = HubKeys::fromConfig();
        if ($keys === null) {
            return self::fail(503, 'Uploads are not set up on this hub yet.', 'not_configured');
        }

        try {
            $result = self::begin($auth->userId, self::isModerator($auth->caller), $facts, (int) config('hub.mirrors.reservation'));

            $outcome = $result['outcome'];
            if ($outcome === 'created' || $outcome === 'reissued') {
                return self::issued($result, $facts, $keys, $outcome === 'created' ? 201 : 200);
            }
            if ($outcome === 'refused') {
                return self::refused($result, $facts);
            }
        } catch (QueryException) {
            // Falls through to the same answer as an outcome the hub does not know.
        }

        return self::fail(503, 'Uploads are unavailable just now.', 'unavailable');
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public static function status(Bearer $auth, string $id): array
    {
        if (preg_match(self::UUID, $id) !== 1) {
            return ['status' => 404, 'body' => ['error' => 'No such upload.']];
        }

        try {
            $row = self::reservation($auth->userId, strtolower($id), (int) config('hub.mirrors.reservation'));
        } catch (QueryException) {
            return ['status' => 503, 'body' => ['error' => 'Uploads are unavailable just now.']];
        }

        if (! is_array($row)) {
            return ['status' => 404, 'body' => ['error' => 'No such upload.']];
        }

        return ['status' => 200, 'body' => ['upload' => [
            'id' => $row['id'],
            'state' => $row['state'],
            'filename' => $row['filename'],
            'kind' => $row['kind'],
            'reserved_until' => $row['reserved_until'],
        ]]];
    }

    /** Asked as the caller, because the second factor rule depends on their session. */
    private static function isModerator(Caller $client): bool
    {
        return Capabilities::isModerator($client);
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $facts
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function issued(array $result, array $facts, HubKeys $keys, int $status): array
    {
        $base = rtrim((string) $result['base_url'], '/');
        $startBy = Carbon::now()->getTimestamp() + (int) config('hub.mirrors.token_window');
        $token = UploadToken::issue(
            (string) $result['mirror_id'],
            (string) $result['id'],
            $facts['sha256'],
            $facts['size'],
            $facts['filename'],
            $facts['kind'],
            $startBy,
            $keys->secretKey(),
        );

        return ['status' => $status, 'body' => ['upload' => [
            'id' => $result['id'],
            'state' => 'uploading',
            'mirror' => $result['mirror_id'],
            'upload_url' => $base.'/upload.php',
            'limits_url' => $base.'/limits.php',
            'token' => $token,
            'start_by' => $startBy,
            'reserved_until' => $result['reserved_until'],
        ]]];
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private static function notEngineUploader(): array
    {
        return self::fail(403, "You can't upload engines. Ask a moderator for the engine uploader grant.", 'not_engine_uploader');
    }

    /**
     * @param  array<string, mixed>  $result
     * @param  array<string, mixed>  $facts
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function refused(array $result, array $facts): array
    {
        $reason = $result['reason'] ?? null;

        if ($reason === 'unknown_game') {
            return self::fail(422, 'The hub does not know a game called "'.$facts['shortname'].'".', 'unknown_game');
        }
        if ($reason === 'unknown_map') {
            return self::fail(422, 'The hub has no facts for the map "'.$facts['internal_name'].'". Send the map to the hub first.', 'unknown_map');
        }
        if ($reason === 'not_owner') {
            return self::fail(403, 'You do not own the game "'.$facts['shortname'].'".', 'not_owner');
        }
        if ($reason === 'no_mirror') {
            return self::fail(503, 'No mirror can take an upload just now.', 'no_mirror');
        }
        if ($reason === 'not_engine_uploader') {
            return self::notEngineUploader();
        }
        if ($reason === 'no_engine_mirror') {
            return self::fail(503, 'No mirror takes engines yet.', 'no_engine_mirror');
        }
        if ($reason === 'duplicate') {
            $existing = is_array($result['existing'] ?? null) ? $result['existing'] : [];

            return ['status' => 409, 'body' => [
                'error' => 'The hub already has this archive.',
                'reason' => 'duplicate',
                'duplicate' => [
                    'check' => $result['check'] ?? null,
                    'filename' => $existing['filename'] ?? null,
                    'kind' => $existing['kind'] ?? null,
                    'state' => $existing['state'] ?? null,
                    'url' => self::pageUrl($existing),
                ],
            ]];
        }

        return self::fail(503, 'Uploads are unavailable just now.', 'unavailable');
    }

    /**
     * The hub page of a listed archive, or null when it is not listed or has no page.
     *
     * @param  array<string, mixed>  $existing
     */
    private static function pageUrl(array $existing): ?string
    {
        if (($existing['state'] ?? null) !== 'listed') {
            return null;
        }

        if (($existing['kind'] ?? null) === 'game') {
            $shortname = $existing['shortname'] ?? null;

            return is_string($shortname) ? Site::absolute('/games/'.rawurlencode($shortname)) : null;
        }

        if (($existing['kind'] ?? null) === 'engine') {
            $version = $existing['version'] ?? null;
            $platform = $existing['platform'] ?? null;

            return is_string($version) && is_string($platform) ? Site::absolute(Engines::pagePath($version, $platform)) : null;
        }

        $name = $existing['internal_name'] ?? null;
        if (! is_string($name)) {
            return null;
        }
        $slug = DB::table('map')->where('map_name', $name)->value('slug');

        return is_string($slug) && $slug !== '' ? Site::absolute('/maps/'.rawurlencode($slug)) : null;
    }

    /**
     * Reserves an upload on a healthy mirror for `$user`, or answers why
     * not. Was `begin_archive_upload`.
     *
     * @param  array<string, mixed>  $facts  checked by {@see UploadFacts::parse()}
     * @return array<string, mixed>
     */
    public static function begin(?string $user, bool $moderator, array $facts, int $seconds): array
    {
        return DB::transaction(function () use ($user, $moderator, $facts, $seconds) {
            $now = now('UTC')->format('Y-m-d H:i:s.u');
            $until = CarbonImmutable::now('UTC')->addSeconds($seconds);
            $reservedUntil = $until->format('Y-m-d H:i:s.u');
            $epoch = (int) round((float) $until->format('U.u'));
            $fact = fn (string $key) => isset($facts[$key]) ? (string) $facts[$key] : null;
            $engine = $fact('kind') === 'engine';

            // Lapsed reservations free their hash, filename and name.
            CatalogueChanges::touch(DB::table('archive')->where('state', 'uploading')->where('reserved_until', '<', $now), ['state' => 'failed'], $now);

            // An engine comes from a moderator or someone a moderator has allowed, even when asking again for a token.
            if ($engine && ! $moderator && ! EngineUploaders::has($user)) {
                return ['outcome' => 'refused', 'reason' => 'not_engine_uploader'];
            }

            // Asking again for a token: the same uploader, the same facts, still reserved.
            $row = $user === null ? null : DB::table('archive')->where('uploader', $user)->where('state', 'uploading')
                ->where('sha256', $fact('sha256'))->where('filename', $fact('filename'))->where('kind', $fact('kind'))
                ->where('size', (int) ($facts['size'] ?? 0))->first();
            if ($row !== null) {
                $mirror = self::healthyMirror($row->upload_mirror_id, $engine) ?? self::healthyMirror(null, $engine);
                if ($mirror === null) {
                    return ['outcome' => 'refused', 'reason' => $engine ? 'no_engine_mirror' : 'no_mirror'];
                }
                CatalogueChanges::touch(DB::table('archive')->where('id', $row->id), ['reserved_until' => $reservedUntil, 'upload_mirror_id' => $mirror->id], $now);

                return ['id' => $row->id, 'outcome' => 'reissued', 'base_url' => $mirror->base_url, 'mirror_id' => $mirror->id, 'reserved_until' => $epoch];
            }

            // A game archive belongs to the game with exactly this shortname.
            $game = null;
            if ($fact('kind') === 'game') {
                $game = DB::table('game')->where('shortname', $fact('shortname'))->first(['id', 'owner_user_id']);
                if ($game === null) {
                    return ['outcome' => 'refused', 'reason' => 'unknown_game'];
                }
                if ($game->owner_user_id !== $user && ! $moderator) {
                    return ['outcome' => 'refused', 'reason' => 'not_owner'];
                }
            }
            // A map archive needs the map's facts first, because a map is listed only when it has a row.
            if ($fact('kind') === 'map' && ! DB::table('map')->where('map_name', $fact('internal_name'))->exists()) {
                return ['outcome' => 'refused', 'reason' => 'unknown_map'];
            }

            $duplicate = self::duplicate($facts);
            if ($duplicate !== null) {
                return ['outcome' => 'refused', 'reason' => 'duplicate'] + $duplicate;
            }

            $mirror = self::healthyMirror(null, $engine);
            if ($mirror === null) {
                return ['outcome' => 'refused', 'reason' => $engine ? 'no_engine_mirror' : 'no_mirror'];
            }

            $id = (string) Str::uuid();
            try {
                DB::transaction(fn () => DB::table('archive')->insert([
                    'id' => $id, 'sha256' => $fact('sha256'), 'filename' => $fact('filename'),
                    'filename_lower' => mb_strtolower((string) $fact('filename')), 'kind' => $fact('kind'),
                    'internal_name' => $fact('internal_name'), 'version' => $fact('version'), 'platform' => $fact('platform') ?? '', 'shortname' => $fact('shortname'),
                    'author' => $fact('author'), 'description' => $fact('description'), 'size' => (int) ($facts['size'] ?? 0),
                    'uploader' => $user, 'state' => 'uploading', 'game_id' => $game?->id, 'upload_mirror_id' => $mirror->id,
                    'reserved_until' => $reservedUntil, 'created_at' => $now, 'updated_at' => $now,
                ]));
            } catch (UniqueConstraintViolationException $e) {
                // Another upload took the name between the check and the insert.
                // The index that refused names the check: MariaDB names the key, SQLite its columns.
                preg_match("/for key '(?:archive\\.)?(\\w+)'|UNIQUE constraint failed: archive\\.(\\w+)/", $e->getMessage(), $m);
                $check = match (($m[1] ?? '') ?: ($m[2] ?? '')) {
                    'archive_sha256_idx', 'sha256' => 'sha256',
                    'archive_filename_idx', 'filename_lower' => 'filename',
                    default => 'name_version',
                };

                return ['outcome' => 'refused', 'reason' => 'duplicate'] + (self::duplicate($facts) ?? ['check' => $check, 'existing' => null]);
            }

            ReplayListing::holdersChanged((string) $fact('sha256'));

            return ['id' => $id, 'outcome' => 'created', 'base_url' => $mirror->base_url, 'mirror_id' => $mirror->id, 'reserved_until' => $epoch];
        });
    }

    /**
     * One of `$user`'s uploads, its reservation extended while it is still
     * uploading. Null for anybody else's. Was `archive_upload_status`.
     *
     * @return array{id: string, kind: string, state: string, filename: string, reserved_until: int|null}|null
     */
    public static function reservation(?string $user, string $id, int $seconds): ?array
    {
        return DB::transaction(function () use ($user, $id, $seconds) {
            $now = now('UTC')->format('Y-m-d H:i:s.u');
            CatalogueChanges::touch(
                DB::table('archive')->where('id', $id)->where('state', 'uploading')->where('reserved_until', '<', $now),
                ['state' => 'failed'], $now,
            );
            $row = $user === null ? null : DB::table('archive')->where('id', $id)->where('uploader', $user)->first();
            if ($row === null) {
                return null;
            }
            $reservedUntil = $row->reserved_until;
            if ($row->state === 'uploading') {
                $reservedUntil = CarbonImmutable::now('UTC')->addSeconds($seconds)->format('Y-m-d H:i:s.u');
                CatalogueChanges::touch(DB::table('archive')->where('id', $id), ['reserved_until' => $reservedUntil], $now);
            }

            return [
                'id' => $row->id, 'kind' => $row->kind, 'state' => $row->state, 'filename' => $row->filename,
                'reserved_until' => $reservedUntil === null ? null : (int) round((float) CatalogueChanges::epoch((string) $reservedUntil)),
            ];
        });
    }

    /** An enabled, healthy mirror, one that takes engines when `$engine`: this one when it qualifies, otherwise any at random. */
    private static function healthyMirror(?string $id, bool $engine): ?object
    {
        $query = DB::table('mirror')->where('enabled', true)->where('healthy', true);
        if ($engine) {
            $query->where('takes_engines', true);
        }
        if ($id !== null) {
            return $query->where('id', $id)->first();
        }
        $mirrors = $query->get()->all();

        return $mirrors === [] ? null : $mirrors[array_rand($mirrors)];
    }

    /**
     * The archive that has not failed and clashes with these facts, checked
     * by hash, then file name, then name and version. A removed engine keeps
     * only its hash, so a new build of the same version can replace it.
     *
     * @param  array<string, mixed>  $facts
     * @return array{check: string, existing: array<string, mixed>}|null
     */
    private static function duplicate(array $facts): ?array
    {
        $live = DB::table('archive')->where('state', '<>', 'failed');
        $named = (clone $live)->where(fn ($q) => $q->where('kind', '<>', 'engine')->orWhere('state', '<>', 'removed'));
        $checks = [
            'sha256' => (clone $live)->where('sha256', (string) ($facts['sha256'] ?? '')),
            'filename' => (clone $named)->where('filename_lower', mb_strtolower((string) ($facts['filename'] ?? ''))),
            'name_version' => (clone $named)->where('internal_name', (string) ($facts['internal_name'] ?? ''))
                ->where('version', (string) ($facts['version'] ?? ''))->where('platform', (string) ($facts['platform'] ?? '')),
        ];
        foreach ($checks as $check => $query) {
            $found = $query->first();
            if ($found !== null) {
                return ['check' => $check, 'existing' => Values::jsonbKeys([
                    'id' => $found->id, 'filename' => $found->filename, 'kind' => $found->kind, 'state' => $found->state,
                    'internal_name' => $found->internal_name, 'shortname' => $found->shortname,
                    'version' => $found->version, 'platform' => $found->platform,
                ])];
            }
        }

        return null;
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private static function fail(int $status, string $message, string $reason): array
    {
        return ['status' => $status, 'body' => ['error' => $message, 'reason' => $reason]];
    }
}
