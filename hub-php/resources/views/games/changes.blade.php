@extends('layouts.app', [
    'title' => $title,
    'description' => $metaDescription,
])

@use('App\Support\Ui')

@php
    $heading = Ui::SECTION_LABEL;
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="archives" :strength="0.05" />
    <div class="{{ Ui::PAGE_READING }} relative z-10 flex flex-col gap-8 py-12">
        <x-ui.page-header title="Release changes" :crumbs="[['label' => 'Games', 'href' => '/games'], ['label' => $gameTitle, 'href' => '/games/'.$shortname], ['label' => 'Release changes']]">
            Which units one release added, removed or changed compared with another.
            <x-slot:actions>
                <a href="/games/{{ $shortname }}/units" class="{{ Ui::button('ghost', 'md') }}">Every unit</a>
            </x-slot:actions>
        </x-ui.page-header>

        <div class="flex flex-col gap-4 border-b border-neutral-900 pb-6">
            @if (count($releases) < 2)
                <p class="text-sm text-neutral-400">{{ count($releases) === 0 ? 'The hub holds no releases of this game yet.' : 'The hub holds one release of this game, '.$releases[0].', so there is nothing to compare it with yet.' }}</p>
            @else
                <form action="/games/{{ $shortname }}/changes" class="flex flex-wrap items-end gap-3">
                    @foreach (['from' => ['changes-from', 'From release', $from], 'to' => ['changes-to', 'To release', $to]] as $name => [$id, $label, $chosen])
                        <div class="flex min-w-40 flex-1 flex-col gap-1.5">
                            <label for="{{ $id }}" class="text-sm text-neutral-300">{{ $label }}</label>
                            <select id="{{ $id }}" name="{{ $name }}" class="{{ Ui::FIELD }}">
                                @foreach ($releases as $release)
                                    <option value="{{ $release }}"@if ($release === $chosen) selected=""@endif>{{ $release }}</option>
                                @endforeach
                            </select>
                        </div>
                    @endforeach
                    <button type="submit" class="{{ Ui::button('primary', 'base') }}">Show changes</button>
                </form>
            @endif
        </div>

        @if ($from !== null && $to !== null)
            @if ($notices !== [])
                <ul class="flex flex-col gap-1 text-sm text-neutral-300">
                    @foreach ($notices as $note)
                        <li>{{ $note }}</li>
                    @endforeach
                </ul>
            @endif

            @if ($sameRelease)
                <p class="text-sm text-neutral-400">Both pickers name {{ $from }}. Choose two different releases to see what changed.</p>
            @elseif ($failed)
                <p class="text-sm text-red-400">The catalogue could not be read just now. Try again in a moment.</p>
            @else
                {{-- The four counts at a glance, each jumping to its list. A
                     count the hub cannot know says so rather than showing 0. --}}
                <h2 class="-mb-4 text-lg font-semibold text-neutral-100">From {{ $from }} to {{ $to }}</h2>
                <dl class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                    @foreach ([
                        ['Added', $changes['addedKnown'] ? count($changes['added']) : null, '#changes-added'],
                        ['Removed', $changes['removedKnown'] ? count($changes['removed']) : null, '#changes-removed'],
                        ['Changed', count($changes['changed']), '#changes-changed'],
                        ['Unchanged', $changes['unchanged'], null],
                    ] as [$name, $count, $target])
                        <div class="flex flex-col gap-1 rounded-md border border-neutral-800 bg-card px-4 py-3">
                            <dt class="text-sm text-neutral-400">{{ $name }}</dt>
                            <dd class="text-2xl font-semibold tabular-nums text-neutral-100">
                                @if ($count === null)
                                    <span class="text-base font-normal text-neutral-400">Not known</span>
                                @elseif ($target && $count > 0)
                                    <a href="{{ $target }}" class="underline decoration-neutral-600 underline-offset-4 hover:decoration-current">{{ number_format($count) }}</a>
                                @else
                                    {{ number_format($count) }}
                                @endif
                            </dd>
                        </div>
                    @endforeach
                </dl>

                <section class="flex flex-col gap-3" aria-labelledby="changes-added">
                    <h2 id="changes-added" class="{{ $heading }} scroll-mt-6">Added in <span class="normal-case">{{ $to }}</span>{{ $changes['addedKnown'] ? ' ('.count($changes['added']).')' : '' }}</h2>
                    @if (! $changes['addedKnown'])
                        <p class="text-sm text-neutral-400">The hub does not know that {{ $from }} was reported in full, so a unit {{ $to }} holds and {{ $from }} does not may only be missing from the report. Added units are not listed.</p>
                    @elseif ($added === [])
                        <p class="text-sm text-neutral-400">No unit was added.</p>
                    @else
                        <x-games.change-groups :groups="$added" :game="$shortname" :pictures="$pictures" />
                    @endif
                </section>

                <section class="flex flex-col gap-3" aria-labelledby="changes-removed">
                    <h2 id="changes-removed" class="{{ $heading }} scroll-mt-6">Removed in <span class="normal-case">{{ $to }}</span>{{ $changes['removedKnown'] ? ' ('.count($changes['removed']).')' : '' }}</h2>
                    @if (! $changes['removedKnown'])
                        <p class="text-sm text-neutral-400">The hub does not know that {{ $to }} was reported in full, so a unit {{ $from }} holds and {{ $to }} does not may only be missing from the report. Removed units are not listed.</p>
                    @elseif ($removed === [])
                        <p class="text-sm text-neutral-400">No unit was removed.</p>
                    @else
                        <x-games.change-groups :groups="$removed" :game="$shortname" :pictures="$pictures" />
                    @endif
                </section>

                <section class="flex flex-col gap-3" aria-labelledby="changes-changed">
                    <h2 id="changes-changed" class="{{ $heading }} scroll-mt-6">Changed ({{ count($changes['changed']) }})</h2>
                    @if ($changed === [])
                        <p class="text-sm text-neutral-400">No unit that both releases hold has changed.</p>
                    @else
                        <x-games.change-groups :groups="$changed" :game="$shortname" mode="changed" :from="$from" :to="$to" :labels="$labels" :faction-names="$factionNames" :pictures="$pictures" />
                    @endif
                </section>

                <p class="text-sm text-neutral-400">A unit counts as added or removed when one release holds a record of it and the other does not. Added units are listed only when the older release was reported in full, and removed units only when the newer one was.</p>
            @endif
        @endif
    </div>
</main>
@endsection
