@extends('layouts.app')
@use('App\Domain\Games\Download')
@use('App\Domain\Games\Js', 'GamesJs')
@use('App\Domain\Maps\Js')
@use('App\Domain\Maps\Labels')
@use('App\Support\Ui')
@php
    // The column the words are set in. Applied per block, because the terrain spans the window.
    $column = 'mx-auto w-full max-w-3xl px-6';
    $players = Labels::players(count($facts['points']['start'] ?? []));
    $wind = Labels::wind($facts['min_wind'] ?? null, $facts['max_wind'] ?? null);
    $term = 'text-sm uppercase tracking-wide text-neutral-400';
    $value = 'text-sm text-neutral-100';
    $downloads = Download::readDownloads($facts['downloads'] ?? []);
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    {{-- Faint: the minimap is the page, and a backdrop competing with terrain makes it harder to read. --}}
    <x-ui.art-backdrop drawing="skirmish" :strength="0.05" />
    <div class="relative z-10 flex w-full flex-col gap-8 py-12">
        {{-- The best source is one click from the top, because getting the map is what most visitors came for. --}}
        <x-ui.page-header :title="$title" :crumbs="[['label' => 'Maps', 'href' => '/maps'], ['label' => $title]]" class="{{ $column }}">
            {{-- The canonical name, which is what a lobby shows, whenever the archive gave a friendlier one. --}}
            @if ($title !== $mapName)
                <p class="break-words text-sm">{{ $mapName }}</p>
            @endif
            @if ($facts['description'] ?? null)
                <p class="whitespace-pre-wrap">{{ $facts['description'] }}</p>
            @endif
            @if ($downloads !== [] || $canEdit)
                <x-slot:actions>
                    @if ($downloads !== [])
                        <a href="/map/{{ $slug }}/download/0" rel="nofollow noreferrer" class="{{ Ui::button('primary', 'base', 'inline-flex items-center gap-2') }}"><x-icon name="download" class="size-4" />{{ $downloads[0]['kind'] === 'github' ? 'Releases on GitHub' : 'Download' }}</a>
                    @endif
                    @if ($canEdit)
                        <a href="/map/{{ $slug }}/edit" class="{{ Ui::button('ghost') }}">Edit this map</a>
                    @endif
                </x-slot:actions>
            @endif
        </x-ui.page-header>

        {{-- Where the hub holds a height overlay the terrain takes the figure's place once drawn. Most maps stay flat. --}}
        @if ($preview)
            <x-maps.preview :preview="$preview" :column="$column">
                <x-maps.figure :name="$mapName" :map="$facts" :points="$facts['points']" :picture="$picture" />
            </x-maps.preview>
        @else
            <div class="{{ $column }}"><x-maps.figure :name="$mapName" :map="$facts" :points="$facts['points']" :picture="$picture" /></div>
        @endif

        <div class="{{ $column }} flex flex-col gap-8">
            <dl class="grid grid-cols-2 gap-6 border-t border-neutral-900 pt-6 sm:grid-cols-4">
                <div class="flex flex-col gap-1"><dt class="{{ $term }}">Size</dt><dd class="{{ $value }}">{{ Labels::size($facts['width_elmos'], $facts['height_elmos']) }}</dd></div>
                @if ($players)
                    <div class="flex flex-col gap-1"><dt class="{{ $term }}">Players</dt><dd class="{{ $value }}">{{ $players }}</dd></div>
                @endif
                @if ($wind)
                    <div class="flex flex-col gap-1"><dt class="{{ $term }}">Wind</dt><dd class="{{ $value }}">{{ $wind }}</dd></div>
                @endif
                @if (($facts['tidal_strength'] ?? null) !== null)
                    <div class="flex flex-col gap-1"><dt class="{{ $term }}">Tidal</dt><dd class="{{ $value }}">{{ Js::number($facts['tidal_strength']) }}</dd></div>
                @endif
                {{-- Only when the archive says so outright. Saying "some" otherwise would be the hub making it up. --}}
                @if ($facts['void_water'] ?? false)
                    <div class="flex flex-col gap-1"><dt class="{{ $term }}">Water</dt><dd class="{{ $value }}">None</dd></div>
                @endif
                @if ($downloadCounts)
                    <div class="flex flex-col gap-1"><dt class="{{ $term }}">Downloads</dt><dd class="{{ $value }}">{{ number_format($downloadCounts['total']) }}, {{ number_format($downloadCounts['last30']) }} in the last 30 days</dd></div>
                @endif
                @if (($facts['authors'] ?? []) !== [])
                    <div class="flex flex-col gap-1"><dt class="{{ $term }}">Made by</dt><dd class="{{ $value }}">
                        <ul class="flex flex-col gap-0.5">
                            @foreach ($facts['authors'] as $author)
                                <li><a class="{{ Ui::LINK }}" href="/maps?author={{ GamesJs::encodeURIComponent($author['key']) }}">{{ $author['name'] }}</a></li>
                            @endforeach
                        </ul>
                    </dd></div>
                @endif
            </dl>

            @if (($facts['tags'] ?? []) !== [])
                <ul class="flex flex-wrap gap-1.5">
                    @foreach ($facts['tags'] as $tag)
                        <li><a class="inline-block rounded bg-neutral-900 px-2 py-1 text-sm text-neutral-400 transition-colors hover:text-neutral-200 active:text-neutral-200" href="/maps?tag={{ GamesJs::encodeURIComponent($tag) }}">{{ $tag }}</a></li>
                    @endforeach
                </ul>
            @endif

            <x-maps.downloads :downloads="$downloads" :slug="$slug" />

            <x-maps.mirrors :links="$mirrors" />

            @if ($replayCount > 0)
                <section class="flex flex-col gap-4 border-t border-neutral-900 pt-6">
                    <div class="flex flex-wrap items-baseline justify-between gap-3">
                        <h2 class="text-xl font-semibold tracking-tight">Replays</h2>
                        <a href="{{ \App\Domain\Replays\ReplayList::href([], ['map' => $mapName]) }}" class="py-1 text-sm {{ Ui::LINK }}">{{ $replayCount === 1 ? 'See the 1 shared match on this map' : 'See the '.$replayCount.' shared matches on this map' }}</a>
                    </div>
                    @if ($replayTotals)
                        <x-maps.replay-totals :totals="$replayTotals" :title="$title" :heat="$heat" :base="'/map/'.rawurlencode($slug)" />
                        <x-maps.milestone-times :times="$milestoneTimes" :action="'/map/'.rawurlencode($slug)" :heat="is_string(request()->query('heat')) ? request()->query('heat') : null" />
                    @endif
                </section>
            @endif

            <x-maps.played-on :map-name="$mapName" :items="$played" :picture="$picture" :origin="$origin" />

            {{-- The rare actions, together at the foot of the page. --}}
            <div class="flex flex-col gap-4 border-t border-neutral-900 pt-6">
                <x-maps.ownership-ask :slug="$slug" :targets="$ownershipTargets" />

                <x-maps.report-button :map-id="$mapId" :slug="$slug" :state="session('mapReport')" />
            </div>
        </div>
    </div>
</main>
@endsection

@push('scripts')
    @vite('resources/js/maps/page.js')
@endpush
