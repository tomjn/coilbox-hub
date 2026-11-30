{{-- One approved unit render as artwork, from `UnitArt::pick()`. Draws
     nothing when the hub holds none, so a page keeps whatever art it already
     has. The picture is decorative and has an empty alt. The caption names the
     unit and links to its page, and only shows when the catalogue knows it.
     `game` picks from one game, else from a random game. `caption` false
     leaves the caption off. Size it with a width class, up to w-64, because a
     render is 256 pixels square. A soft patch of page colour sits behind it,
     so backdrop lines do not run through the unit. --}}
@props(['game' => null, 'caption' => true])
@php $art = App\Domain\Assets\UnitArt::pick($game); @endphp
@if ($art !== null)
    <figure {{ $attributes->class('flex flex-col items-center') }} data-unit-art>
        <img src="{{ $art['url'] }}" alt="" width="{{ $art['width'] }}" height="{{ $art['height'] }}" decoding="async" class="aspect-square h-auto w-full rounded-full bg-[radial-gradient(closest-side,var(--background),transparent)] object-contain">
        @if ($caption && $art['href'] !== null)
            <figcaption class="mt-2 text-center text-xs text-neutral-400">
                <a href="{{ $art['href'] }}" class="inline-block py-1 underline-offset-4 transition-colors hover:text-neutral-200 hover:underline active:text-neutral-200">{{ $art['label'] }}@if ($art['gameName']), {{ $art['gameName'] }}@endif</a>
            </figcaption>
        @endif
    </figure>
@endif
