<?php

namespace App\Domain\Replays;

use App\Auth\HubAccounts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Keys that let a server, such as a SPADS autohost, send replays for a
 * seeder's account (#751). A key works only while its account holds the
 * seeding grant and is not banned. The hub keeps only its hash.
 */
final class AutohostKeys
{
    public const PREFIX = 'cbah_';

    public static function isKey(string $token): bool
    {
        return str_starts_with($token, self::PREFIX);
    }

    /** The new key, shown once, or null when the account has no seeding grant. */
    public static function create(string $userId, string $label, string $createdBy): ?string
    {
        // Locks the grant, so a revoke cannot land between the check and the insert.
        return DB::transaction(function () use ($userId, $label, $createdBy) {
            if (DB::table('replay_seeder')->where('user_id', $userId)->lockForUpdate()->doesntExist()) {
                return null;
            }
            $key = self::PREFIX.Str::random(40);
            DB::table('autohost_key')->insert([
                'id' => (string) Str::uuid(), 'user_id' => $userId, 'label' => $label,
                'key_hash' => hash('sha256', $key), 'created_by' => $createdBy, 'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
            ]);

            return $key;
        });
    }

    /** False when there was no such key. */
    public static function revoke(string $id): bool
    {
        return DB::table('autohost_key')->where('id', $id)->delete() > 0;
    }

    public static function revokeAllFor(string $userId): void
    {
        DB::table('autohost_key')->where('user_id', $userId)->delete();
    }

    /**
     * The key's row when it may send replays now, and records that it was used.
     *
     * @return object{id: string, user_id: string, label: string}|null
     */
    public static function use(string $key): ?object
    {
        $row = DB::table('autohost_key')->where('key_hash', hash('sha256', $key))->first(['id', 'user_id', 'label']);
        if ($row === null || ! ReplaySeeders::has($row->user_id) || ! HubAccounts::active($row->user_id)) {
            return null;
        }
        DB::table('autohost_key')->where('id', $row->id)->update(['last_used_at' => now('UTC')->format('Y-m-d H:i:s.u')]);

        return $row;
    }

    /** @return list<array{id: string, user_id: string, label: string, created_by: string, created_at: string, last_used_at: ?string}> */
    public static function all(): array
    {
        return DB::table('autohost_key')->orderByDesc('created_at')->orderBy('id')
            ->get(['id', 'user_id', 'label', 'created_by', 'created_at', 'last_used_at'])
            ->map(fn ($row) => (array) $row)->all();
    }
}
