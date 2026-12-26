<?php

namespace App\Domain\Assets;

use App\Domain\Maps\Js as MapsJs;
use stdClass;

/**
 * The field readers the asset request parsers and the map have check share.
 * Each returns `['ok' => true, 'value' => ...]` or `['ok' => false, 'error' => ...]`.
 */
final class Fields
{
    /**
     * The lengths the hub accepts, measured after trimming. The untrimmed value
     * is what gets used, because the unique indexes are on the stored text.
     * The map have check reads `map_name` and `source_hash` with these too.
     */
    public const MAX_LENGTHS = [
        'game' => 64,
        'unit_name' => 128,
        'faction_key' => 128,
        'icon_type' => 128,
        'map_name' => 256,
        'variant' => 64,
        'source_hash' => 128,
        'encode_profile' => 64,
        'mime' => 128,
        'source_archive' => 256,
    ];

    /** @return array{ok: true, value: string}|array{ok: false, error: string} */
    public static function text(stdClass $record, string $field): array
    {
        $value = Js::get($record, $field);
        $max = self::MAX_LENGTHS[$field];
        $length = is_string($value) ? MapsJs::length(MapsJs::trim($value)) : 0;
        if (! is_string($value) || $length < 1 || $length > $max) {
            return ['ok' => false, 'error' => '`'.$field.'` is required and must be a string of 1 to '.$max.' characters.'];
        }

        return ['ok' => true, 'value' => $value];
    }

    /** A required positive integer. @return array{ok: true, value: int}|array{ok: false, error: string} */
    public static function count(stdClass $record, string $field): array
    {
        $value = Js::get($record, $field);
        if (! MapsJs::isSafeInteger($value) || $value < 1) {
            return ['ok' => false, 'error' => '`'.$field.'` is required and must be a positive integer.'];
        }

        return ['ok' => true, 'value' => (int) $value];
    }

    /** A required finite number. @return array{ok: true, value: int|float}|array{ok: false, error: string} */
    public static function measure(stdClass $record, string $field): array
    {
        $value = Js::get($record, $field);
        if (! MapsJs::isNumber($value) || ! is_finite((float) $value)) {
            return ['ok' => false, 'error' => '`'.$field.'` is required and must be a number.'];
        }

        return ['ok' => true, 'value' => $value];
    }

    /** The unit variant rule, and no stricter. */
    public static function isUnitVariant(string $variant): bool
    {
        return $variant === Asset::unitBuildpicVariant() || str_starts_with($variant, Asset::unitRenderVariantPrefix());
    }

    public static function unitVariantError(): string
    {
        return '`variant` on a unit must be "'.Asset::unitBuildpicVariant().'" or "'.Asset::unitRenderVariantPrefix().'<angle>".';
    }

    public static function mapVariantError(): string
    {
        return '`variant` on a map must be one of '.implode(', ', Asset::mapVariants()).'.';
    }

    public static function factionVariantError(): string
    {
        return '`variant` on a faction must be "'.Asset::factionLogoVariant().'".';
    }

    public static function iconVariantError(): string
    {
        return '`variant` on an icon must be "'.Asset::ICON_VARIANT.'".';
    }
}
