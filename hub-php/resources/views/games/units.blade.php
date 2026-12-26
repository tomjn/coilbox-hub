@extends('layouts.app', ['title' => $title, 'description' => $description])

@use('App\Support\Markdown')
@use('App\Support\Ui')

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="archives" :strength="0.05" />
    <div class="{{ Ui::PAGE_READING }} relative z-10 flex flex-col gap-8 py-12">
        <x-ui.page-header title="Units" :crumbs="[['label' => 'Games', 'href' => '/games'], ['label' => $gameTitle, 'href' => '/games/'.$shortname], ['label' => 'Units']]">
            Every unit this game ships. Open one for its stats, renders and what it builds.
            <x-slot:actions>
                <a href="/games/{{ $shortname }}/tree" class="{{ Ui::button('ghost', 'md') }}">Build tree</a>
                <a href="/games/{{ $shortname }}/changes" class="{{ Ui::button('ghost', 'md') }}">Release changes</a>
            </x-slot:actions>
        </x-ui.page-header>

        {{-- A GET to this same route, so submitting it produces the URL the
             filters describe. The faction is a set of links above, not a form
             field, since a side is what you are looking at. --}}
        <div class="flex flex-col gap-4 border-b border-neutral-900 pb-6">
            @if (count($game['factions']) > 1)
                <x-games.faction-toggles :options="$factionOptions" />
            @endif
            @if ($chosenFaction && (($chosenFaction['tagline'] ?? null) || ($chosenFaction['description'] ?? null)))
                <section class="flex flex-col gap-2" aria-labelledby="faction-about">
                    <h2 id="faction-about" class="text-lg font-semibold text-neutral-100">{{ $chosenFaction['name'] }}</h2>
                    @if ($chosenFaction['tagline'] ?? null)
                        <p class="text-neutral-400">{{ $chosenFaction['tagline'] }}</p>
                    @endif
                    @if ($chosenFaction['description'] ?? null)
                        <div class="markdown">{!! Markdown::html($chosenFaction['description']) !!}</div>
                    @endif
                </section>
            @endif
            <form action="/games/{{ $shortname }}/units" role="search" class="flex flex-wrap items-end gap-3">
                <div class="flex min-w-48 flex-1 flex-col gap-1.5">
                    <label for="units-q" class="text-sm text-neutral-300">Search {{ $chosenFaction ? $chosenFaction['name'].' units' : 'units' }}</label>
                    <input id="units-q" type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Name or id" class="{{ Ui::FIELD }}"/>
                </div>
                @if ($filters['faction'])
                    <input type="hidden" name="faction" value="{{ $filters['faction'] }}"/>
                @endif
                <button type="submit" class="{{ Ui::button() }}">Search</button>
                @if ($retiredHeld)
                    <label class="flex basis-full items-center gap-2 text-sm text-neutral-300">
                        <input type="checkbox" name="retired" value="1" @checked($filters['retired']) class="size-4"/>Include retired units
                    </label>
                @endif
            </form>
        </div>

        @if ($grid['error'])
            <p class="text-sm text-red-400">The catalogue could not be read just now. Try again in a moment.</p>
        @elseif ($grid['units'] === [])
            <div class="flex flex-col items-center gap-3 rounded-md border border-neutral-800 bg-card p-8 text-center">
                <x-ui.unit-art :game="$shortname" class="w-32" />
                @if ($grid['count'] > 0)
                    <p class="text-sm text-neutral-300">That page is past the last unit.</p>
                    <a class="{{ Ui::LINK }} text-sm" href="{{ $firstHref }}">Go to the first page</a>
                @elseif ($filters['q'] || $filters['retired'] || $filters['faction'])
                    <p class="text-sm text-neutral-300">
                        @if ($filters['q'])
                            No unit matches &ldquo;{{ $filters['q'] }}&rdquo;.
                        @else
                            No unit matches that.
                        @endif
                    </p>
                    <p class="text-sm text-neutral-400">Check the spelling, or search for part of the name.</p>
                    @if ($filters['q'])
                        <a class="{{ Ui::LINK }} text-sm" href="{{ $clearHref }}">Clear the search</a>
                    @else
                        <a class="{{ Ui::LINK }} text-sm" href="/games/{{ $shortname }}/units">Show every unit</a>
                    @endif
                @else
                    <p class="text-sm text-neutral-300">Nobody has reported this game&rsquo;s units yet.</p>
                    <p class="text-sm text-neutral-400">Units appear here once somebody plays the game with Coilbox.</p>
                @endif
            </div>
        @else
            <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 text-sm text-neutral-400">
                <p>
                    @if ($pages === [])
                        {{ number_format($grid['count']) }} {{ $grid['count'] === 1 ? 'unit' : 'units' }}
                    @else
                        {{ number_format($shown['from']) }} to {{ number_format($shown['to']) }} of {{ number_format($grid['count']) }} units
                    @endif
                    @if ($filters['q'])
                        matching &ldquo;{{ $filters['q'] }}&rdquo;
                    @endif
                </p>
                @if ($filters['q'] || $filters['retired'])
                    <a class="{{ Ui::LINK }}" href="{{ $clearHref }}">Clear search</a>
                @endif
            </div>
            <ul class="grid grid-cols-3 gap-3 sm:grid-cols-4 md:grid-cols-6 lg:grid-cols-8">
                @foreach ($grid['units'] as $index => $entry)
                    <x-games.unit-card :game="$shortname" :unit="$entry['unit']" :picture="$entry['picture']" :eager="$index < 16" />
                @endforeach
            </ul>

            @if ($pages !== [])
                <nav aria-label="Pages" class="flex flex-wrap items-center justify-center gap-1 text-sm text-neutral-300">
                    @php $step = 'inline-flex min-h-11 min-w-11 items-center justify-center rounded-md px-3'; @endphp
                    @if ($previous)
                        <a class="{{ $step }} hover:bg-neutral-900 hover:text-white active:bg-neutral-900" href="{{ $previous }}" rel="prev">Previous<span class="sr-only"> page</span></a>
                    @endif
                    @foreach ($pages as $page)
                        @if (isset($page['gap']))
                            <span aria-hidden="true" class="px-1 text-neutral-500">&hellip;</span>
                        @elseif ($page['current'])
                            <span aria-current="page" class="{{ $step }} border border-neutral-600 bg-neutral-900 text-white">{{ $page['number'] }}</span>
                        @else
                            <a class="{{ $step }} hover:bg-neutral-900 hover:text-white active:bg-neutral-900" href="{{ $page['href'] }}"><span class="sr-only">Page </span>{{ $page['number'] }}</a>
                        @endif
                    @endforeach
                    @if ($next)
                        <a class="{{ $step }} hover:bg-neutral-900 hover:text-white active:bg-neutral-900" href="{{ $next }}" rel="next">Next<span class="sr-only"> page</span></a>
                    @endif
                </nav>
            @endif
        @endif
    </div>
</main>
@endsection
