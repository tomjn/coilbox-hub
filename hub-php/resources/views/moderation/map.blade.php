@extends('layouts.app', ['title' => 'Map tags - Moderation'])
@use('App\Domain\Moderation\MapModeration')
@use('App\Support\Ui')
@php
    $heading = $map['displayName'] ?? $map['mapName'];
    $featured = $map['featuredAt'] !== null;
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="archives" :strength="0.08" />
    <x-moderation.nav current="maps" />
    <div class="relative z-10 {{ Ui::PAGE_READING }} flex flex-col gap-6 py-12">
        <x-ui.page-header :title="$heading" :crumbs="[['label' => 'Moderation', 'href' => '/moderation'], ['label' => 'Maps', 'href' => '/moderation/maps'], ['label' => $heading]]">
            {{ $map['mapName'] }}
            <x-slot:actions>
                {{-- The only link here that leaves moderation. --}}
                <a href="/map/{{ $map['slug'] }}" class="{{ Ui::button('quiet') }}">Open the map's page</a>
            </x-slot:actions>
        </x-ui.page-header>

        <x-moderation.notice :state="session('tagsState')" />

        <div class="flex flex-wrap items-center justify-between gap-3 rounded-md border border-neutral-800 bg-card px-5 py-3 text-sm">
            <span class="text-neutral-400">{{ $featured ? 'Featured, so the catalog lists this above the rest.' : 'Not featured.' }}</span>
            <x-moderation.toggle-form action="/moderation/maps/feature" :fields="['id' => $map['id'], 'slug' => $map['slug'], 'featured' => $featured ? 'false' : 'true']" :label="$featured ? 'Unfeature' : 'Feature'" form-class="flex flex-wrap items-center justify-end gap-2" :button-class="Ui::button('ghost', 'md')" />
        </div>

        {{-- The archive's own words live in description. These are kept apart,
             and ingest never writes this column, so nothing a client sends undoes it. --}}
        <form method="post" action="/moderation/maps/tags" class="flex flex-col gap-3">
            @csrf
            <input type="hidden" name="map" value="{{ $map['id'] }}">
            <input type="hidden" name="slug" value="{{ $map['slug'] }}">
            <label for="curated-tags" class="font-medium text-neutral-200">Tags</label>
            <p id="curated-tags-hint" class="-mt-2 text-sm text-neutral-400">For what no measurement captures, separated by commas. Up to {{ MapModeration::CURATED_TAG_LIMIT }}. The box replaces the map's tags, so deleting a word here takes that tag off.</p>
            <input id="curated-tags" name="tags" aria-describedby="curated-tags-hint" value="{{ MapModeration::curatedTagsField($map['curatedTags']) }}" placeholder="asymmetric, 1v1, chokepoint" class="{{ Ui::FIELD }}">
            <div>
                <button type="submit" class="{{ Ui::button('primary') }}">Save the tags</button>
            </div>
        </form>

        <p class="text-sm text-neutral-400">{{ $map['derivedTags'] === [] ? 'Nothing was measured that produces a tag of its own.' : 'Worked out from the measurements, and not editable: '.implode(', ', $map['derivedTags']).'.' }}</p>
    </div>
</main>
@endsection
