@extends('layouts.app')
@use('App\Domain\Gallery\GalleryQuery')
@use('App\Support\Dates')
@use('App\Support\Ui')
@php
    $link = 'text-neutral-300 underline underline-offset-4 hover:text-white active:text-white';
    $dt = 'text-sm uppercase tracking-wide text-neutral-400';
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="relative z-10 mx-auto flex w-full max-w-3xl flex-col gap-8 px-6 py-12">
        <div class="flex flex-col gap-3">
            <a href="{{ GalleryQuery::filterHref($filters, ['kind' => ['widget']]) }}" class="self-start rounded border border-neutral-800 px-2 py-1 text-sm text-neutral-300 transition-colors hover:border-neutral-600 active:border-neutral-500 hover:text-white active:text-white">Widget</a>
            <h1 class="break-words text-3xl font-semibold tracking-tight">{{ $widget['title'] }}</h1>
            @if ($widget['description'])
                <p class="whitespace-pre-wrap text-neutral-400">{{ $widget['description'] }}</p>
            @endif
        </div>

        @if ($widget['image_url'] !== null)
            <img src="{{ $widget['image_url'] }}" alt="" decoding="async" class="aspect-[3/2] w-full rounded-md border border-neutral-800 bg-black object-cover">
        @endif

        @if ($canEdit)
            {{-- The owner's tools. --}}
            <div class="flex flex-col gap-3">
                <div class="flex flex-wrap items-center gap-3">
                    <a href="{{ $widgetPath }}/edit" class="{{ Ui::button() }}">Edit listing</a>
                    <form method="post" action="{{ $widgetPath }}/fetch">
                        @csrf
                        <button type="submit" class="{{ Ui::button() }}">Fetch now</button>
                    </form>
                </div>
                @if (is_array($fetched = session('widgetFetch')))
                    <p role="{{ $fetched['ok'] ? 'status' : 'alert' }}" class="break-words text-sm {{ $fetched['ok'] ? 'text-neutral-300' : 'text-red-400' }}">{{ $fetched['message'] }}</p>
                @endif
            </div>
        @endif

        @if ($widget['unreachable_since'] !== null)
            <p role="note" class="rounded-md border border-amber-900 bg-card p-4 text-sm text-amber-200">The source could not be reached since <time datetime="{{ $widget['unreachable_since'] }}">{{ Dates::format($widget['unreachable_since'], true) }} UTC</time>. Coilbox may not be able to install or update it until it is back.</p>
        @endif

        <div class="flex min-w-0 flex-col gap-4 rounded-md border border-neutral-800 bg-card p-5">
            <x-ui.import-link :share-url="$shareUrl" variant="solid" />
            <div class="flex flex-col gap-1.5">
                <span class="text-sm text-neutral-400">Coilbox installs it from its source and offers an update when the file there changes. The hub does not keep a copy.</span>
                <a href="{{ $widget['source_url'] }}" rel="noreferrer nofollow" class="break-all text-sm {{ $link }}">{{ $widget['source_url'] }}</a>
            </div>
        </div>

        <dl class="grid grid-cols-1 gap-6 border-t border-neutral-900 pt-6 sm:grid-cols-2">
            <div class="flex flex-col gap-1"><dt class="{{ $dt }}">Author</dt><dd class="text-sm text-neutral-100"><a href="{{ GalleryQuery::filterHref($filters, ['author' => [$widget['author']]]) }}" class="{{ $link }}">{{ $widget['author'] }}</a></dd></div>
            @if ($widget['games'] !== [])
                <div class="flex flex-col gap-1"><dt class="{{ $dt }}">{{ count($widget['games']) === 1 ? 'Game' : 'Games' }}</dt><dd class="flex flex-wrap gap-x-3 text-sm text-neutral-100">
                    @foreach ($widget['games'] as $game)
                        <a href="{{ GalleryQuery::filterHref($filters, ['game' => $game['shortname']]) }}" class="{{ $link }}">{{ $game['name'] }}</a>
                    @endforeach
                </dd></div>
            @endif
            <div class="flex flex-col gap-1"><dt class="{{ $dt }}">Licence</dt><dd class="text-sm text-neutral-100">{{ $widget['licence'] ?? 'Not given' }}</dd></div>
            <div class="flex flex-col gap-1"><dt class="{{ $dt }}">Listed</dt><dd class="text-sm text-neutral-100"><x-ui.date-time :value="$widget['created_at']" /></dd></div>
            @if ($widget['fetched_at'] !== null)
                <div class="flex flex-col gap-1"><dt class="{{ $dt }}">Last read</dt><dd class="text-sm text-neutral-100"><x-ui.date-time :value="$widget['fetched_at']" /></dd></div>
                <div class="flex flex-col gap-1"><dt class="{{ $dt }}">Size</dt><dd class="text-sm text-neutral-100">{{ number_format($widget['size']) }} bytes</dd></div>
                <div class="flex flex-col gap-1 sm:col-span-2"><dt class="{{ $dt }}">SHA-256</dt><dd class="break-all font-mono text-sm text-neutral-100">{{ $widget['sha256'] }}</dd></div>
            @endif
        </dl>

        @if ($canAsk)
            <x-widgets.ownership-ask :path="$widgetPath" :asked="$asked" />
        @endif
    </div>
</main>
@endsection
