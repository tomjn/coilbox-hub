@props(['widget', 'filters'])
@use('App\Domain\Gallery\GalleryQuery')
@use('App\Domain\Widgets\Widgets')
<article class="flex h-full flex-col overflow-hidden rounded-md border border-neutral-800 bg-card">
    @if ($widget['image_url'] !== null)
        {{-- The same 3:2 box as the other cards' art. Decorative, because the title names the widget. --}}
        <a href="{{ Widgets::pagePath($widget['id']) }}" class="block" tabindex="-1" aria-hidden="true"><div class="aspect-[3/2] w-full shrink-0 overflow-hidden border-b border-neutral-800 bg-black"><img src="{{ $widget['image_url'] }}" alt="" loading="lazy" decoding="async" class="size-full object-cover"></div></a>
    @endif
    <div class="flex flex-1 flex-col gap-3 p-5">
        <div class="flex items-start justify-between gap-3">
            <h2 class="min-w-0 break-words text-base font-medium leading-snug">
                <a href="{{ Widgets::pagePath($widget['id']) }}" class="hover:underline active:underline">{{ $widget['title'] }}</a>
            </h2>
            <a href="{{ GalleryQuery::filterHref($filters, ['kind' => [Widgets::KIND]]) }}" class="shrink-0 rounded border border-neutral-800 px-2 py-1 text-sm text-neutral-300 transition-colors hover:border-neutral-600 active:border-neutral-500 hover:text-white active:text-white">Widget</a>
        </div>

        @if ($widget['description'])
            <p class="line-clamp-3 text-sm text-neutral-400">{{ $widget['description'] }}</p>
        @endif

        <dl class="mt-auto flex flex-wrap gap-x-4 gap-y-1 text-sm text-neutral-400">
            @if ($widget['games'] !== [])
                <div class="flex gap-1.5"><dt class="sr-only">Made for</dt><dd class="flex flex-wrap gap-x-2">
                    @foreach ($widget['games'] as $game)
                        <a href="{{ GalleryQuery::filterHref($filters, ['game' => $game['shortname']]) }}" class="hover:text-neutral-200 active:text-neutral-200">{{ $game['name'] }}</a>
                    @endforeach
                </dd></div>
            @endif
            <div class="flex gap-1.5"><dt class="sr-only">Author</dt><dd><a href="{{ GalleryQuery::filterHref($filters, ['author' => [$widget['author']]]) }}" class="hover:text-neutral-200 active:text-neutral-200">{{ $widget['author'] }}</a></dd></div>
        </dl>
    </div>
</article>
