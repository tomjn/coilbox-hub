@extends('layouts.app', ['title' => 'Engine '.$engine['version'].' for '.$engine['platform'], 'robots' => 'noindex'])
@use('App\Domain\Engines\Engines')
@use('App\Support\Ui')
@php
    $path = Engines::pagePath($engine['version'], $engine['platform']);
    $sources = $engine['sources'];
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="relative z-10 {{ Ui::PAGE_READING }} flex flex-col gap-8 py-12">
        <x-ui.page-header :title="'Recoil '.$engine['version']" :crumbs="[['label' => 'Engines', 'href' => '/engines'], ['label' => $engine['version']]]">
            {{ Engines::platformLabel($engine['platform']) }} <span class="font-mono text-sm">({{ $engine['platform'] }})</span>
        </x-ui.page-header>

        <p role="note" class="rounded-md border border-amber-900 bg-card p-4 text-sm text-amber-200">{{ Engines::WARNING }}</p>

        @if ($state)
            <p role="{{ $state['ok'] ? 'status' : 'alert' }}" class="text-sm {{ $state['ok'] ? 'text-green-400' : 'text-red-400' }}">{{ $state['message'] }}</p>
        @endif

        <div class="grid grid-cols-1 gap-8 lg:grid-cols-[minmax(0,1fr)_20rem]">
            <div class="flex flex-col gap-8">
                <p class="whitespace-pre-line break-words text-neutral-200">{{ $engine['note'] }}</p>

                <dl class="grid grid-cols-1 gap-x-6 gap-y-5 border-t border-neutral-800 pt-6 sm:grid-cols-2">
                    <div class="flex flex-col gap-1 sm:col-span-2"><dt class="text-sm text-neutral-400">File</dt><dd class="break-all font-mono text-sm text-neutral-100">{{ $engine['filename'] }}</dd></div>
                    <div class="flex flex-col gap-1"><dt class="text-sm text-neutral-400">Size</dt><dd class="text-sm text-neutral-100">{{ Engines::size($engine['size']) }} <span class="text-neutral-400">({{ number_format($engine['size']) }} bytes)</span></dd></div>
                    <div class="flex flex-col gap-1"><dt class="text-sm text-neutral-400">Listed</dt><dd class="text-sm text-neutral-100"><x-ui.date-time :value="$engine['listed_at']" /></dd></div>
                    @if ($downloadCounts)
                        <div class="flex flex-col gap-1"><dt class="text-sm text-neutral-400">Downloads</dt><dd class="text-sm text-neutral-100">{{ number_format($downloadCounts['total']) }}, {{ number_format($downloadCounts['last30']) }} in the last 30 days</dd></div>
                    @endif
                    <div class="flex flex-col gap-1 sm:col-span-2">
                        <dt class="text-sm text-neutral-400">SHA-256, to check the file you downloaded</dt>
                        <dd><x-ui.copy-commands :lines="[$engine['sha256']]" /></dd>
                    </div>
                </dl>
            </div>

            {{-- First on a phone, as getting the build is why most people come. --}}
            <section class="{{ Ui::CARD }} order-first flex h-fit flex-col gap-4 lg:order-none" aria-labelledby="engine-downloads">
                <h2 id="engine-downloads" class="text-lg font-semibold tracking-tight">Get this build</h2>
                <p class="text-sm text-neutral-400">The easy way is Coilbox. Open its settings, go to Engines and install it from Hub test builds. Coilbox checks the file for you.</p>
                @if ($sources !== [])
                    <ul class="flex flex-col gap-2">
                        @foreach ($sources as $url)
                            <li><a href="{{ $path }}/download/{{ $loop->index }}" rel="nofollow" class="{{ Ui::button($loop->first ? 'primary' : 'ghost', 'base', 'flex w-full justify-center text-center') }}">Download from {{ parse_url($url, PHP_URL_HOST) }}</a></li>
                        @endforeach
                    </ul>
                    <p class="text-sm text-neutral-400">{{ Engines::size($engine['size']) }}, a 7z archive.</p>
                @else
                    <p class="text-sm text-amber-200">No mirror holds this build right now. Try again later.</p>
                @endif
            </section>
        </div>

        @if ($canEdit || $moderator)
            <section class="flex flex-col gap-6 border-t border-neutral-800 pt-8" aria-labelledby="engine-manage">
                <h2 id="engine-manage" class="text-lg font-semibold tracking-tight">{{ $canEdit ? 'Manage your build' : 'Manage this build' }}</h2>

                <form method="post" action="{{ $path }}/note" class="{{ Ui::CARD }} flex flex-col gap-3">
                    @csrf
                    <label for="engine-note" class="text-base font-medium">Edit note</label>
                    <p id="engine-note-hint" class="text-sm text-neutral-400">Coilbox and the mirrors show this beside the build. Up to {{ number_format(Engines::NOTE_MAX) }} characters.</p>
                    <textarea id="engine-note" name="note" rows="4" required maxlength="{{ Engines::NOTE_MAX }}" aria-describedby="engine-note-hint" class="{{ Ui::FIELD }}">{{ old('note', $engine['note']) }}</textarea>
                    <button type="submit" class="w-fit {{ Ui::button() }}">Save note</button>
                </form>

                @if ($canEdit)
                    <form method="post" action="{{ $path }}/withdraw" class="{{ Ui::CARD }} flex flex-col gap-3">
                        @csrf
                        <h3 class="text-base font-medium">Withdraw</h3>
                        <p class="text-sm text-neutral-400">Withdrawing stops the hub linking it at once, and every mirror deletes it on its next sync. This file, and its file name, can never be uploaded again.</p>
                        <button type="submit" class="w-fit {{ Ui::button('destructive') }}">Withdraw {{ $engine['filename'] }}</button>
                    </form>
                @endif

                @if ($moderator)
                    <div class="{{ Ui::CARD }} flex flex-col gap-3">
                        <h3 class="text-base font-medium">Moderation</h3>
                        @include('moderation.partials.archive-remove', ['return' => '/engines'])
                    </div>
                @endif
            </section>
        @endif
    </div>
</main>
@endsection
