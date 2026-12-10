<?php

namespace App\Domain\Replays;

use App\Auth\HubAccounts;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Keys that let a replay runner take work from the hub and send back its
 * results. Any signed in account may make them. A key works only while its
 * account is not banned. The hub keeps only its hash.
 */
final class RunnerKeys
{
    public const PREFIX = 'cbrn_';

    public static function isKey(string $token): bool
    {
        return str_starts_with($token, self::PREFIX);
    }

    /** The new key, shown once. */
    public static function create(string $userId, string $label): string
    {
        $key = self::PREFIX.Str::random(40);
        DB::table('runner_key')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $userId, 'label' => $label,
            'key_hash' => hash('sha256', $key), 'created_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);

        return $key;
    }

    /** False when the account has no such key. */
    public static function revoke(string $userId, string $id): bool
    {
        return DB::table('runner_key')->where('id', $id)->where('user_id', $userId)->delete() > 0;
    }

    public static function revokeAllFor(string $userId): void
    {
        DB::table('runner_key')->where('user_id', $userId)->delete();
    }

    /**
     * The key's row when it may take work now, and records that it was used.
     *
     * @return object{id: string, user_id: string, label: string}|null
     */
    public static function use(string $key): ?object
    {
        $row = DB::table('runner_key')->where('key_hash', hash('sha256', $key))->first(['id', 'user_id', 'label']);
        if ($row === null || ! HubAccounts::active($row->user_id)) {
            return null;
        }
        DB::table('runner_key')->where('id', $row->id)->update(['last_used_at' => now('UTC')->format('Y-m-d H:i:s.u')]);

        return $row;
    }

    /** @return list<array{id: string, label: string, created_at: string, last_used_at: ?string}> */
    public static function of(string $userId): array
    {
        return DB::table('runner_key')->where('user_id', $userId)->orderByDesc('created_at')->orderBy('id')
            ->get(['id', 'label', 'created_at', 'last_used_at'])
            ->map(fn ($row) => (array) $row)->all();
    }
}
