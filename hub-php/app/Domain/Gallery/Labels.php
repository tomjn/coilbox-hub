<?php

namespace App\Domain\Gallery;

use App\Domain\Container\Container;
use App\Domain\Widgets\Widgets;

/**
 * What to call a thing on screen, from the Next app's `lib/gallery/label.ts`.
 * A challenge's mode leads its label, since warpath and conquest are separate
 * things to a player. Any other unrecognised kind shows as itself.
 */
final class Labels
{
    // The names Coilbox gives these kinds, from its `src/hub/api.ts`, so a chip
    // here and a chip in the app offer the same thing under the same name.
    private const KIND = [
        'preset' => 'Singleplayer preset',
        'challenge' => 'Challenge',
        'setup-pack' => 'Setup pack',
        'scenario' => 'Scenario',
        'blueprint' => 'Base blueprint',
        'mod-project' => 'Unit tweak project',
        'module' => 'Unit builder module',
        'widget' => 'Widget',
    ];

    private const KIND_PLURAL = [
        'preset' => 'Singleplayer presets',
        'challenge' => 'Challenges',
        'setup-pack' => 'Setup packs',
        'scenario' => 'Scenarios',
        'blueprint' => 'Base blueprints',
        'mod-project' => 'Unit tweak projects',
        'module' => 'Unit builder modules',
        'widget' => 'Widgets',
    ];

    public static function item(string $kind, ?string $mode = null): string
    {
        if ($mode !== null && $mode !== '') {
            return ucfirst($mode).' challenge';
        }

        return self::KIND[$kind] ?? $kind;
    }

    /** The plural, for a filter chip. */
    public static function kindPlural(string $kind): string
    {
        return self::KIND_PLURAL[$kind] ?? $kind;
    }

    /** "Singleplayer presets, challenges, ... and widgets", built from the kinds listed so it cannot fall behind them. */
    public static function kindsPlural(): string
    {
        $labels = array_map(self::kindPlural(...), [...Container::GALLERY_KINDS, Widgets::KIND]);
        $words = [$labels[0], ...array_map(self::lower(...), array_slice($labels, 1))];

        return self::joined($words, 'and');
    }

    public static function kindsPluralLower(): string
    {
        return self::lower(self::kindsPlural());
    }

    /** "preset, challenge, ... or module", to follow "a". */
    public static function kindsSingular(): string
    {
        return self::joined(array_map(fn ($kind) => self::lower(self::item($kind)), Container::GALLERY_KINDS), 'or');
    }

    /** @param list<string> $words */
    private static function joined(array $words, string $conjunction): string
    {
        $last = array_pop($words) ?? '';

        return $words !== [] ? implode(', ', $words).' '.$conjunction.' '.$last : $last;
    }

    private static function lower(string $label): string
    {
        return mb_strtolower(mb_substr($label, 0, 1)).mb_substr($label, 1);
    }
}
