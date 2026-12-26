<?php

namespace App\Domain\Mirrors;

use App\Domain\Account\Caller;
use App\Domain\Moderation\Access;
use App\Support\Dates;
use App\Support\HubCache;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Listing, adding, removing and switching on the hub's mirrors from the
 * moderation page. Only a signed in moderator may, and each method checks
 * that itself (#993). Any change marks the catalogue stale, and the next
 * catalogue request signs a new one, so mirrors learn of it on their next
 * sync.
 */
final class Registry
{
    private const MESSAGES = [
        'added' => 'Added. It gets no downloads until its first report passes the hub\'s check.',
        'removed' => 'Removed. Mirrors drop it from the catalogue on their next sync.',
        'switched_off' => 'Uploads went through this mirror, so the hub keeps its record and switched it off instead. It gets no downloads or uploads.',
        'switched_on' => 'Switched on. It gets no downloads until its next report passes the hub\'s check.',
        'not_allowed' => 'You cannot change mirrors.',
        'not_found' => 'That mirror no longer exists.',
        'bad_id' => 'The ID can only use lowercase letters, digits and hyphens, and must start with a letter or digit. At most 64 characters.',
        'bad_name' => 'The name must be between 1 and 128 characters.',
        'bad_url' => 'The address must start with https:// and have no query string or # part.',
        'bad_key' => 'The public key must be the 43 character key the mirror\'s keygen printed.',
        'id_taken' => 'Another mirror already has that ID.',
        'key_taken' => 'A mirror with that public key is already on the hub.',
    ];

    /** The page's data, or null when it could not be read or the visitor does not moderate. */
    public static function list(Caller $client): ?array
    {
        try {
            return self::mirrors($client);
        } catch (QueryException) {
            return null;
        }
    }

    /** @return array{ok: bool, message: string} */
    public static function add(Caller $client, string $id, string $name, string $baseUrl, string $publicKey): array
    {
        // The table wants no trailing slash. A pasted address often has one.
        return self::answer(fn () => self::addMirror($client, trim($id), trim($name), rtrim(trim($baseUrl), '/'), trim($publicKey)),
            'added', 'It could not be added just now. Try again.');
    }

    /** @return array{ok: bool, message: string} */
    public static function remove(Caller $client, string $id): array
    {
        return self::answer(fn () => self::removeMirror($client, $id), ['removed', 'switched_off'], 'It could not be removed just now. Try again.');
    }

    /** @return array{ok: bool, message: string} */
    public static function enable(Caller $client, string $id): array
    {
        return self::answer(fn () => self::enableMirror($client, $id), 'switched_on', 'It could not be switched on just now. Try again.');
    }

    /**
     * Every mirror with its health, for moderators only. Null for anybody
     * else. Was `moderation_mirrors`.
     *
     * @return array{seq: int|null, mirrors: list<array<string, mixed>>}|null
     */
    public static function mirrors(?Caller $client): ?array
    {
        if (! self::moderates($client)) {
            return null;
        }
        $copies = DB::table('archive_mirror')->groupBy('mirror_id')->selectRaw('mirror_id, count(*) as n')->pluck('n', 'mirror_id')->all();
        $uploads = DB::table('archive')->whereNotNull('upload_mirror_id')->groupBy('upload_mirror_id')
            ->selectRaw('upload_mirror_id, count(*) as n')->pluck('n', 'upload_mirror_id')->all();
        $ts = fn ($value) => Dates::stored($value);
        $mirrors = DB::table('mirror')->orderBy('created_at')->orderBy('id')->get()->map(fn ($m) => [
            'id' => $m->id,
            'name' => $m->name,
            'base_url' => $m->base_url,
            'public_key' => $m->public_key,
            'enabled' => (bool) $m->enabled,
            'healthy' => (bool) $m->healthy,
            'last_report_at' => $ts($m->last_report_at),
            'last_check_at' => $ts($m->last_check_at),
            'last_catalogue_seq' => $m->last_catalogue_seq === null ? null : (int) $m->last_catalogue_seq,
            'created_at' => $ts($m->created_at),
            'copies' => (int) ($copies[$m->id] ?? 0),
            'uploads' => (int) ($uploads[$m->id] ?? 0),
        ])->all();

        $seq = DB::table('catalogue_state')->where('id', true)->value('seq');

        return ['seq' => $seq === null ? null : (int) $seq, 'mirrors' => $mirrors];
    }

    /** Adds a mirror for a moderator. Answers `added` or why not. */
    public static function addMirror(?Caller $client, string $id, string $name, string $url, string $key): string
    {
        $id = trim($id, ' ');
        $name = trim($name, ' ');
        $url = trim($url, ' ');
        $key = trim($key, ' ');
        if (! self::moderates($client)) {
            return 'not_allowed';
        }
        if (preg_match('/\A[a-z0-9][a-z0-9-]{0,63}\z/', $id) !== 1) {
            return 'bad_id';
        }
        $length = mb_strlen($name);
        if ($length < 1 || $length > 128) {
            return 'bad_name';
        }
        if (preg_match('~\Ahttps://[^/?#\s]+(/[^?#\s]*)?\z~u', $url) !== 1 || str_ends_with($url, '/')) {
            return 'bad_url';
        }
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/', $key) !== 1) {
            return 'bad_key';
        }

        return DB::transaction(function () use ($id, $name, $url, $key) {
            // No unique index holds the key, so this locks every mirror. MariaDB
            // rolls back one of two requests at once, and its retry sees the other's key.
            $mirrors = DB::table('mirror')->lockForUpdate()->pluck('public_key', 'id');
            if ($mirrors->has($id)) {
                return 'id_taken';
            }
            if ($mirrors->containsStrict($key)) {
                return 'key_taken';
            }
            DB::table('mirror')->insert([
                'id' => $id, 'name' => $name, 'base_url' => $url, 'public_key' => $key,
                'enabled' => true, 'healthy' => false, 'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);
            CatalogueChanges::bump();

            return 'added';
        }, 3);
    }

    /**
     * Removes a mirror for a moderator. A mirror uploads went through stays
     * as a row, switched off, because each of those archives names it.
     */
    public static function removeMirror(?Caller $client, string $id): string
    {
        if (! self::moderates($client)) {
            return 'not_allowed';
        }

        return DB::transaction(function () use ($id) {
            $mirror = DB::table('mirror')->where('id', $id)->lockForUpdate()->first();
            if ($mirror === null) {
                return 'not_found';
            }
            if (DB::table('archive')->where('upload_mirror_id', $id)->exists()) {
                DB::table('mirror')->where('id', $id)->update(['enabled' => false]);
                CatalogueChanges::bump((bool) $mirror->enabled ? 1 : 0);

                return 'switched_off';
            }
            DB::table('archive_mirror')->where('mirror_id', $id)->delete();
            DB::table('mirror')->where('id', $id)->delete();
            CatalogueChanges::bump();

            return 'removed';
        });
    }

    /** Switches a mirror on for a moderator. It stays unhealthy until its next report passes the hub's check. */
    public static function enableMirror(?Caller $client, string $id): string
    {
        if (! self::moderates($client)) {
            return 'not_allowed';
        }

        return DB::transaction(function () use ($id) {
            $mirror = DB::table('mirror')->where('id', $id)->lockForUpdate()->first();
            if ($mirror === null) {
                return 'not_found';
            }
            DB::table('mirror')->where('id', $id)->update(['enabled' => true, 'healthy' => false]);
            CatalogueChanges::bump((bool) $mirror->enabled ? 0 : 1);

            return 'switched_on';
        });
    }

    /** A signed in visitor who moderates now, with their second factor if they have one. */
    private static function moderates(?Caller $client): bool
    {
        return $client?->userId() !== null && Access::isModerator($client);
    }

    /**
     * One status word for a mirror, from what its reports have shown.
     *
     * @return array{label: string, tone: string}
     */
    public static function health(array $mirror): array
    {
        if (! ($mirror['enabled'] ?? false)) {
            return ['label' => 'Switched off', 'tone' => 'off'];
        }
        if (($mirror['last_report_at'] ?? null) === null) {
            return ['label' => 'Waiting for its first report', 'tone' => 'waiting'];
        }

        return ($mirror['healthy'] ?? false)
            ? ['label' => 'Healthy', 'tone' => 'good']
            : ['label' => 'Failed its last check', 'tone' => 'bad'];
    }

    /**
     * @param  string|list<string>  $success  The outcomes that count as done.
     * @return array{ok: bool, message: string}
     */
    private static function answer(\Closure $change, string|array $success, string $failed): array
    {
        try {
            $outcome = $change();
        } catch (QueryException) {
            $outcome = null;
        }
        $ok = in_array($outcome, (array) $success, true);

        if ($ok) {
            // Map and game pages are cached and list the mirrors that hold each
            // download. Unit pages list none, so the narrower tag spares them.
            HubCache::invalidate([HubCache::MAPS, HubCache::DOWNLOADS]);
        }

        return [
            'ok' => $ok,
            'message' => is_string($outcome) && isset(self::MESSAGES[$outcome]) ? self::MESSAGES[$outcome] : $failed,
        ];
    }
}
