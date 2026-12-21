<?php

namespace App\Domain\Maps;

use App\Support\Values;

/**
 * The map tables' columns and checks, for the code
 * that writes them with the query builder (#1010). MariaDB holds none of
 * these checks, so every insert and update of these tables asks
 * {@see violation()} first.
 *
 * Types are those of {@see Values}.
 */
final class MapTables
{
    /** @var array<string, array<string, string>> */
    public const COLUMNS = [
        'map' => [
            'id' => 'uuid', 'map_name' => 'text', 'slug' => 'text', 'display_name' => 'text', 'description' => 'text',
            'map_version' => 'text', 'archive_filename' => 'text', 'width_elmos' => 'int', 'height_elmos' => 'int',
            'world_height_min' => 'float', 'world_height_max' => 'float', 'min_wind' => 'float', 'max_wind' => 'float',
            'tidal_strength' => 'float', 'void_water' => 'bool', 'void_ground' => 'bool', 'water_coverage' => 'float',
            'appearance' => 'json', 'curated_tags' => 'json', 'source_hash' => 'text', 'source_archive' => 'text',
            'catalog_version' => 'int', 'facts_digest' => 'text', 'submitted_by' => 'uuid', 'seen_at' => 'ts',
            'created_at' => 'ts', 'updated_at' => 'ts', 'featured_at' => 'ts', 'featured_by' => 'uuid', 'owner_user_id' => 'uuid', 'listed' => 'bool',
        ],
        'map_point' => [
            'id' => 'int', 'map_id' => 'uuid', 'kind' => 'text', 'ordinal' => 'int', 'x' => 'float', 'z' => 'float', 'y' => 'float',
            'meta' => 'json',
        ],
        'map_author' => ['id' => 'int', 'map_id' => 'uuid', 'credit_index' => 'int', 'raw' => 'text', 'key' => 'text'],
        'author_name' => ['key' => 'text', 'name' => 'text', 'set_at' => 'ts'],
        'author_alias' => ['from_key' => 'text', 'to_key' => 'text', 'note' => 'text', 'set_by' => 'uuid', 'set_at' => 'ts'],
        'author_owner' => ['key' => 'text', 'user_id' => 'uuid', 'created_at' => 'ts'],
        'map_ownership_request' => [
            'id' => 'int', 'map_id' => 'uuid', 'author_key' => 'text', 'requested_by' => 'uuid', 'requested_by_name' => 'text',
            'note' => 'text', 'state' => 'text', 'decided_by' => 'uuid', 'decided_at' => 'ts', 'created_at' => 'ts',
        ],
        'map_download_source' => [
            'id' => 'int', 'map_id' => 'uuid', 'kind' => 'text', 'value' => 'text', 'asset' => 'text', 'filename' => 'text',
            'sort_order' => 'int', 'sha256' => 'text',
        ],
        'map_source_conflict' => [
            'id' => 'int', 'map_id' => 'uuid', 'source_archive' => 'text', 'held_source_hash' => 'text',
            'reported_source_hash' => 'text', 'reported_by' => 'uuid', 'at' => 'ts',
        ],
    ];

    /** @var array<string, list<string>> */
    private const NOT_NULL = [
        'map' => [
            'id', 'map_name', 'slug', 'width_elmos', 'height_elmos', 'world_height_min', 'world_height_max', 'appearance',
            'curated_tags', 'source_hash', 'source_archive', 'catalog_version', 'facts_digest', 'seen_at', 'created_at', 'updated_at', 'listed',
        ],
        'map_point' => ['map_id', 'kind', 'ordinal', 'x', 'z'],
        'map_author' => ['map_id', 'credit_index', 'raw', 'key'],
        'author_name' => ['key', 'name', 'set_at'],
        'author_alias' => ['from_key', 'to_key', 'set_at'],
        'author_owner' => ['key', 'user_id', 'created_at'],
        'map_ownership_request' => ['requested_by', 'requested_by_name', 'state', 'created_at'],
        'map_download_source' => ['map_id', 'kind', 'value', 'sort_order'],
        'map_source_conflict' => ['map_id', 'source_archive', 'held_source_hash', 'reported_source_hash', 'at'],
    ];

    /**
     * Trimmed length limits, column => [min, max]. The constraint is named
     * `<table>_<column>_check`.
     *
     * @var array<string, array<string, array{0: int, 1: int}>>
     */
    private const TRIMMED_LENGTH = [
        'map' => [
            'archive_filename' => [1, 256], 'display_name' => [1, 256], 'facts_digest' => [1, 128], 'map_name' => [1, 256],
            'map_version' => [1, 64], 'slug' => [1, 256], 'source_archive' => [1, 256], 'source_hash' => [1, 128],
        ],
        'map_author' => ['key' => [1, 256], 'raw' => [1, 256]],
        'author_name' => ['key' => [1, 256], 'name' => [1, 256]],
        'author_alias' => ['from_key' => [1, 256], 'to_key' => [1, 256]],
        'author_owner' => ['key' => [1, 256]],
        'map_ownership_request' => ['author_key' => [1, 256], 'requested_by_name' => [1, 256]],
        'map_download_source' => ['asset' => [1, 256], 'filename' => [1, 256], 'value' => [1, 512]],
        'map_source_conflict' => ['held_source_hash' => [1, 128], 'reported_source_hash' => [1, 128], 'source_archive' => [1, 256]],
    ];

