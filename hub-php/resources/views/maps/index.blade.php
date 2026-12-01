@extends('layouts.app', [
    'title' => 'Maps',
    'description' => 'Browse the maps the hub holds facts about, by size, tag, author or name.',
])
@use('App\Domain\Gallery\GalleryQuery')
@use('App\Domain\Maps\Listing')
@use('App\Support\Ui')
@php
    $step = 'flex min-h-9 min-w-9 items-center justify-center rounded-md border border-neutral-800 px-2 transition-colors hover:border-neutral-600 active:border-neutral-500 hover:text-neutral-200 active:text-neutral-200';
    $filtered = Listing::isFiltered($filters);
    $empty = 'mt-3 inline-block text-sm '.Ui::LINK;
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    {{-- Faint, because a page of minimaps is a page of terrain. --}}
    <x-ui.art-backdrop drawing="skirmish" :strength="0.05" />
    {{-- Edge to edge, so a wide screen gets more maps to a row. The heading keeps the readable width. --}}
    <div class="relative z-10 flex w-full flex-col gap-8 px-6 py-12">
        <x-ui.page-header title="Maps" class="max-w-5xl">
            <p>What the hub knows about the maps people play on, from the archives themselves. <a class="{{ Ui::LINK }}" href="/add">Want to add your own map?</a></p>
        </x-ui.page-header>

        {{-- First, so search is in reach on a phone without scrolling past the rows below. --}}
        <x-maps.filter-bar :filters="$filters" />

        @foreach ([['featured', 'Featured', 'View all featured', '/maps?featured=1'], ['uploaded', 'Newest uploads', 'View all new uploads', '/maps?sort=uploaded']] as [$key, $heading, $linkText, $href])
            <x-maps.section :title="$heading" :more-href="$href" :more-label="$linkText" :maps="$sections[$key]['maps'] ?? []" :pictures="$sections[$key]['pictures'] ?? []" />
        @endforeach

        @if ($error)
            <p class="text-sm text-red-400">The catalog could not be read just now. Try again in a moment.</p>
        @elseif ($maps === [])
            {{-- Past the last page is told apart from no match: paging one step past the end is routine. --}}
            <div class="rounded-md border border-neutral-800 bg-card p-8 text-center">
                <x-ui.unit-art class="mx-auto mb-4 w-32" />
                @if ($count > 0)
                    <p class="text-sm text-neutral-400">That page is past the last map.</p>
                    <a class="{{ $empty }}" href="{{ Listing::filterHref($filters, ['page' => 1]) }}">Back to the first page</a>
                @else
                    <p class="text-sm text-neutral-400">{{ $filtered ? 'No map matches that.' : 'The hub holds facts about no maps yet.' }}</p>
                    @if ($filtered)
                        <a class="{{ $empty }}" href="/maps">Clear the filters</a>
                    @endif
                @endif
            </div>
        @else
            {{-- Says what the grid holds and how much of it there is before the first card. --}}
            <section class="flex flex-col gap-4" aria-labelledby="maps-results">
                <h2 id="maps-results" class="flex flex-wrap items-baseline gap-x-3 text-xl font-semibold">
                    {{ $filtered ? 'Matching maps' : 'All maps' }}
                    <span class="text-sm font-normal text-neutral-400">{{ number_format($count) }} {{ $count === 1 ? 'map' : 'maps' }}</span>
                </h2>
                <ul class="grid gap-4 grid-cols-[repeat(auto-fill,minmax(min(200px,calc(50%_-_8px)),1fr))]">
                    @foreach ($maps as $index => $map)
                        @if (isset($pictures[$map['map_name']]))
                            {{-- The first twelve fill the first screen on most displays, so those load with the page. --}}
                            <li><x-maps.card :map="$map" :picture="$pictures[$map['map_name']]" :eager="$index < 12" :heading-level="3" /></li>
                        @endif
                    @endforeach
                </ul>
            </section>

            <nav aria-label="Pages" class="flex flex-col items-center gap-3 text-sm text-neutral-400">
                <ul class="flex flex-wrap items-center justify-center gap-1.5">
                    @if ($filters['page'] > 1)
                        <li><a class="{{ $step }}" href="{{ Listing::filterHref($filters, ['page' => $filters['page'] - 1]) }}"><span class="transition-opacity">Previous</span></a></li>
                    @endif
                    @foreach (GalleryQuery::pageNumbers($filters['page'], $lastPage) as $number)
                        @if ($number === GalleryQuery::PAGE_GAP)
                            {{-- Not a control, so not in the tab order and not read out. --}}
                            <li aria-hidden="true" class="px-1">&hellip;</li>
                        @elseif ($number === $filters['page'])
                            <li><span aria-current="page" class="{{ $step }} border-neutral-600 bg-neutral-900 text-neutral-100">{{ $number }}</span></li>
                        @else
                            <li><a class="{{ $step }}" href="{{ Listing::filterHref($filters, ['page' => $number]) }}"><span class="transition-opacity">{{ $number }}</span></a></li>
                        @endif
                    @endforeach
                    @if ($filters['page'] < $lastPage)
                        <li><a class="{{ $step }}" href="{{ Listing::filterHref($filters, ['page' => $filters['page'] + 1]) }}"><span class="transition-opacity">Next</span></a></li>
                    @endif
                </ul>
                <p>Page {{ $filters['page'] }} of {{ $lastPage }}, {{ $count === 1 ? '1 map' : $count.' maps' }}</p>
            </nav>
        @endif
    </div>
</main>
@endsection

@push('scripts')
    @vite('resources/js/maps/listing.js')
@endpush
