<?php

namespace App\Domain\Account;

use App\Domain\Gallery\Items;
use Illuminate\Support\Facades\DB;

/**
 * What Postgres's foreign keys to `auth.users` did when an account was
 * deleted, for the tables they cannot reach in MariaDB: its items, reports
 * on them, its profile and capabilities go, and it is taken off the rows it
 * only touched.
 */
final class AccountRows
{
    public static function forget(string $userId): void
    {
        DB::transaction(function () use ($userId) {
            Items::forgetAuthor($userId);
            DB::table('profile')->where('user_id', $userId)->delete();
            DB::table('user_capability')->where('user_id', $userId)->delete();
            DB::table('user_capability')->where('granted_by', $userId)->update(['granted_by' => null]);
            DB::table('skin_decision')->where('actor', $userId)->update(['actor' => null]);
        });
    }
}
