@extends('layouts.app', ['ogType' => 'website'])

@use('App\Domain\Games\UnitRelease')
@use('App\Support\Ui')

@php
    $chipOn = 'rounded-md border border-neutral-600 bg-neutral-900 px-3 py-1.5 text-sm text-neutral-100';
    $heading = Ui::SECTION_LABEL;
    $badge = 'rounded bg-neutral-900 px-2 py-1';
    $compareReleases = count($page['versions']) >= 2;
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="{{ Ui::PAGE_READING }} flex flex-col gap-8 py-12">
        <x-ui.breadcrumb :crumbs="[
            ['label' => 'Games', 'href' => '/games'],
            ['label' => $gameName, 'href' => '/games/'.$shortname],
            ['label' => 'Units', 'href' => '/games/'.$shortname.'/units'],
            ['label' => $label],
        ]" />

        <header class="flex flex-col gap-4 sm:flex-row sm:items-start sm:gap-8">
            <x-games.unit-portrait :label="$label" :asset="$buildpic" />

            <div class="flex min-w-0 flex-col gap-2">
                <h1 class="{{ Ui::H1 }}">{{ $label }}</h1>
                <p class="font-mono text-sm text-neutral-400">{{ $page['unit_name'] }}</p>
                <div class="flex flex-wrap items-center gap-2 text-sm text-neutral-300">
                    @if ($page['faction_name'])
                        <span class="{{ $badge }}">{{ $page['faction_name'] }}</span>
                    @endif
                    @if ($page['removed_at'])
                        <span class="{{ $badge }}">Retired</span>
                    @endif
                    @if ($page['shown_version'])
                        <span class="{{ $badge }}">Showing release {{ $page['shown_version'] }}</span>
                    @endif
                </div>
                @if ($page['source_version'] && ! $page['shown_version'])
                    <p class="text-sm text-neutral-400">Facts as of release {{ $page['source_version'] }}.</p>
                @endif
                @if ($page['shown_version'] === null && $v && $v !== $page['source_version'])
                    <p class="text-sm text-neutral-400">No record of this unit in release {{ $v }}; showing current facts.</p>
                @endif
                {{-- The comparisons sit at the foot of a long page, under every
                     unit it builds, so the header links down to them. --}}
                <div class="flex flex-wrap gap-2 pt-2">
                    <a href="#unit-compare" class="{{ Ui::button('ghost', 'md') }}">Compare with another unit</a>
                    @if ($compareReleases)
                        <a href="#unit-versions" class="{{ Ui::button('ghost', 'md') }}">Compare releases</a>
                    @endif
                </div>
            </div>
        </header>

        <x-games.unit-renders :label="$label" :renders="$renders" />

        {{-- Above the stats, because the stages are the frame everything below
             is read in. --}}
        @if ($page['stages'] !== [])
            <section class="flex flex-col gap-3" aria-labelledby="unit-stages">
                <h2 id="unit-stages" class="{{ $heading }}">Stages</h2>
                <p class="text-sm text-neutral-400">This unit turns into another during a match. Each stage has its own page.</p>
                <x-games.stage-strip :game="$shortname" :stages="$page['stages']" :pictures="$buildPictures" />
            </section>
        @endif

        <section class="flex flex-col gap-3" aria-labelledby="unit-stats">
            <h2 id="unit-stats" class="{{ $heading }}">Stats</h2>
            <x-games.stat-table :stats="$page['stats']" />
        </section>

        @if ($page['stage_stats'] !== [])
            <section class="flex flex-col gap-3" aria-labelledby="unit-stage-stats">
                <h2 id="unit-stage-stats" class="{{ $heading }}">Stats across the stages</h2>
                <x-games.stage-stats :stages="$page['stages']" :rows="$page['stage_stats']" />
                <p class="text-sm text-neutral-400">A stat that draws as its own table, such as a weapons summary, is on each stage&rsquo;s own page rather than in this one.</p>
            </section>
        @endif

        @if ($page['snippet'] && ! $page['shown_version'])
            <section class="flex flex-col gap-2 rounded-md border border-neutral-900 bg-card p-4" aria-labelledby="unit-snippet">
                <h2 id="unit-snippet" class="{{ $heading }}">From the author</h2>
                <p class="text-sm text-neutral-200">{{ $page['snippet'] }}</p>
            </section>
        @endif

        @if ($snippetEditor)
            {{-- For the owner or a moderator. The policy on the write would refuse
                 anybody else, but a form that can never succeed should not be here. --}}
            <section class="flex flex-col gap-3" aria-labelledby="unit-snippet-edit">
                <h2 id="unit-snippet-edit" class="{{ $heading }}">Author snippet</h2>
                <form method="post" action="/games/{{ $shortname }}/edit/snippet" class="flex flex-col gap-2">
                    @csrf
                    <input type="hidden" name="_form" value="snippet">
                    <input type="hidden" name="unit_name" value="{{ $page['unit_name'] }}">
                    <textarea name="snippet" rows="3" maxlength="2000" placeholder="A sentence about this unit, in your own words" aria-labelledby="unit-snippet-edit" class="{{ Ui::FIELD }}">{{ old('snippet', $page['snippet'] ?? '') }}</textarea>
                    <div class="flex items-center gap-3">
                        <button type="submit" class="{{ Ui::button('ghost', 'base', 'self-start') }}">Save snippet</button>
                        <x-games.form-answer form="snippet" />
                    </div>
                </form>
            </section>
        @endif

        {{-- Upstream before downstream: what makes this thing, then what it makes. --}}
        <section class="flex flex-col gap-3" aria-labelledby="unit-built-by">
            <h2 id="unit-built-by" class="{{ $heading }}">Built by</h2>
            @if ($page['built_by'] === [])
                <p class="text-sm text-neutral-400">Nothing builds this.</p>
            @else
                <x-games.unit-grid :game="$shortname" :units="$page['built_by']" :pictures="$buildPictures" />
            @endif
        </section>

        <section class="flex flex-col gap-3" aria-labelledby="unit-builds">
            <h2 id="unit-builds" class="{{ $heading }}">Builds</h2>
            @if ($page['builds'] === [])
                <p class="text-sm text-neutral-400">Nothing that the hub has been told about.</p>
            @else
                <x-games.unit-grid :game="$shortname" :units="$page['builds']" :pictures="$buildPictures" />
            @endif
        </section>

        <div id="unit-compare" class="scroll-mt-6">
            <x-games.compare-picker :game="$shortname" :unit="$page['unit_name']" />
        </div>

        {{-- One release is already named in the header, so the list only
             shows when there is a choice to make. --}}
        @if ($compareReleases || $page['shown_version'])
            <section class="flex flex-col gap-3" aria-labelledby="unit-versions">
                <h2 id="unit-versions" class="{{ $heading }} scroll-mt-6">Releases</h2>
                <ul class="flex flex-wrap gap-2">
                    <li>
                        <a href="/games/{{ $shortname }}/units/{{ UnitRelease::unitSegment($page['unit_name']) }}" class="{{ $page['shown_version'] ? Ui::button('ghost', 'md') : $chipOn }}" @unless ($page['shown_version']) aria-current="page" @endunless>Latest</a>
                    </li>
                    @foreach ($page['versions'] as $version)
                        <li>
                            <a href="/games/{{ $shortname }}/units/{{ UnitRelease::unitSegment($page['unit_name'], $version) }}" class="{{ $page['shown_version'] === $version ? $chipOn : Ui::button('ghost', 'md') }}" @if ($page['shown_version'] === $version) aria-current="page" @endif>{{ $version }}</a>
                        </li>
                    @endforeach
                </ul>
                @if ($compareReleases)
                    <form action="/games/{{ $shortname }}/units/{{ UnitRelease::unitSegment($page['unit_name']) }}/compare" method="get" class="flex flex-wrap items-end gap-3 pt-2">
                        <div class="flex min-w-40 flex-col gap-1.5">
                            <label for="compare-left" class="text-sm text-neutral-400">Compare release</label>
                            <select id="compare-left" name="left" class="{{ Ui::FIELD }}">
                                @foreach ($page['versions'] as $version)
                                    <option value="{{ $version }}" @selected($version === $page['versions'][1])>{{ $version }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="flex min-w-40 flex-col gap-1.5">
                            <label for="compare-right" class="text-sm text-neutral-400">With release</label>
                            <select id="compare-right" name="right" class="{{ Ui::FIELD }}">
                                @foreach ($page['versions'] as $version)
                                    <option value="{{ $version }}" @selected($version === $page['versions'][0])>{{ $version }}</option>
                                @endforeach
                            </select>
                        </div>
                        <button type="submit" class="{{ Ui::button('ghost', 'base') }}">Compare releases</button>
                    </form>
                @endif
            </section>
        @endif
    </div>
</main>
@endsection