    /** Untrimmed length limits, column => max. @var array<string, array<string, int>> */
    private const MAX_LENGTH = [
        'map' => ['description' => 4000],
        'author_alias' => ['note' => 2000],
        'map_ownership_request' => ['note' => 2000],
    ];

    /** Columns limited to a set of values. @var array<string, array<string, list<string>>> */
    private const ONE_OF = [
        'map_point' => ['kind' => ['start', 'metal', 'geo']],
        'map_download_source' => ['kind' => ['url', 'github']],
        'map_ownership_request' => ['state' => ['open', 'approved', 'declined']],
    ];

    /** Unique keys, name => columns. @var array<string, array<string, list<string>>> */
    public const UNIQUE = [
        'map' => ['map_pkey' => ['id'], 'map_identity_idx' => ['map_name'], 'map_slug_idx' => ['slug']],
        'map_point' => ['map_point_identity_idx' => ['map_id', 'kind', 'ordinal']],
        'map_author' => ['map_author_credit_idx' => ['map_id', 'credit_index']],
        'author_name' => ['author_name_pkey' => ['key']],
        'map_source_conflict' => ['map_source_conflict_report_idx' => ['map_id', 'reported_source_hash']],
    ];

    /**
     * The check a row breaks, in Postgres's words, or null when it keeps them
     * all. A check whose columns are null passes.
     *
     * @param  array<string, mixed>  $row
     */
    public static function violation(string $table, array $row): ?string
    {
        foreach (self::NOT_NULL[$table] ?? [] as $column) {
            if (array_key_exists($column, $row) && $row[$column] === null) {
                return 'null value in column "'.$column.'" of relation "'.$table.'" violates not-null constraint';
            }
        }
        $name = self::checkBroken($table, $row);

        return $name === null ? null : 'new row for relation "'.$table.'" violates check constraint "'.$name.'"';
    }

    /** @param  array<string, mixed>  $row */
    private static function checkBroken(string $table, array $row): ?string
    {
        foreach (self::TRIMMED_LENGTH[$table] ?? [] as $column => [$min, $max]) {
            $value = $row[$column] ?? null;
            if (is_string($value)) {
                $length = mb_strlen(trim($value, ' '));
                if ($length < $min || $length > $max) {
                    return $table.'_'.$column.'_check';
                }
            }
        }
        foreach (self::MAX_LENGTH[$table] ?? [] as $column => $max) {
            $value = $row[$column] ?? null;
            if (is_string($value) && mb_strlen($value) > $max) {
                return $table.'_'.$column.'_check';
            }
        }
        foreach (self::ONE_OF[$table] ?? [] as $column => $allowed) {
            $value = $row[$column] ?? null;
            if ($value !== null && ! in_array($value, $allowed, true)) {
                return $table.'_'.$column.'_check';
            }
        }

        $v = fn (string $column) => $row[$column] ?? null;
        $below = fn (string $column, int|float $min) => $v($column) !== null && $v($column) < $min;
        switch ($table) {
            case 'map':
                foreach (['width_elmos', 'height_elmos', 'catalog_version'] as $column) {
                    if ($below($column, 1)) {
                        return 'map_'.$column.'_check';
                    }
                }
                if (in_array($v('void_water'), [true, 1, '1'], true) && $v('water_coverage') !== null) {
                    return 'map_void_water_coverage_check';
                }
                if ($v('water_coverage') !== null && ($v('water_coverage') < 0 || $v('water_coverage') > 1)) {
                    return 'map_water_coverage_check';
                }
                if ($v('min_wind') !== null && $v('max_wind') !== null && $v('max_wind') < $v('min_wind')) {
                    return 'map_wind_range_check';
                }
                if ($v('world_height_min') !== null && $v('world_height_max') !== null && $v('world_height_max') < $v('world_height_min')) {
                    return 'map_world_height_check';
                }

                return null;
            case 'map_point':
                return $below('ordinal', 0) ? 'map_point_ordinal_check' : null;
            case 'map_author':
                return $below('credit_index', 0) ? 'map_author_credit_index_check' : null;
            case 'map_download_source':
                if ($v('asset') !== null && $v('kind') !== 'github') {
                    return 'map_download_source_asset_kind_check';
                }
                if ($v('sha256') !== null && ($v('kind') !== 'url' || preg_match('/^[0-9a-f]{64}\z/', (string) $v('sha256')) !== 1)) {
                    return 'map_download_source_sha256_check';
                }

                return $v('filename') !== null && $v('kind') !== 'url' ? 'map_download_source_filename_kind_check' : null;
            case 'author_alias':
                return $v('from_key') !== null && $v('from_key') === $v('to_key') ? 'author_alias_not_self_check' : null;
            case 'map_ownership_request':
                return ($v('map_id') === null) === ($v('author_key') === null) ? 'map_ownership_request_target_check' : null;
            case 'map_source_conflict':
                return $v('held_source_hash') !== null && $v('held_source_hash') === $v('reported_source_hash')
                    ? 'map_source_conflict_differs_check' : null;
        }

        return null;
    }
}
