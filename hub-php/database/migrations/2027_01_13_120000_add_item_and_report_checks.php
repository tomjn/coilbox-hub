<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The checks Postgres had on `item` and `report`, which `App\Data\ItemRules`
 * did in PHP until #991. Production's rows passed every one before this ran.
 *
 * Only MariaDB gets them. SQLite cannot add a check to a table it has made,
 * and the tests run on it, so `ItemWrites` and `Reports` check the same rules
 * before they write. The container checks stay in PHP, because they read the
 * JSON in ways the two databases do not share.
 */
return new class extends Migration
{
    /** Name => condition. */
    private const CHECKS = [
        'item' => [
            'item_kind_check' => "kind in ('preset', 'challenge', 'setup-pack', 'scenario', 'blueprint', 'mod-project', 'module')",
            'item_kind_version_check' => 'kind_version > 0',
            'item_title_check' => 'char_length(trim(title)) between 1 and 120',
            'item_description_check' => 'char_length(description) <= 2000',
        ],
        'report' => [
            'report_reason_check' => 'char_length(trim(reason)) between 1 and 1000',
            'report_kind_check' => "kind in ('crashes_engine', 'files_missing', 'download_wrong', 'wrong_map', 'other', 'skin')",
            'report_outcome_check' => "outcome in ('upheld', 'dismissed')",
            'report_one_target_check' => '(item_id is not null) + (map_id is not null) + (replay_id is not null) + (skin_id is not null) = 1',
            // A map report's kind says what is wrong with it. A skin report's is `skin`. Other reports have none.
            'report_kind_matches_target_check' => "(kind is not null and kind <> 'skin') = (map_id is not null) and (kind is not null and kind = 'skin') = (skin_id is not null)",
        ],
    ];

    public function up(): void
    {
        if (! self::mariadb()) {
            return;
        }
        DB::statement("alter table item alter description set default '', alter tags set default '[]'");
        foreach (self::CHECKS as $table => $checks) {
            foreach ($checks as $name => $condition) {
                DB::statement('alter table '.$table.' add constraint '.$name.' check ('.$condition.')');
            }
        }
    }

    public function down(): void
    {
        if (! self::mariadb()) {
            return;
        }
        foreach (self::CHECKS as $table => $checks) {
            foreach (array_keys($checks) as $name) {
                DB::statement('alter table '.$table.' drop constraint '.$name);
            }
        }
        DB::statement('alter table item alter description drop default, alter tags drop default');
    }

    private static function mariadb(): bool
    {
        return in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);
    }
};
