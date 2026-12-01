@extends('layouts.app', ['title' => 'Map pack - Moderation'])
@use('App\Domain\Moderation\MapPacks')
@use('App\Support\Ui')
@php
    $featured = $pack['featuredAt'] !== null;
    $count = count($pack['maps']);
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="archives" :strength="0.08" />
    <x-moderation.nav current="mapPacks" />
    <div class="relative z-10 {{ Ui::PAGE_READING }} flex flex-col gap-6 py-12">
        <x-ui.page-header :title="$pack['title']" :crumbs="[['label' => 'Moderation', 'href' => '/moderation'], ['label' => 'Map packs', 'href' => '/moderation/map-packs'], ['label' => $pack['title']]]" />

        <div class="flex items-center justify-between gap-3 rounded-md border border-neutral-800 bg-card px-5 py-3 text-sm">
            <span class="text-neutral-400">{{ $featured ? 'Featured, so Coilbox shows it in the Map packs menu.' : 'Not featured, so Coilbox does not show it.' }}</span>
            <x-moderation.toggle-form action="/moderation/map-packs/feature" :fields="['id' => $pack['id'], 'featured' => $featured ? 'false' : 'true']" :label="$featured ? 'Unfeature' : 'Feature'" form-class="flex flex-wrap items-center justify-end gap-2" :button-class="Ui::button('ghost', 'md')" />
        </div>

        <x-moderation.toggle-form action="/moderation/map-packs/save" :fields="['id' => $pack['id']]" label="Save the title and blurb" form-class="flex flex-col items-start gap-3" :button-class="Ui::button()">
            <label for="pack-title" class="text-sm text-neutral-400">Title</label>
            <input id="pack-title" name="title" required maxlength="{{ MapPacks::TITLE_MAX }}" value="{{ old('title', $pack['title']) }}" class="{{ Ui::FIELD }}">
            <label for="pack-blurb" class="text-sm text-neutral-400">Blurb, shown under the title in Coilbox. Optional.</label>
            <textarea id="pack-blurb" name="blurb" rows="2" maxlength="{{ MapPacks::BLURB_MAX }}" class="{{ Ui::FIELD }}">{{ old('blurb', $pack['blurb'] ?? '') }}</textarea>
        </x-moderation.toggle-form>

        {{-- A mirror's file list pastes straight in, which is how a pack of every map on a mirror is built. --}}
        <x-moderation.toggle-form action="/moderation/map-packs/add" :fields="['id' => $pack['id']]" label="Add these maps" form-class="flex flex-col items-start gap-3" :button-class="Ui::button()">
            <label for="pack-names" class="text-sm text-neutral-400">Map names or archive filenames, one per line. A mirror's file list pastes straight in. Case does not matter, and maps already in the pack stay where they are.</label>
            <textarea id="pack-names" name="names" rows="8" placeholder="Comet Catcher Remake 1.8&#10;isis_1.3.sd7" class="{{ Ui::FIELD }} font-mono">{{ old('names') }}</textarea>
        </x-moderation.toggle-form>

        <section class="flex flex-col gap-3 border-t border-neutral-900 pt-6" aria-labelledby="pack-maps">
            <h2 id="pack-maps" class="{{ Ui::SECTION_LABEL }}">{{ $count === 1 ? '1 map' : $count.' maps' }}</h2>
            @if ($count === 0)
                <p class="text-sm text-neutral-400">Nothing in this pack yet, so Coilbox will not show it even when it is featured.</p>
            @else
                <ul class="flex flex-col gap-1.5">
                    @foreach ($pack['maps'] as $map)
                        <li class="flex items-center justify-between gap-3 text-sm">
                            @if ($map['slug'])
                                <a href="/moderation/maps/{{ $map['slug'] }}" class="min-w-0 break-words text-neutral-300 underline-offset-4 hover:underline active:underline">{{ $map['mapName'] }}</a>
                            @else
                                {{-- Still offered to Coilbox under its name, which is what it downloads by. --}}
                                <span class="min-w-0 break-words text-neutral-400">{{ $map['mapName'] }} (not in the catalog right now)</span>
                            @endif
                            @if ($map['takenDown'])
                                <span class="shrink-0 text-sm text-neutral-400">Taken down, so Coilbox is not offered it</span>
                            @endif
                            <x-moderation.toggle-form action="/moderation/map-packs/remove" :fields="['id' => $pack['id'], 'map' => $map['mapName']]" label="Remove" form-class="flex shrink-0 items-center gap-2" :button-class="Ui::button('quiet', 'sm')" />
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <div class="flex border-t border-neutral-900 pt-6">
            {{-- Red, because nothing brings a deleted pack back. Open again after this form's own refusal,
                 so its answer shows, keyed as toggle-form keys it. --}}
            @php
                $deleteKey = substr(sha1('/moderation/map-packs/delete|'.json_encode(['id' => $pack['id']])), 0, 16);
                $deleteRefused = (session('toggle')['form'] ?? null) === $deleteKey && ! session('toggle')['ok'];
            @endphp
            <x-moderation.confirm label="Delete this pack" size="sm" :open="$deleteRefused">
                <p>Coilbox stops offering it, and nothing brings it back. The maps in it stay in the catalog.</p>
                <x-moderation.toggle-form action="/moderation/map-packs/delete" :fields="['id' => $pack['id']]" label="Yes, delete it" form-class="flex flex-col items-start gap-1.5" :button-class="Ui::button('destructive', 'sm')" />
            </x-moderation.confirm>
        </div>
    </div>
</main>
@endsection
