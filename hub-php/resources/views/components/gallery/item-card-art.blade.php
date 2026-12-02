@props(['item', 'picture' => null, 'shape' => null, 'units' => null])
{{-- components/ItemCardArt.tsx. Every card is the same 3:2 box whatever fills
     it, so the grid does not reflow. A challenge's galaxy or run and a
     blueprint's layout are drawn by resources/js/gallery from the parts in
     data-card-shape. Until then, and when nothing can be drawn, the kind
     plate shows. Decorative, because the card's badge names the kind. --}}
@php
    // No border or corners of its own beyond the bottom rule: it runs to the card's edges, and the card clips it (#734).
    $frame = 'aspect-[3/2] w-full shrink-0 overflow-hidden border-b border-neutral-800 bg-black';
    $choice = App\Domain\Gallery\Cards::artChoice($item, $picture, $shape, $units);
@endphp
@if ($choice === 'map' && $picture['from'] === 'placeholder')
    {{-- Quiet, because the card prints the map name right below. --}}
    <x-assets.placeholder :of="$picture" :class="$frame" quiet flush />
@elseif ($choice === 'map')
    <div class="{{ $frame }}"><img src="{{ $picture['url'] }}" alt="Minimap of {{ $item['map_name'] }}" loading="lazy" decoding="async" class="size-full object-cover"></div>
@elseif ($choice === 'units')
    {{-- Up to four units a project changes or a module is built from. One column for one, two columns for two or four. Three put the first large on the right, beside two stacked on the left, so no band is left empty. --}}
    @php $three = count($units) === 3; @endphp
    <div aria-hidden="true" class="{{ $frame }} grid gap-px bg-neutral-800 {{ $three ? 'grid-cols-3 grid-rows-2' : (count($units) === 1 ? 'grid-cols-1' : 'grid-cols-2') }}">
        @foreach ($units as $unit)
            <div class="flex min-h-0 min-w-0 items-center justify-center bg-neutral-900 p-1 {{ $three && $loop->first ? 'col-span-2 col-start-2 row-span-2 row-start-1' : '' }}"><img src="{{ $unit['url'] }}" alt="" loading="lazy" decoding="async" class="max-h-full max-w-full object-contain"></div>
        @endforeach
    </div>
@else
    <div aria-hidden="true" class="{{ $frame }} flex items-center justify-center bg-neutral-900" @if ($choice === 'art') data-card-shape="{{ json_encode($shape, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}" @endif><x-gallery.kind-icon :kind="$item['kind']" :mode="$item['mode']" class="w-10 text-neutral-700" /></div>
@endif
