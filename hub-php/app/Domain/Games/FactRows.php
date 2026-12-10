<?php

namespace App\Domain\Games;

use App\Data\Values;

/**
 * The check constraints Postgres had on the rows a game facts submission
 * writes, and how those rows are stored (#994). A refusal carries Postgres's
 * words, because the facts API sends them back to Coilbox as `said`.
 */
final class FactRows
{
    /** Columns stored as JSON. */
    private const JSON = ['links', 'start_units', 'conquest_factions', 'build_options', 'stats', 'morph_targets'];

    /** @var array<string, list<string>> */
    private const NOT_NULL = [
        'game' => ['id', 'shortname', 'links', 'created_at', 'updated_at', 'conquest_factions'],
        'game_version' => ['game_id', 'version', 'first_seen_at', 'last_seen_at', 'reported_in_full'],
        'game_faction' => ['game_id', 'key', 'name'],
        'game_unit' => ['game_id', 'unit_name', 'build_options', 'stats', 'facts_digest', 'last_seen_at', 'created_at', 'updated_at', 'morph_targets'],
        'game_unit_revision' => ['unit_id', 'version', 'build_options', 'stats', 'facts_digest', 'recorded_at', 'morph_targets'],
        'game_download_offer' => ['game_id', 'kind', 'value', 'offered_by', 'state', 'created_at'],
    ];

    /**
     * Lengths after trimming spaces, column => [min, max]. The constraint is
     * named `<table>_<column>_check`.
     *
     * @var array<string, array<string, array{0: int, 1: int}>>
     */
    private const TRIMMED_LENGTH = [
        'game' => [
            'shortname' => [1, 64], 'display_name' => [1, 256], 'logo_path' => [1, 512], 'logo_hash' => [1, 128],
            'banner_path' => [1, 512], 'banner_hash' => [1, 128], 'card_path' => [1, 512], 'card_hash' => [1, 128],
            'base_game' => [1, 64],
        ],
        'game_version' => ['version' => [1, 64]],
        'game_faction' => [
            'key' => [1, 128], 'name' => [1, 256], 'logo_path' => [1, 512], 'logo_hash' => [1, 128],
            'tagline' => [1, 256], 'description' => [1, 4000],
        ],
        'game_unit' => [
            'unit_name' => [1, 128], 'full_name' => [1, 256], 'faction_key' => [1, 128], 'facts_digest' => [1, 128],
            'source_version' => [1, 64], 'icon_type' => [1, 128],
        ],
        'game_unit_revision' => ['version' => [1, 64], 'full_name' => [1, 256], 'faction_key' => [1, 128], 'facts_digest' => [1, 128]],
        'game_download_offer' => ['value' => [1, 512], 'asset' => [1, 256], 'filename' => [1, 256]],
    ];

    /** Lengths as stored, column => max. @var array<string, array<string, int>> */
    private const MAX_LENGTH = ['game' => ['description' => 4000]];

    /** Columns limited to a set of values. @var array<string, array<string, list<string>>> */
    private const ONE_OF = [
        'game_download_offer' => ['kind' => ['rapid', 'url', 'github'], 'state' => ['held', 'accepted', 'declined']],
    ];

    /**
     * Refuses a row that breaks one of its table's checks. JSON columns are
     * checked as PHP arrays.
     *
     * @param  array<string, mixed>  $row
     *
     * @throws Refused
     */
    public static function check(string $table, array $row): void
    {
        foreach (self::NOT_NULL[$table] ?? [] as $column) {
            if (array_key_exists($column, $row) && $row[$column] === null) {
                throw new Refused('null value in column "'.$column.'" of relation "'.$table.'" violates not-null constraint');
            }
        }
        $check = fn (string $name) => new Refused('new row for relation "'.$table.'" violates check constraint "'.$name.'"');
        foreach (self::TRIMMED_LENGTH[$table] ?? [] as $column => [$min, $max]) {
            $value = $row[$column] ?? null;
            if (is_string($value)) {
                $length = mb_strlen(trim($value, ' '));
                if ($length < $min || $length > $max) {
                    throw $check($table.'_'.$column.'_check');
                }
            }
        }
        foreach (self::MAX_LENGTH[$table] ?? [] as $column => $max) {
            $value = $row[$column] ?? null;
            if (is_string($value) && mb_strlen($value) > $max) {
                throw $check($table.'_'.$column.'_check');
            }
        }
        foreach (self::ONE_OF[$table] ?? [] as $column => $allowed) {
            $value = $row[$column] ?? null;
            if ($value !== null && ! in_array($value, $allowed, true)) {
                throw $check($table.'_'.$column.'_check');
            }
        }
        if ($table === 'game_download_offer') {
            if (($row['asset'] ?? null) !== null && ($row['kind'] ?? null) !== 'github') {
                throw $check($table.'_asset_kind_check');
            }
            if (($row['filename'] ?? null) !== null && ($row['kind'] ?? null) !== 'url') {
                throw $check($table.'_filename_kind_check');
            }
            if (array_key_exists('state', $row) && (($row['state'] === 'held') !== (($row['decided_at'] ?? null) === null))) {
                throw $check('game_download_offer_decided_check');
            }
        }
        if ($table === 'game') {
            foreach (['links', 'conquest_factions'] as $column) {
                if (array_key_exists($column, $row) && ! (is_array($row[$column]) && array_is_list($row[$column]))) {
                    throw $check('game_'.$column.'_array_check');
                }
            }
        }
    }

    /**
     * Checks a row as it will be written, then gives it in stored form: JSON
     * columns as JSON text in Postgres's key order.
     *
     * @param  array<string, mixed>  $row  JSON columns as PHP values
     * @return array<string, mixed>
     *
     * @throws Refused
     */
    public static function stored(string $table, array $row): array
    {
        self::check($table, json_decode(json_encode($row, JSON_THROW_ON_ERROR), true));
        foreach (self::JSON as $column) {
            if (isset($row[$column])) {
                $row[$column] = Values::json($row[$column]);
            }
        }

        return $row;
    }

    /**
     * A stored row with its JSON columns read back, for {@see check()}.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function decoded(array $row): array
    {
        foreach (self::JSON as $column) {
            if (isset($row[$column]) && is_string($row[$column])) {
                $row[$column] = json_decode($row[$column], true);
            }
        }

        return $row;
    }
}
