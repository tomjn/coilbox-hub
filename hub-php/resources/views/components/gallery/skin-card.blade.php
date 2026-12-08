@props(['skin', 'filters'])
@use('App\Domain\Gallery\GalleryQuery')
@use('App\Domain\Skins\Skins')
<article class="relative flex h-full flex-col overflow-hidden rounded-md border border-neutral-800 bg-card">
    {{-- The same 3:2 box as the other cards' art, with the kind plate when there is no picture, so a row of cards lines up. --}}
    @if ($skin['image_url'] !== null)
        <a href="{{ Skins::pagePath($skin['id']) }}" class="block" tabindex="-1" aria-hidden="true"><div class="aspect-[3/2] w-full shrink-0 overflow-hidden border-b border-neutral-800 bg-black"><img src="{{ $skin['image_url'] }}" alt="" loading="lazy" decoding="async" class="size-full object-cover"></div></a>
    @else
        <div aria-hidden="true" class="flex aspect-[3/2] w-full shrink-0 items-center justify-center border-b border-neutral-800 bg-neutral-900"><x-gallery.kind-icon :kind="Skins::KIND" class="w-10 text-neutral-700" /></div>
    @endif
    <div class="flex flex-1 flex-col gap-3 p-5">
        <h2 class="min-w-0 break-words text-base font-medium leading-snug">
            <a href="{{ Skins::pagePath($skin['id']) }}" class="hover:underline active:underline">{{ $skin['title'] }}</a>
        </h2>

        @if ($skin['description'] !== null)
            <p class="line-clamp-3 break-words text-sm text-neutral-400">{{ $skin['description'] }}</p>
        @endif

        @if ($skin['author'] !== null)
            <dl class="mt-auto flex flex-wrap gap-x-4 gap-y-1 text-sm text-neutral-400">
                <div class="flex min-w-0 gap-1.5"><dt class="sr-only">Author</dt><dd class="break-words">by <a href="{{ GalleryQuery::filterHref($filters, ['author' => [$skin['author']]]) }}" class="hover:text-neutral-200 active:text-neutral-200">{{ $skin['author'] }}</a></dd></div>
            </dl>
        @endif
    </div>
    {{-- Over the plate's corner and last in the source, as on the widget card. --}}
    @if (count($filters->kind) !== 1)
        <a href="{{ GalleryQuery::filterHref($filters, ['kind' => [Skins::KIND]]) }}" class="absolute right-2 top-2 flex items-center gap-1.5 rounded border border-neutral-700 bg-black/80 px-2 py-1 text-sm text-neutral-200 transition-colors hover:border-neutral-500 active:border-neutral-400 hover:text-white active:text-white"><x-gallery.kind-icon :kind="Skins::KIND" class="w-3.5" />Skin</a>
    @endif
</article>
