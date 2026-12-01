<?php

namespace App\Support;

/** Class strings shared across views, from components/Button.tsx. */
final class Ui
{
    private const BASE = 'rounded-md transition-colors disabled:opacity-60 group-aria-busy:cursor-progress group-aria-busy:opacity-60';

    private const SIZES = [
        'xs' => 'px-2 py-1 text-sm',
        'sm' => 'px-3 py-1 text-sm',
        'md' => 'px-3 py-1.5 text-sm',
        'base' => 'px-4 py-2 text-sm',
        'lg' => 'px-5 py-2.5 text-sm',
    ];

    private const VARIANTS = [
        'primary' => 'bg-neutral-100 font-medium text-neutral-900 hover:bg-white active:bg-neutral-300',
        'ghost' => 'border border-neutral-700 text-neutral-300 hover:border-neutral-500 active:border-neutral-400 hover:text-white active:text-white',
        'quiet' => 'border border-neutral-700 text-neutral-400 hover:border-neutral-500 active:border-neutral-400 hover:text-neutral-200 active:text-neutral-200',
        'destructive' => 'border border-red-800 text-red-300 hover:border-red-600 active:border-red-500 hover:text-red-200 active:text-red-200',
    ];

    /** A text field. The border is neutral-500 so its edge has 3:1 contrast with the page. The focus ring comes from app.css. */
    public const FIELD = 'w-full rounded-md border border-neutral-500 bg-card px-3 py-2 text-sm text-neutral-100 placeholder:text-neutral-400 hover:border-neutral-400';

    /** A file input. Its "Choose file" button looks like a ghost button, and the file name sits beside it. */
    public const FILE = 'min-w-0 max-w-full text-sm text-neutral-300 file:mr-3 file:cursor-pointer file:rounded-md file:border file:border-solid file:border-neutral-700 file:bg-transparent file:px-4 file:py-2 file:text-sm file:text-neutral-300 file:transition-colors hover:file:border-neutral-500 hover:file:text-white';

    /** Page widths. Forms, reading pages such as an item or a game, and wide pages such as lists and a replay. */
    public const PAGE_FORM = 'mx-auto w-full max-w-2xl px-6';

    public const PAGE_READING = 'mx-auto w-full max-w-5xl px-6';

    public const PAGE_WIDE = 'mx-auto w-full max-w-7xl px-6';

    /** A page's main heading. `<x-ui.page-header>` draws one. */
    public const H1 = 'break-words text-3xl font-semibold tracking-tight text-balance';

    /** A small heading over a section, such as "Featured" or "Factions". */
    public const SECTION_LABEL = 'text-sm uppercase tracking-wide text-neutral-400';

    /** A link inside text. Underlined, so it does not rely on colour alone. */
    public const LINK = 'text-neutral-200 underline decoration-neutral-500 underline-offset-4 transition-colors hover:text-white hover:decoration-current active:text-white';

    /** A box around a group of content or a form section. */
    public const CARD = 'rounded-md border border-neutral-800 bg-card p-5';

    /** `buttonClass` in the Next app. */
    public static function button(string $variant = 'ghost', string $size = 'base', string $class = ''): string
    {
        return trim(self::BASE.' '.self::SIZES[$size].' '.self::VARIANTS[$variant].' '.$class);
    }
}
