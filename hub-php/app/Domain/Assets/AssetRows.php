<?php

namespace App\Domain\Assets;

use App\Support\Values;
use Illuminate\Database\Query\Builder;

/**
 * `asset` rows read and written with the query builder (#992), in the shape
 * callers had from the old data layer: whole numbers as ints, heights as
 * Postgres `real`s and times as `2026-11-19T10:00:00.123+00:00`.
 */
final class AssetRows
{
    /** Columns that are not text. @var array<string, string> */
    private const TYPES = [
        'bytes' => 'int', 'width' => 'int', 'height' => 'int', 'map_width' => 'int', 'map_height' => 'int',
        'world_height_min' => 'float', 'world_height_max' => 'float',
        'seen_at' => 'ts', 'promoted_at' => 'ts', 'created_at' => 'ts', 'updated_at' => 'ts', 'bytes_missing_at' => 'ts',
    ];

    /**
     * A row as callers read it.
     *
     * @return array<string, mixed>
     */
    public static function read(object|array $row): array
    {
        $row = (array) $row;
        foreach ($row as $column => $value) {
            $row[$column] = Values::read(self::TYPES[$column] ?? 'text', $value);
        }

        return $row;
    }

    /**
     * Values ready to store.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public static function write(array $values): array
    {
        foreach ($values as $column => $value) {
            $values[$column] = Values::write(self::TYPES[$column] ?? 'text', $value);
        }

        return $values;
    }

    /**
     * Comma separated column names as a list, for `get()`.
     *
     * @return list<string>
     */
    public static function columns(string $list): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $list)), fn (string $c) => $c !== ''));
    }

    /**
     * Narrows a query to rows answering any of these identities. One group
     * per identity rather than three `in` lists, which would ask for the
     * cross product of everything named.
     *
     * @param  list<array<string, string>>  $identities
     */
    public static function whereIdentities(Builder $query, array $identities, string $prefix = ''): Builder
    {
        return $query->where(function (Builder $any) use ($identities, $prefix) {
            $any->whereRaw('1 = 0');
            foreach ($identities as $identity) {
                $any->orWhere(function (Builder $one) use ($identity, $prefix) {
                    match ($identity['keyedOn']) {
                        'unit' => $one->where($prefix.'game', $identity['game'])->where($prefix.'unit_name', $identity['unitName']),
                        'faction' => $one->where($prefix.'game', $identity['game'])->where($prefix.'faction_key', $identity['factionKey']),
                        'icon' => $one->where($prefix.'game', $identity['game'])->where($prefix.'icon_type', $identity['iconType']),
                        'map' => $one->where($prefix.'map_name', $identity['mapName']),
                    };
                    $one->where($prefix.'variant', $identity['variant']);
                });
            }
        });
    }
}
