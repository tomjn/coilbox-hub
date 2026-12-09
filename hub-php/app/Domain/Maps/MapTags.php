<?php

namespace App\Domain\Maps;

use App\Support\TextOrder;
use Illuminate\Support\Facades\DB;

/**
 * A map's tags: the ones worked out from its facts and the ones curators gave
 * it, as the old `map_listing.tags` column held them. {@see of} works them out
 * for a row read, and {@see has} asks the same question in SQL. Both use
 * Postgres `real` arithmetic, as the old view did.
 */
final class MapTags
{
    /** `constant.solar_collector_energy` in `map_listing`. */
    public const SOLAR_COLLECTOR_ENERGY = 20;

    /** `constant.elmos_per_square` in `map_listing`. */
    public const ELMOS_PER_SQUARE = 512;

    /** The `map` columns {@see of} reads. */
    public const COLUMNS = ['void_water', 'min_wind', 'max_wind', 'tidal_strength', 'water_coverage', 'world_height_min', 'width_elmos', 'height_elmos', 'curated_tags'];

    /**
     * The tags of one stored map row, without blanks or repeats, in name order.
     *
     * @param  array<string, mixed>|object  $map
     * @return list<string>
     */
    public static function of(array|object $map): array
    {
        $map = (array) $map;
        $f = fn (string $column) => $map[$column] === null ? null : self::single((float) $map[$column]);
        $voidWater = $map['void_water'] !== null && (bool) $map['void_water'];
        $minWind = $f('min_wind');
        $maxWind = $f('max_wind');
        $wind = $minWind === null || $maxWind === null ? null : self::single($minWind + $maxWind) / 2;
        $tidal = $f('tidal_strength');
        $longer = max((int) $map['width_elmos'], (int) $map['height_elmos']);
        $derived = [
            $voidWater ? 'void map' : null,
            ! $voidWater && $f('water_coverage') !== null && $f('water_coverage') > self::single(0.20) ? 'water map' : null,
            $wind !== null && $wind > self::SOLAR_COLLECTOR_ENERGY ? 'windy' : null,
            ! $voidWater && $f('world_height_min') < 0 && $tidal !== null && $tidal > self::SOLAR_COLLECTOR_ENERGY
                && $wind !== null && $tidal > $wind ? 'tidal' : null,
            match (true) {
                $longer <= 12 * self::ELMOS_PER_SQUARE => 'small',
                $longer <= 20 * self::ELMOS_PER_SQUARE => 'medium',
                default => 'large',
            },
        ];
        $curated = json_decode((string) $map['curated_tags'], true) ?: [];
        $tags = array_values(array_unique(array_filter([...$derived, ...$curated], fn ($tag) => $tag !== null)));
        usort($tags, TextOrder::compare(...));

        return $tags;
    }

    /**
     * Whether the map `m` has a tag, as SQL with its bindings.
     *
     * @return array{0: string, 1: list<string>}
     */
    public static function has(string $tag): array
    {
        $void = 'm.void_water = 1';
        $notVoid = '(m.void_water is null or m.void_water = 0)';
        $windKnown = 'm.min_wind is not null and m.max_wind is not null';
        $wind = self::real(self::real('m.min_wind').' + '.self::real('m.max_wind')).' / 2';
        $longer = '(case when m.width_elmos >= m.height_elmos then m.width_elmos else m.height_elmos end)';
        $small = 12 * self::ELMOS_PER_SQUARE;
        $medium = 20 * self::ELMOS_PER_SQUARE;

        $derived = match ($tag) {
            'void map' => $void,
            'water map' => "$notVoid and m.water_coverage is not null and ".self::real('m.water_coverage').' > '.self::real('0.20'),
            'windy' => "$windKnown and $wind > ".self::SOLAR_COLLECTOR_ENERGY,
            'tidal' => "$notVoid and ".self::real('m.world_height_min').' < 0 and m.tidal_strength is not null and '
                .self::real('m.tidal_strength').' > '.self::SOLAR_COLLECTOR_ENERGY." and $windKnown and ".self::real('m.tidal_strength')." > $wind",
            'small' => "$longer <= $small",
            'medium' => "$longer > $small and $longer <= $medium",
            'large' => "$longer > $medium",
            default => null,
        };
        $curated = DB::connection()->getDriverName() === 'sqlite'
            ? 'exists (select 1 from json_each(m.curated_tags) where json_each.value = ?)'
            : 'json_contains(m.curated_tags, json_quote(?))';

        return [$derived === null ? $curated : "(($derived) or $curated)", [$tag]];
    }

    /** A value rounded to a Postgres `real`, single precision, in SQL. SQLite has no such type. */
    private static function real(string $sql): string
    {
        return DB::connection()->getDriverName() === 'sqlite' ? "($sql)" : "cast($sql as float)";
    }

    /** A Postgres `real` in PHP: single precision. */
    private static function single(float $value): float
    {
        return unpack('g', pack('g', $value))[1];
    }
}
