@extends('layouts.app')

@php
    use App\Domain\Container\Container;
    use App\Domain\Gallery\GalleryQuery;
    use App\Domain\Gallery\Labels;
    use App\Domain\Skins\Skins;
    use App\Domain\Widgets\Widgets;
    use App\Support\Ui;
    $chip = fn (bool $active) => $active
        ? 'rounded-full bg-neutral-100 px-3 py-1 text-sm font-medium text-neutral-900'
        : 'rounded-full border border-neutral-700 px-3 py-1 text-sm text-neutral-300 transition-colors hover:border-neutral-500 active:border-neutral-400 hover:text-white active:text-white';
    $rowLabel = 'w-12 shrink-0 text-sm uppercase tracking-wide text-neutral-400';
    $cards = $page['cards'];
@endphp

@push('head')
    @vite('resources/js/gallery/index.ts')
@endpush

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    {{-- Fainter than the landing page's, behind a grid of real content. --}}
    <x-ui.art-backdrop drawing="hub" :strength="0.07" />
    {{-- Wider only from the width where a fourth column fits without cards getting narrower than three had at 64rem (#734). --}}
    <div class="relative z-10 mx-auto flex w-full max-w-5xl flex-col gap-8 px-6 py-12 min-[85rem]:max-w-[88rem]">
        <x-ui.page-header :title="$heading">
            Made by other players. Importing needs no account. Host a widget or a skin yourself? <a href="/widgets/new" class="{{ Ui::LINK }}">Add a widget</a> or <a href="/skins/new" class="{{ Ui::LINK }}">add a skin</a>.
        </x-ui.page-header>

        <form class="group flex gap-2" action="/gallery" data-busy-form>
            @foreach ($filters->kind as $kind)<input type="hidden" name="kind" value="{{ $kind }}">@endforeach
            @if ($filters->game !== null)<input type="hidden" name="game" value="{{ $filters->game }}">@endif
            @if ($filters->map !== null)<input type="hidden" name="map" value="{{ $filters->map }}">@endif
            @foreach ($filters->tag as $tag)<input type="hidden" name="tag" value="{{ $tag }}">@endforeach
            @foreach ($filters->author as $author)<input type="hidden" name="author" value="{{ $author }}">@endforeach
            @foreach ($filters->account as $account)<input type="hidden" name="account" value="{{ $account }}">@endforeach
            @if ($filters->sort !== 'newest')<input type="hidden" name="sort" value="{{ $filters->sort }}">@endif
            <input id="gallery-q" type="search" name="q" aria-keyshortcuts="/" aria-label="Search titles and descriptions" value="{{ $filters->q ?? '' }}" placeholder="Search titles and descriptions" class="{{ Ui::FIELD }}">
            <button type="submit" class="{{ Ui::button('ghost', 'base', 'shrink-0') }}">Search</button>
        </form>

        <nav class="flex flex-col gap-3 border-b border-neutral-900 pb-6">
            {{-- A kind with no items has no chip unless it is picked, so an old link can still clear it. $facets['kinds'] holds widget and skin when one is listed. --}}
            @php $kindChips = array_filter([...Container::GALLERY_KINDS, Widgets::KIND, Skins::KIND], fn ($kind) => in_array($kind, $filters->kind, true) || in_array($kind, $facets['kinds'], true)); @endphp
            @if ($kindChips !== [])
                <div class="flex flex-wrap items-baseline gap-2">
                    <span class="{{ $rowLabel }}">Kind</span>
                    @foreach ($kindChips as $kind)
                        @php $active = in_array($kind, $filters->kind, true); @endphp
                        <a href="{{ GalleryQuery::filterHref($filters, ['kind' => $active ? [] : [$kind]]) }}" class="{{ $chip($active) }}">{{ Labels::kindPlural($kind) }}</a>
                    @endforeach
                </div>
            @endif

            @if (count($facets['games']) > 1 || $filters->game !== null)
                <div class="flex flex-wrap items-baseline gap-2">
                    <span class="{{ $rowLabel }}">Game</span>
                    @foreach ($facets['games'] as $game)
                        <a href="{{ GalleryQuery::filterHref($filters, ['game' => $filters->game === $game ? null : $game]) }}" class="{{ $chip($filters->game === $game) }}">{{ $game }}</a>
                    @endforeach
                </div>
            @endif

            @if (count($facets['maps']) > 1 || $filters->map !== null)
                <div class="flex flex-wrap items-baseline gap-2">
                    <span class="{{ $rowLabel }}">Map</span>
                    @foreach ($facets['maps'] as $map)
                        <a href="{{ GalleryQuery::filterHref($filters, ['map' => $filters->map === $map ? null : $map]) }}" class="{{ $chip($filters->map === $map) }}">{{ $map }}</a>
                    @endforeach
                </div>
            @endif

            @if ($filters->tag !== [])
                <div class="flex flex-wrap items-baseline gap-2">
                    <span class="{{ $rowLabel }}">Tag</span>
                    @foreach ($filters->tag as $tag)
                        <a href="{{ GalleryQuery::filterHref($filters, ['tag' => array_values(array_diff($filters->tag, [$tag]))]) }}" class="{{ $chip(true) }}">{{ $tag }}</a>
                    @endforeach
                </div>
            @endif

            @if ($filters->author !== [] || $accounts !== [])
                <div class="flex flex-wrap items-baseline gap-2">
                    <span class="{{ $rowLabel }}">By</span>
                    @foreach ($accounts as $account)
                        <a href="{{ GalleryQuery::filterHref($filters, ['account' => array_values(array_diff($filters->account, [$account['id']]))]) }}" class="{{ $chip(true) }}">{{ $account['name'] }}</a>
                    @endforeach
                    @foreach ($filters->author as $author)
                        <a href="{{ GalleryQuery::filterHref($filters, ['author' => array_values(array_diff($filters->author, [$author]))]) }}" class="{{ $chip(true) }}">{{ $author }}</a>
                    @endforeach
                </div>
            @endif

            <div class="flex flex-wrap items-baseline gap-2">
                <span class="{{ $rowLabel }}">Sort</span>
                @foreach (['newest' => 'Newest', 'title' => 'Title'] as $sort => $label)
                    <a href="{{ GalleryQuery::filterHref($filters, ['sort' => $sort]) }}" @if ($filters->sort === $sort) aria-current="true" @endif class="{{ $chip($filters->sort === $sort) }}">{{ $label }}</a>
                @endforeach
            </div>
        </nav>

        @if ($page['error'] !== null)
            <p class="text-sm text-red-400">The gallery could not be read just now. Try again in a moment.</p>
        @elseif ($cards === [] && $page['count'] > 0)
            <div class="rounded-md border border-neutral-800 bg-card p-8 text-center">
                <x-ui.unit-art :game="$filters->game" class="mx-auto mb-4 w-32" />
                <p class="text-sm text-neutral-400">That page is past the last item.</p>
                <a class="mt-3 inline-block text-sm {{ Ui::LINK }}" href="{{ GalleryQuery::filterHref($filters, ['page' => 1]) }}">Back to the first page</a>
            </div>
        @elseif ($cards === [])
            @php $filtered = ! $filters->isUnfiltered(); @endphp
            <div class="flex flex-col items-center gap-4 rounded-md border border-neutral-800 bg-card p-8 text-center">
                <x-ui.unit-art :game="$filters->game" class="w-40" />
                <p class="text-neutral-300">{{ $filtered ? 'Nothing matches that yet.' : 'Nothing has been published yet.' }}</p>
                <div class="flex flex-wrap justify-center gap-3">
                    @if ($filtered)
                        <a href="/gallery" class="{{ Ui::button('ghost', 'base') }}">Clear the filters</a>
                    @endif
                    <a href="/publish" class="{{ Ui::button($filtered ? 'quiet' : 'primary', 'base') }}">{{ $filtered ? 'Publish something' : 'Publish the first thing' }}</a>
                </div>
            </div>
        @else
            @unless ($filters->isUnfiltered())
                <p class="text-sm text-neutral-400" role="status">{{ number_format($page['count']) }} {{ $page['count'] === 1 ? 'match' : 'matches' }}</p>
            @endunless
            <ul class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 min-[85rem]:grid-cols-4">
                @foreach ($cards as $card)
                    <li>
                        @if (isset($card['widget']))
                            <x-gallery.listing-card :listing="$card['widget']" :kind="\App\Domain\Widgets\Widgets::KIND" :filters="$filters" />
                        @elseif (isset($card['skin']))
                            <x-gallery.listing-card :listing="$card['skin']" :kind="\App\Domain\Skins\Skins::KIND" :filters="$filters" />
                        @else
                            @php $item = $card['item']; @endphp
                            <x-gallery.item-card :item="$item" :filters="$filters" :origin="$origin"
                                :picture="$item['map_name'] ? ($page['pictures'][$item['map_name']] ?? null) : null"
                                :shape="$page['shapes'][$item['id']] ?? null"
                                :counts="$page['counts'][$item['id']] ?? null"
                                :units="$page['units'][$item['id']] ?? null"
                                :title="$page['titles'][$item['id']] ?? null" />
                        @endif
                    </li>
                @endforeach
            </ul>

            @if ($lastPage > 1)
                <nav aria-label="Pages" class="grid grid-cols-3 items-center text-sm text-neutral-400">
                    <span>
                        @if ($filters->page > 1)
                            <a href="{{ GalleryQuery::filterHref($filters, ['page' => $filters->page - 1]) }}" rel="prev" class="{{ Ui::button('ghost', 'base', 'inline-block') }}">Newer</a>
                        @endif
                    </span>
                    <span class="text-center">Page {{ $filters->page }} of {{ $lastPage }}</span>
                    <span class="text-right">
                        @if ($filters->page < $lastPage)
                            <a href="{{ GalleryQuery::filterHref($filters, ['page' => $filters->page + 1]) }}" rel="next" class="{{ Ui::button('ghost', 'base', 'inline-block') }}">Older</a>
                        @endif
                    </span>
                </nav>
            @endif
        @endif
    </div>
</main>
@endsection

@push('scripts')
    <script>
        // "/" jumps to the search box, unless the reader is typing somewhere.
        document.addEventListener('keydown', (event) => {
            if (event.key !== '/' || event.defaultPrevented || event.isComposing) return;
            if (event.ctrlKey || event.metaKey || event.altKey) return;
            const target = event.target instanceof HTMLElement ? event.target : null;
            if (target && (target.isContentEditable || ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))) return;
            const input = document.getElementById('gallery-q');
            if (!(input instanceof HTMLInputElement)) return;
            event.preventDefault();
            input.focus();
            input.select();
        });
        // Marks the form busy while the next page loads, and clears it when the
        // browser brings this page back from its history cache.
        for (const form of document.querySelectorAll('[data-busy-form]')) {
            form.addEventListener('submit', () => form.setAttribute('aria-busy', 'true'));
        }
        window.addEventListener('pageshow', (event) => {
            if (event.persisted) document.querySelectorAll('[data-busy-form]').forEach((form) => form.removeAttribute('aria-busy'));
        });
    </script>
@endpush
