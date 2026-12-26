<?php

namespace App\Domain\Account;

use App\Domain\Gallery\Items;
use Illuminate\Support\Facades\DB;

/**
 * Deletes an account's items, reports on them, its profile and capabilities,
 * and takes its id off the rows it only touched. These tables have no foreign
 * key to `auth_user`, so nothing else does it.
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
