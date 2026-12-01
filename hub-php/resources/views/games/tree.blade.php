@extends('layouts.app', [
    'title' => $title,
    'description' => $metaDescription,
])

@use('App\Support\Ui')

@php
    $swatch = 'inline-block h-4 w-6 shrink-0 rounded-sm';
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="{{ Ui::PAGE_READING }} flex flex-col gap-8 py-12">
        <x-ui.page-header title="Build tree" :crumbs="[['label' => 'Games', 'href' => '/games'], ['label' => $gameTitle, 'href' => '/games/'.$shortname], ['label' => 'Build tree']]">
            What each faction can reach, starting from its start unit.
            @if ($version)
                Facts as of release {{ $version }}.
            @endif
            <x-slot:actions>
                <a href="/games/{{ $shortname }}/units" class="{{ Ui::button('ghost', 'md') }}">Every unit</a>
            </x-slot:actions>
        </x-ui.page-header>

        <div class="flex flex-col gap-4">
            @if ($toggles)
                <x-games.faction-toggles :options="$toggles" />
            @endif
            {{-- The borders carry meaning, so say what they mean. --}}
            <dl class="flex flex-wrap gap-x-6 gap-y-2 text-sm text-neutral-400" aria-label="What the borders mean">
                <div class="flex items-center gap-2">
                    <dt class="{{ $swatch }} border-2 border-dashed border-yellow-400/80"><span class="sr-only">Yellow dashed border</span></dt>
                    <dd>Builds other units</dd>
                </div>
                <div class="flex items-center gap-2">
                    <dt class="{{ $swatch }} border-2 border-red-400/50"><span class="sr-only">Red border</span></dt>
                    <dd>Armed, builds nothing</dd>
                </div>
                <div class="flex items-center gap-2">
                    <dt class="{{ $swatch }} border-2 border-neutral-800"><span class="sr-only">Grey border</span></dt>
                    <dd>Neither</dd>
                </div>
            </dl>
        </div>

        @if ($tree['factions'] === [] && $tree['ungrouped'] === [])
            <div class="flex flex-col items-center gap-3 rounded-md border border-neutral-800 bg-card p-8 text-center">
                <x-ui.unit-art :game="$shortname" class="w-32" />
                <p class="text-sm text-neutral-300">Nobody has reported this game&rsquo;s units yet.</p>
            </div>
        @else
            <div class="flex flex-col gap-8">
                @foreach ($tree['factions'] as $block)
                    @php $rootNode = null; foreach ($block['units'] as $unit) { if ($unit['name'] === $block['root']) { $rootNode = $unit; break; } } @endphp
                    @if ($rootNode)
                        <x-games.tree-block :game="$shortname" :heading="$block['label']" :note="count($block['units']).' units'" :roots="[$rootNode]" :by-name="$byName" :pictures="$pictures" :claims="$claims" />
                    @endif
                @endforeach
                @if ($tree['ungrouped'] !== [])
                    <x-games.tree-block :game="$shortname" heading="No faction reaches these" :note="count($tree['ungrouped']).' units'" :roots="$tree['ungrouped']" :by-name="$byName" :pictures="$pictures" :claims="$claims" />
                @endif
            </div>
        @endif

        @unless ($version)
            <p class="text-sm text-neutral-400">Facts as of the latest reports.</p>
        @endunless
    </div>
</main>
@endsection
