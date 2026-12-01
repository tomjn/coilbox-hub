@extends('layouts.app', [
    'title' => 'Replays',
    'description' => 'Match replays that players shared from Coilbox, by game, map, player, length and date.',
])
@use('App\Domain\Replays\ReplayList')
@php
    $empty = 'mt-3 inline-block py-1 text-sm text-neutral-300 underline-offset-4 hover:underline active:underline';
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="skirmish" :strength="0.05" />
    <div class="relative z-10 flex flex-col gap-8 py-12 {{ App\Support\Ui::PAGE_WIDE }}">
        <x-ui.page-header title="Replays">
            <p>Matches that players shared from Coilbox, newest first. Each one is checked against its replay file.</p>
            <p class="mt-1 text-sm">To analyse them yourself, <a class="{{ App\Support\Ui::LINK }}" href="/replays/data">download the replay data</a>.</p>
        </x-ui.page-header>

        <x-replays.filter-bar :filters="$filters" :options="$options" :player="$player" :player-hidden="$playerHidden" />

        @if ($replays === [])
            {{-- Past the last page is told apart from no match: paging one step past the end is routine. --}}
            <div class="rounded-md border border-neutral-800 bg-card p-8 text-center">
                @if ($count > 0)
                    <p class="text-sm text-neutral-400">That page is past the last replay.</p>
                    <a class="{{ $empty }}" href="{{ ReplayList::href($filters) }}">Back to the first page</a>
                @elseif (ReplayList::isFiltered($filters))
                    <x-ui.unit-art class="mx-auto mb-4 w-48" />
                    <p class="text-sm text-neutral-400">No replay matches that.</p>
                    <a class="{{ $empty }}" href="/replays">Clear the filters</a>
                @else
                    <x-ui.unit-art class="mx-auto mb-4 w-48" />
                    <p class="text-sm text-neutral-400">Nobody has shared a replay yet. Replays shared from Coilbox appear here.</p>
                @endif
            </div>
        @else
            <ul class="grid grid-cols-[repeat(auto-fill,minmax(16rem,1fr))] gap-4">
                @foreach ($replays as $replay)
                    <li><x-replays.card :replay="$replay" :map="$maps[$replay['map']] ?? null" /></li>
                @endforeach
            </ul>

            <x-replays.pages :page="$filters['page']" :last="$lastPage" :count="$count" :href="fn (int $page) => ReplayList::href($filters, ['page' => $page])" />
        @endif
    </div>
</main>
@endsection

@push('scripts')
    @vite('resources/js/maps/listing.js')
@endpush
