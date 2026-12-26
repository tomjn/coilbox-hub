@extends('layouts.app')
@use('App\Domain\Gallery\GalleryQuery')
@use('App\Support\Dates')
@use('App\Support\Ui')
@php
    $dt = 'text-sm text-neutral-400';
    $dd = 'text-sm text-neutral-100';
    $fetched = session('widgetFetch');
    $failing = $widget['unreachable_since'] !== null;
    // A failed press repeats the error the notice below already shows to an editor.
    $showFetched = is_array($fetched) && ! (! $fetched['ok'] && $canEdit && $failing && $fetched['message'] === $widget['fetch_error']);
    $added = session('widgetAdded') === true;
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="relative z-10 {{ Ui::PAGE_READING }} flex flex-col gap-8 py-12">
        <x-ui.page-header :title="$widget['title']" :crumbs="[['label' => 'Gallery', 'href' => '/gallery'], ['label' => 'Widgets', 'href' => GalleryQuery::filterHref($filters, ['kind' => ['widget']])], ['label' => $widget['title']]]">
            @if ($widget['description'])
                <span class="whitespace-pre-wrap">{{ $widget['description'] }}</span>
            @endif
            @if ($canEdit)
                <x-slot:actions>
                    <a href="{{ $widgetPath }}/edit" class="{{ Ui::button() }}">Edit listing</a>
                    <form method="post" action="{{ $widgetPath }}/fetch">
                        @csrf
                        <button type="submit" class="{{ Ui::button() }}" data-busy-label="Fetching…">Fetch now</button>
                    </form>
                </x-slot:actions>
            @endif
        </x-ui.page-header>

        @if ($added)
            <p role="status" class="{{ Ui::CARD }} text-sm text-neutral-300">
                Widget added. Players can now import it into Coilbox.
                @if (! $canEdit)
                    Adding a widget does not make you its owner. To change the listing or add an image, ask to own it at the bottom of this page.
                @endif
            </p>
        @endif

        @if ($showFetched)
            <p role="{{ $fetched['ok'] ? 'status' : 'alert' }}" class="break-words text-sm {{ $fetched['ok'] ? 'text-neutral-300' : 'text-red-400' }}">{{ $fetched['message'] }}</p>
        @endif

        @if ($failing)
            <div role="note" class="flex flex-col gap-2 rounded-md border border-amber-900 bg-card p-4 text-sm text-amber-200">
                <p>The hub has not been able to read the widget file since <time datetime="{{ $widget['unreachable_since'] }}">{{ Dates::format($widget['unreachable_since'], true) }} UTC</time>. Coilbox may not be able to install or update it until it can.</p>
                @if ($canEdit && $widget['fetch_error'])
                    <p class="break-words">The last try said: {{ $widget['fetch_error'] }}</p>
                    <p>Fix the file or its address, then press Fetch now.</p>
                @endif
            </div>
        @endif

        <div class="grid grid-cols-1 gap-8 lg:grid-cols-[minmax(0,1fr)_20rem] lg:items-start">
            {{-- First in the page, so the install button comes before the picture on a phone. On a
                 wide screen it sits on the right but is still reached first, which is deliberate:
                 it is the page's main action, and the two columns do not depend on each other. --}}
            <div class="flex min-w-0 flex-col gap-4 {{ Ui::CARD }} lg:col-start-2 lg:row-start-1">
                <x-ui.import-link :share-url="$shareUrl" variant="solid" />
                <p class="text-sm text-neutral-400">Coilbox installs it from its source and offers an update when the file there changes. The hub does not keep a copy.</p>
                <a href="{{ $widget['source_url'] }}" rel="noreferrer nofollow" class="break-all text-sm {{ Ui::LINK }}">{{ $widget['source_url'] }}</a>
            </div>

            <div class="flex min-w-0 flex-col gap-8 lg:col-start-1 lg:row-start-1">
                @if ($widget['image_url'] !== null)
                    <img src="{{ $widget['image_url'] }}" alt="" decoding="async" class="aspect-[3/2] w-full rounded-md border border-neutral-800 bg-black object-cover">
                @endif

                <dl class="grid grid-cols-1 gap-6 sm:grid-cols-2">
                    <div class="flex flex-col gap-1"><dt class="{{ $dt }}">Author</dt><dd class="{{ $dd }}"><a href="{{ GalleryQuery::filterHref($filters, ['author' => [$widget['author']]]) }}" class="{{ Ui::LINK }}">{{ $widget['author'] }}</a></dd></div>
                    @if ($widget['games'] !== [])
                        <div class="flex flex-col gap-1"><dt class="{{ $dt }}">Made for</dt><dd class="flex flex-wrap gap-x-3 {{ $dd }}">
                            @foreach ($widget['games'] as $game)
                                <a href="{{ GalleryQuery::filterHref($filters, ['game' => $game['shortname']]) }}" class="{{ Ui::LINK }}">{{ $game['name'] }}</a>
                            @endforeach
                        </dd></div>
                    @endif
                    <div class="flex flex-col gap-1"><dt class="{{ $dt }}">Licence</dt><dd class="{{ $dd }}">{{ $widget['licence'] ?? 'Not given' }}</dd></div>
                    <div class="flex flex-col gap-1"><dt class="{{ $dt }}">Listed</dt><dd class="{{ $dd }}"><x-ui.date-time :value="$widget['created_at']" /></dd></div>
                    @if ($widget['fetched_at'] !== null)
                        <div class="flex flex-col gap-1"><dt class="{{ $dt }}">Last read</dt><dd class="{{ $dd }}"><x-ui.date-time :value="$widget['fetched_at']" /></dd></div>
                        <div class="flex flex-col gap-1"><dt class="{{ $dt }}">Size</dt><dd class="{{ $dd }}">{{ number_format($widget['size']) }} bytes</dd></div>
                        <div class="flex flex-col gap-1 sm:col-span-2"><dt class="{{ $dt }}">SHA-256</dt><dd class="break-all font-mono text-sm text-neutral-400">{{ $widget['sha256'] }}</dd></div>
                    @endif
                </dl>

                @if ($canAsk)
                    <div class="border-t border-neutral-900 pt-6">
                        <x-ui.ownership-ask kind="widget" :path="$widgetPath" :asked="$asked" :open="$added" summary="Ask to own this widget">The owner can change the title, description, author credit and games, and add an image.</x-ui.ownership-ask>
                    </div>
                @endif
            </div>
        </div>
    </div>
</main>
<x-ui.busy-submit />
@endsection
