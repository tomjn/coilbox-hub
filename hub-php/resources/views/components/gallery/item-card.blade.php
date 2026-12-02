@props(['item', 'filters', 'origin', 'picture' => null, 'shape' => null, 'counts' => null, 'title' => null, 'units' => null])
{{-- components/ItemCard.tsx. `origin` is absolute, because Coilbox only
     fetches an https URL. --}}
@php
    use App\Domain\Gallery\Cards;
    use App\Domain\Gallery\GalleryQuery;
    use App\Domain\Gallery\Labels;
    $cardTitle = $title ?? ['title' => $item['title'], 'tail' => null];
    $countLine = $counts !== null ? Cards::projectCountLine($counts) : '';
    // By id, because `author_name` is a snapshot and the account may have been renamed since.
    $authorHref = $item['author_id'] !== null
        ? '/profile/'.$item['author_id']
        : GalleryQuery::filterHref($filters, ['author' => [$item['author_name']]]);
@endphp
<article class="relative flex h-full flex-col overflow-hidden rounded-md border border-neutral-800 bg-card">
    {{-- Over the picture, so a featured card keeps the same shape as the rest (#395). --}}
    <a href="/item/{{ $item['id'] }}" class="relative block" tabindex="-1" aria-hidden="true">
        <x-gallery.item-card-art :item="$item" :picture="$picture" :shape="$shape" :units="$units" />
        @if ($item['featured_at'])
            <span class="absolute left-2 top-2 rounded border border-neutral-700 bg-black/80 px-2 py-1 text-sm text-neutral-100">Featured</span>
        @endif
    </a>
    <div class="flex flex-1 flex-col gap-3 p-5">
        @if ($item['featured_at'])
            <span class="sr-only">Featured</span>
        @endif
        {{-- A title can be one long word, which would drag the grid sideways. --}}
        <h2 class="min-w-0 break-words text-base font-medium leading-snug">
            <a href="/item/{{ $item['id'] }}" class="hover:underline active:underline">{{ $cardTitle['title'] }}@if ($cardTitle['tail'] !== null)<span class="text-neutral-400"> #{{ $cardTitle['tail'] }}</span>@endif</a>
        </h2>

        @if ($item['description'])
            <p class="line-clamp-3 text-sm text-neutral-400">{{ $item['description'] }}</p>
        @endif

        @if ($countLine !== '')
            <p class="text-sm text-neutral-400">{{ $countLine }}</p>
        @endif

        {{-- What it is for on one line, who and when on the next, so every card in a row reads the same way. --}}
        <div class="flex flex-col gap-1 text-sm text-neutral-400">
            @if ($item['game_name'] || $item['map_name'])
                <dl class="flex flex-wrap gap-x-4 gap-y-1">
                    @if ($item['game_name'])
                        <div><dt class="sr-only">Game</dt><dd>{{ $item['game_name'] }}</dd></div>
                    @endif
                    @if ($item['map_name'])
                        <div><dt class="sr-only">Map</dt><dd>{{ $item['map_name'] }}</dd></div>
                    @endif
                </dl>
            @endif
            <dl class="flex flex-wrap gap-x-4 gap-y-1">
                <div><dt class="sr-only">Published by</dt><dd>by <a href="{{ $authorHref }}" class="transition-colors hover:text-neutral-200 active:text-neutral-200">{{ $item['author_name'] }}</a></dd></div>
                {{-- Newest first says nothing on its own about this week or last year. --}}
                <div><dt class="sr-only">Published</dt><dd><x-ui.date-time :value="$item['created_at']" /></dd></div>
            </dl>
        </div>

        @if ($item['tags'] !== [])
            <ul class="flex flex-wrap gap-1.5">
                @foreach ($item['tags'] as $tag)
                    <li><a href="{{ GalleryQuery::filterHref($filters, ['tag' => [$tag]]) }}" class="inline-block rounded bg-neutral-900 px-2 py-1 text-sm text-neutral-400 transition-colors hover:text-neutral-200 active:text-neutral-200">{{ $tag }}</a></li>
                @endforeach
            </ul>
        @endif

        {{-- At the bottom, so the one action every card has lines up across a row. --}}
        <div class="mt-auto pt-1">
            <x-ui.import-link :share-url="$origin.'/i/'.$item['id']" />
        </div>
    </div>
    {{-- Over the picture's corner too, so the title has the card's full width. Last in the source, so the keyboard reaches the title first. Left off when the gallery shows only one kind, where it would repeat the filter, unless it names a challenge's mode. --}}
    @if (count($filters->kind) === 1 && $item['mode'] !== null)
        {{-- The gallery cannot filter by mode, so this only says it. --}}
        <span class="absolute right-2 top-2 flex items-center gap-1.5 rounded border border-neutral-700 bg-black/80 px-2 py-1 text-sm text-neutral-200"><x-gallery.kind-icon :kind="$item['kind']" :mode="$item['mode']" class="w-3.5" />{{ Labels::item($item['kind'], $item['mode']) }}</span>
    @elseif (count($filters->kind) !== 1)
        <a href="{{ GalleryQuery::filterHref($filters, ['kind' => [$item['kind']]]) }}" class="absolute right-2 top-2 flex items-center gap-1.5 rounded border border-neutral-700 bg-black/80 px-2 py-1 text-sm text-neutral-200 transition-colors hover:border-neutral-500 active:border-neutral-400 hover:text-white active:text-white"><x-gallery.kind-icon :kind="$item['kind']" :mode="$item['mode']" class="w-3.5" />{{ Labels::item($item['kind'], $item['mode']) }}</a>
    @endif
</article>
