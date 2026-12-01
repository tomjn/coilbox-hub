@props(['widget', 'filters'])
@use('App\Domain\Gallery\GalleryQuery')
@use('App\Domain\Widgets\Widgets')
<article class="relative flex h-full flex-col overflow-hidden rounded-md border border-neutral-800 bg-card">
    {{-- The same 3:2 box as the other cards' art, with the kind plate when there is no image, so a row of cards lines up. Decorative, because the title names the widget. --}}
    @if ($widget['image_url'] !== null)
        <a href="{{ Widgets::pagePath($widget['id']) }}" class="block" tabindex="-1" aria-hidden="true"><div class="aspect-[3/2] w-full shrink-0 overflow-hidden border-b border-neutral-800 bg-black"><img src="{{ $widget['image_url'] }}" alt="" loading="lazy" decoding="async" class="size-full object-cover"></div></a>
    @else
        <div aria-hidden="true" class="flex aspect-[3/2] w-full shrink-0 items-center justify-center border-b border-neutral-800 bg-neutral-900"><x-gallery.kind-icon :kind="Widgets::KIND" class="w-10 text-neutral-700" /></div>
    @endif
    <div class="flex flex-1 flex-col gap-3 p-5">
        <h2 class="min-w-0 break-words text-base font-medium leading-snug">
            <a href="{{ Widgets::pagePath($widget['id']) }}" class="hover:underline active:underline">{{ $widget['title'] }}</a>
        </h2>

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
            <div class="flex gap-1.5"><dt class="sr-only">Author</dt><dd>by <a href="{{ GalleryQuery::filterHref($filters, ['author' => [$widget['author']]]) }}" class="hover:text-neutral-200 active:text-neutral-200">{{ $widget['author'] }}</a></dd></div>
        </dl>
    </div>
    {{-- Over the picture's corner, as on the item cards. Last in the source, so the keyboard reaches the title first. Left off when the gallery shows only one kind, where it would repeat the filter. --}}
    @if (count($filters->kind) !== 1)
        <a href="{{ GalleryQuery::filterHref($filters, ['kind' => [Widgets::KIND]]) }}" class="absolute right-2 top-2 flex items-center gap-1.5 rounded border border-neutral-700 bg-black/80 px-2 py-1 text-sm text-neutral-200 transition-colors hover:border-neutral-500 active:border-neutral-400 hover:text-white active:text-white"><x-gallery.kind-icon :kind="Widgets::KIND" class="w-3.5" />Widget</a>
    @endif
</article>
