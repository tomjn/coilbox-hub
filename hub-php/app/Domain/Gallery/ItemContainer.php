<?php

namespace App\Domain\Gallery;

use App\Data\Values;
use stdClass;

/**
 * The rules Postgres held on an item's container, which stay in PHP because
 * they read its JSON (#991): its size, that it is a Coilbox frame, that a
 * module holds no game geometry, the `mode` column and `clone_count`. Each
 * answers as the Postgres expression did, nulls and all.
 */
final class ItemContainer
{
    /** `item_container_check`: the container's jsonb text, in bytes. */
    public const MAX_BYTES = 524288;

    /** Postgres's `E' \t\n\r\f\v'`, what `clone_count` trims a key of. */
    private const SPACE = " \t\n\r\f\v";

    /**
     * The check the container breaks, by its Postgres name, or null. A check
     * whose expression is null passes, as in Postgres.
     */
    public static function violation(string $kind, mixed $container): ?string
    {
        if (strlen(Values::jsonbText(self::objects($container))) > self::MAX_BYTES) {
            return 'item_container_check';
        }
        if (self::frame($container) === false) {
            return 'item_container_is_frame';
        }
        if (self::moduleGeometry($kind, $container) === false) {
            return 'item_module_has_no_game_geometry';
        }

        return null;
    }

    /** `container -> 'payload' ->> 'mode'`, kept in the `mode` column. */
    public static function mode(mixed $container): ?string
    {
        $container = self::objects($container);
        $payload = $container instanceof stdClass ? ($container->payload ?? null) : null;
        if (! $payload instanceof stdClass || ! property_exists($payload, 'mode')) {
            return null;
        }

        return self::text($payload->mode);
    }

    /**
     * `public.clone_count(item)`: the distinct keys of the project's clone
     * edits, trimmed and lower cased, that name an object. Takes the
     * `payload.edits.clones` value.
     */
    public static function cloneCount(mixed $clones): int
    {
        if (! $clones instanceof stdClass) {
            return 0;
        }
        $keys = [];
        foreach (get_object_vars($clones) as $key => $value) {
            $trimmed = mb_strtolower(trim((string) $key, self::SPACE));
            if ($value instanceof stdClass && $trimmed !== '') {
                $keys[$trimmed] = true;
            }
        }

        return count($keys);
    }

    /** `->>`: a string as itself, anything else as its jsonb text, JSON null as null. */
    public static function text(mixed $value): ?string
    {
        return match (true) {
            $value === null => null,
            is_string($value) => $value,
            default => Values::jsonbText($value),
        };
    }

    /** A value with its objects as {@see stdClass}, as the JSON text it came from holds them. */
    private static function objects(mixed $value): mixed
    {
        if (is_string($value)) {
            $decoded = json_decode($value, false);

            return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
        }

        return json_decode(json_encode($value, JSON_THROW_ON_ERROR), false);
    }

    /** `jsonb_typeof`, or null for a missing value. */
    private static function type(mixed $value, bool $present = true): ?string
    {
        if (! $present) {
            return null;
        }

        return match (true) {
            $value instanceof stdClass => 'object',
            is_array($value) => 'array',
            is_string($value) => 'string',
            is_int($value), is_float($value) => 'number',
            is_bool($value) => 'boolean',
            default => 'null',
        };
    }

    /** `item_container_is_frame`, true, false or null as SQL answers it. */
    private static function frame(mixed $container): ?bool
    {
        $container = self::objects($container);
        if (! $container instanceof stdClass) {
            return false;
        }
        $has = fn (string $key) => property_exists($container, $key);
        $format = $has('format') ? self::text($container->format) : null;
        $parts = [
            $format === null ? null : $format === 'coilbox',
            self::equals(self::type($container->container ?? null, $has('container')), 'number'),
            self::equals(self::type($container->kind ?? null, $has('kind')), 'string'),
            self::equals(self::type($container->kindVersion ?? null, $has('kindVersion')), 'number'),
            $has('payload'),
        ];

        return self::all($parts);
    }

    /** `item_module_has_no_game_geometry`, true, false or null as SQL answers it. */
    private static function moduleGeometry(string $kind, mixed $container): ?bool
    {
        $container = self::objects($container);
        $innerKind = $container instanceof stdClass && property_exists($container, 'kind') ? self::text($container->kind) : null;
        $notModule = self::all([$kind !== 'module', $innerKind === null ? null : $innerKind !== 'module']);
        if ($notModule === true) {
            return true;
        }
        $payload = $container instanceof stdClass ? ($container->payload ?? null) : null;
        $pieces = $payload instanceof stdClass ? ($payload->pieces ?? null) : null;
        $geometry = $payload instanceof stdClass && property_exists($payload, 'geometry') ? $payload->geometry : null;
        $hasGeometry = $payload instanceof stdClass && property_exists($payload, 'geometry');

        $clean = is_array($pieces);
        if ($clean) {
            $meshed = false;
            foreach ($pieces as $piece) {
                if (! $piece instanceof stdClass) {
                    continue;
                }
                if (($piece->lifted ?? null) instanceof stdClass) {
                    $clean = false;
                }
                if (is_string($piece->meshId ?? null)) {
                    $meshed = true;
                    $own = $piece->ownMesh ?? null;
                    if (! ($own instanceof stdClass && is_string($own->file ?? null) && $own->file !== '')) {
                        $clean = false;
                    }
                }
            }
            if ($meshed && ! ($hasGeometry && is_string($geometry))) {
                $clean = false;
            }
        }

        return $clean ? true : ($notModule === null ? null : false);
    }

    private static function equals(?string $type, string $wanted): ?bool
    {
        return $type === null ? null : $type === $wanted;
    }

    /** SQL's `and` over true, false and null. @param list<?bool> $parts */
    private static function all(array $parts): ?bool
    {
        if (in_array(false, $parts, true)) {
            return false;
        }

        return in_array(null, $parts, true) ? null : true;
    }
}
