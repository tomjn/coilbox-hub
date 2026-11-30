@extends('layouts.app', ['title' => 'Maps - Moderation'])
@use('App\Domain\Moderation\MapModeration')
@use('App\Support\Ui')
@php
    $when = fn (string $at) => substr(str_replace('T', ' ', $at), 0, 16);
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="archives" :strength="0.08" />
    <x-moderation.nav current="maps" />
    <div class="relative z-10 {{ Ui::PAGE_READING }} flex flex-col gap-6 py-12">
        <x-ui.page-header title="Maps">Maps two clients disagree about, the most reported first. Find a map by name to edit its tags or feature it.</x-ui.page-header>

        <x-moderation.notice :state="session('mapsState')" />

        {{-- The way to reach one map's view, which is where the curated tags are edited. --}}
        <form class="flex flex-wrap gap-3" role="search">
            <label class="sr-only" for="find-a-map">Find a map by name</label>
            <input id="find-a-map" type="search" name="q" value="{{ $term }}" placeholder="Find a map by name" class="{{ Ui::FIELD }} w-auto min-w-0 flex-1">
            <button type="submit" class="{{ Ui::button('ghost') }}">Find it</button>
        </form>

        @if ($term !== '')
            @if ($matches === [])
                <p class="text-sm text-neutral-400">No map has a name containing &ldquo;{{ $term }}&rdquo;.</p>
            @else
                <ul class="flex flex-col gap-1">
                    @foreach ($matches as $match)
                        <li><a href="/moderation/maps/{{ $match['slug'] }}" class="{{ Ui::LINK }} text-sm">{{ $match['mapName'] }}</a></li>
                    @endforeach
                    @if (count($matches) === MapModeration::SEARCH_LIMIT)
                        <li class="text-sm text-neutral-400">The first {{ MapModeration::SEARCH_LIMIT }}. Type more of the name to narrow it.</li>
                    @endif
                </ul>
            @endif
        @endif

        <section class="flex flex-col gap-3" aria-labelledby="mod-disagreements">
        <h2 id="mod-disagreements" class="{{ Ui::SECTION_LABEL }}">Disagreements</h2>
        <p class="text-sm text-neutral-400">Two installs holding different bytes under one name is usually a corrupt or modified install, not a new release. Forget what the hub holds only when its stored facts are the odd one out.</p>

        @if ($conflicts === [])
            <p class="{{ Ui::CARD }} text-sm text-neutral-400">Nobody disagrees about anything.</p>
        @else
            <ul class="flex flex-col gap-4">
                @foreach ($conflicts as $map)
                    <li class="{{ Ui::CARD }} flex flex-col gap-3">
                        <div class="flex flex-wrap items-baseline justify-between gap-3">
                            <a href="/moderation/maps/{{ $map['slug'] }}" class="min-w-0 break-words text-lg font-medium hover:underline active:underline">{{ $map['mapName'] }}</a>
                            <span class="text-sm text-neutral-400">{{ count($map['reports']) === 1 ? 'One report.' : count($map['reports']).' reports.' }}</span>
                        </div>
                        <ul class="flex flex-col gap-1">
                            @foreach ($map['reports'] as $report)
                                <li class="flex flex-wrap items-baseline gap-x-4 gap-y-1 text-sm text-neutral-400">
                                    <span class="min-w-0 break-all text-neutral-300" title="{{ $report['sourceArchive'] }}">{{ $report['sourceArchive'] }}</span>
                                    <span title="{{ $report['heldSourceHash'] }}">held {{ substr($report['heldSourceHash'], 0, 12) }}</span>
                                    <span class="text-amber-400" title="{{ $report['reportedSourceHash'] }}">reported {{ substr($report['reportedSourceHash'], 0, 12) }}</span>
                                    @if ($report['reportedBy'])
                                        {{-- The picture trail is the one place that shows everything one account is behind. --}}
                                        <a href="/moderation/trail?account={{ $report['reportedBy'] }}" title="{{ $report['reportedBy'] }}" class="underline decoration-neutral-700 underline-offset-2 transition-colors hover:text-neutral-300 active:text-neutral-300">by {{ substr($report['reportedBy'], 0, 8) }}</a>
                                    @else
                                        <span>by an account that has closed</span>
                                    @endif
                                    <span>{{ $when($report['at']) }}</span>
                                </li>
                            @endforeach
                        </ul>
                        <div class="flex flex-wrap items-start justify-between gap-3">
                            <a href="/map/{{ $map['slug'] }}" class="{{ Ui::LINK }} text-sm">What the hub says about it</a>
                            {{-- Red, because the map leaves the catalog and nothing puts its curated tags back. --}}
                            <x-moderation.confirm label="Forget what the hub holds" :name="$map['mapName']" size="sm">
                                <p>Only when the facts the hub holds are the wrong ones. The map leaves the catalog until a client reports it again, and its curated tags go for good.</p>
                                <form method="post" action="/moderation/maps/clear">
                                    @csrf
                                    <input type="hidden" name="name" value="{{ $map['mapName'] }}">
                                    <button type="submit" name="map" value="{{ $map['id'] }}" class="{{ Ui::button('destructive', 'sm') }}">Yes, forget it<span class="sr-only"> about {{ $map['mapName'] }}</span></button>
                                </form>
                            </x-moderation.confirm>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
        </section>

        <section class="flex flex-col gap-3 border-t border-neutral-900 pt-6" aria-labelledby="mod-featured">
            <h2 id="mod-featured" class="{{ Ui::SECTION_LABEL }}">Featured</h2>
            <p class="text-sm text-neutral-400">A featured map sits above the rest of the catalog listing, whatever the reader has sorted by. Find a map above to feature it.</p>
            @if ($featured !== [])
                <ul class="flex flex-col gap-1.5">
                    @foreach ($featured as $row)
                        <li class="flex items-center justify-between gap-3 text-sm">
                            <a href="/moderation/maps/{{ $row['slug'] }}" class="min-w-0 break-words text-neutral-300 underline-offset-4 hover:underline active:underline">{{ $row['display_name'] ?? $row['map_name'] }}</a>
                            <x-moderation.toggle-form action="/moderation/maps/feature" :fields="['id' => $row['id'], 'slug' => $row['slug'], 'featured' => 'false']" label="Unfeature" :button-class="Ui::button('quiet', 'sm')" />
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="text-sm text-neutral-400">Nothing is featured right now.</p>
            @endif
        </section>
    </div>
</main>
@endsection
