@extends('layouts.app', ['title' => 'Games - Moderation'])
@use('App\Support\Ui')
@php
    $field = 'rounded-md border border-neutral-800 bg-card px-3 py-2 text-sm text-neutral-100 placeholder:text-neutral-400 focus-visible:border-neutral-600 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-neutral-400';
    $small = 'text-sm uppercase tracking-wide text-neutral-400';
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-moderation.nav current="games" />
    <div class="mx-auto w-full max-w-3xl flex flex-col gap-6 px-6 py-12">
        <h1 class="text-2xl font-semibold tracking-tight">Games</h1>

        <section class="flex flex-col gap-3 border-t border-neutral-900 pt-6" aria-labelledby="mod-downloads">
            <h2 id="mod-downloads" class="text-sm uppercase tracking-wide text-neutral-400">Offered downloads</h2>
            <p class="text-sm text-neutral-400">Where a coilbox client says a game can be fetched from. A reader sees none of these until somebody adds one, and adding puts it at the end of that game&rsquo;s list rather than over anything already there.</p>
            @if ($offers === [])
                <p class="text-sm text-neutral-400">Nothing offered right now.</p>
            @else
                <x-games.download-offers :offers="$offers" action="/moderation/games/offer" show-game />
            @endif
        </section>

        <section class="flex flex-col gap-3 border-t border-neutral-900 pt-6" aria-labelledby="mod-visibility">
            <h2 id="mod-visibility" class="text-sm uppercase tracking-wide text-neutral-400">Visibility</h2>
            @if ($flash)
                <p role="status" class="text-sm text-neutral-300">{{ $flash }}</p>
            @endif

            <x-moderation.toggle-form action="/moderation/games/visibility" :fields="['hidden' => 'true']" label="Hide" form-class="flex flex-wrap items-end gap-2" :button-class="Ui::button('ghost', 'base')">
                <div class="flex flex-col gap-1.5">
                    <label for="hide-shortname" class="{{ $small }}">Hide a game</label>
                    <input id="hide-shortname" name="shortname" placeholder="Shortname, e.g. BA" required maxlength="64" class="w-48 {{ $field }}">
                </div>
            </x-moderation.toggle-form>

            <x-moderation.toggle-form action="/moderation/games/version-visibility" :fields="['hidden' => 'true']" label="Hide" form-class="flex flex-wrap items-end gap-2" :button-class="Ui::button('ghost', 'base')">
                <div class="flex flex-col gap-1.5">
                    <label for="hide-version-game" class="{{ $small }}">Hide a release</label>
                    <div class="flex gap-2">
                        <input id="hide-version-game" name="shortname" placeholder="Shortname" required maxlength="64" class="w-36 {{ $field }}">
                        <input name="version" placeholder="Release, e.g. 1.9.0" required maxlength="64" aria-label="Release to hide" class="w-44 {{ $field }}">
                    </div>
                </div>
            </x-moderation.toggle-form>

            @if ($hiddenGames !== [] || $hiddenVersions !== [])
                <div class="flex flex-col gap-3 pt-2">
                    @if ($hiddenGames !== [])
                        <div class="flex flex-col gap-1.5">
                            <p class="{{ $small }}">Hidden games</p>
                            <ul class="flex flex-col gap-1.5">
                                @foreach ($hiddenGames as $row)
                                    <li class="flex items-center justify-between gap-3 text-sm">
                                        <span class="font-mono text-neutral-300">{{ $row['shortname'] }}</span>
                                        <x-moderation.toggle-form action="/moderation/games/visibility" :fields="['shortname' => $row['shortname'], 'hidden' => 'false', 'onSuccess' => 'moderation']" label="Unhide" :button-class="Ui::button('quiet', 'sm')" />
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                    @if ($hiddenVersions !== [])
                        <div class="flex flex-col gap-1.5">
                            <p class="{{ $small }}">Hidden releases</p>
                            <ul class="flex flex-col gap-1.5">
                                @foreach ($hiddenVersions as $row)
                                    <li class="flex items-center justify-between gap-3 text-sm">
                                        <span class="font-mono text-neutral-300">{{ $row['game']['shortname'] }} {{ $row['version'] }}</span>
                                        <x-moderation.toggle-form action="/moderation/games/version-visibility" :fields="['shortname' => $row['game']['shortname'], 'version' => $row['version'], 'hidden' => 'false', 'onSuccess' => 'moderation']" label="Unhide" :button-class="Ui::button('quiet', 'sm')" />
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif
                </div>
            @endif
        </section>

        <section class="flex flex-col gap-3 border-t border-neutral-900 pt-6" aria-labelledby="mod-featured">
            <h2 id="mod-featured" class="text-sm uppercase tracking-wide text-neutral-400">Featured</h2>
            <p class="text-sm text-neutral-400">A featured game sits above the rule on the games listing. Inside that block the order is alphabetical, so there is no rank to keep in order.</p>

            <x-moderation.toggle-form action="/moderation/games/feature" :fields="['featured' => 'true']" label="Feature" form-class="flex flex-wrap items-end gap-2" :button-class="Ui::button('ghost', 'base')">
                <div class="flex flex-col gap-1.5">
                    <label for="feature-shortname" class="{{ $small }}">Feature a game</label>
                    <input id="feature-shortname" name="shortname" placeholder="Shortname, e.g. BA" required maxlength="64" class="w-48 {{ $field }}">
                </div>
            </x-moderation.toggle-form>

            @if ($featured !== [])
                <ul class="flex flex-col gap-1.5 pt-2">
                    @foreach ($featured as $row)
                        <li class="flex items-center justify-between gap-3 text-sm">
                            <span class="font-mono text-neutral-300">{{ $row['shortname'] }}</span>
                            <x-moderation.toggle-form action="/moderation/games/feature" :fields="['shortname' => $row['shortname'], 'featured' => 'false']" label="Unfeature" :button-class="Ui::button('quiet', 'sm')" />
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="text-sm text-neutral-400">No game is featured right now.</p>
            @endif
        </section>
    </div>
</main>
@endsection
