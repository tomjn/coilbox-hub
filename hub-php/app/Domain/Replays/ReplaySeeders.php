<?php

namespace App\Domain\Replays;

use App\Supabase\Local\Values;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * The people a moderator has allowed to send replays of matches they did not
 * play or watch. Moderators may without the grant.
 */
final class ReplaySeeders
{
    public static function has(?string $userId): bool
    {
        return $userId !== null && DB::table('replay_seeder')->where('user_id', $userId)->exists();
    }

    /** False when the user already holds the grant. */
    public static function grant(string $userId, string $grantedBy): bool
    {
        try {
            return DB::table('replay_seeder')->insert([
                'user_id' => $userId, 'granted_by' => $grantedBy, 'granted_at' => Values::now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    /** False when the user held no grant. Their autohost keys go with it. */
    public static function revoke(string $userId): bool
    {
        // The grant goes first, so a key made meanwhile finds no grant to attach to.
        return DB::transaction(function () use ($userId) {
            $held = DB::table('replay_seeder')->where('user_id', $userId)->delete() > 0;
            AutohostKeys::revokeAllFor($userId);

            return $held;
        });
    }

    /** @return list<array{user_id: string, granted_by: string, granted_at: string}> */
    public static function all(): array
    {
        return DB::table('replay_seeder')->orderByDesc('granted_at')->orderBy('user_id')->get()
            ->map(fn ($row) => ['user_id' => $row->user_id, 'granted_by' => $row->granted_by, 'granted_at' => $row->granted_at])
            ->all();
    }
}
