@extends('layouts.app')
@use('App\Domain\Gallery\GalleryQuery')
@use('App\Domain\Skins\Skins')
@use('App\Support\Dates')
@use('App\Support\Ui')
@php
    $dt = 'text-sm text-neutral-400';
    $dd = 'text-sm text-neutral-100';
    $fetched = session('skinFetch');
    $added = session('skinAdded') === true;
    $failing = $canManage && $skin['failing_since'] !== null;
    // A failed press repeats the error the notice below already shows.
    $showFetched = is_array($fetched) && ! (! $fetched['ok'] && $failing && $fetched['message'] === $skin['fetch_error']);
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="relative z-10 {{ Ui::PAGE_READING }} flex flex-col gap-8 py-12">
        <x-ui.page-header :title="$skin['title']" :crumbs="[['label' => 'Gallery', 'href' => '/gallery'], ['label' => 'Skins', 'href' => GalleryQuery::filterHref($filters, ['kind' => [Skins::KIND]])], ['label' => $skin['title']]]">
            @if ($skin['description'] !== null)
                <span class="whitespace-pre-wrap break-words">{{ $skin['description'] }}</span>
            @endif
            @if ($canManage)
                <x-slot:actions>
                    <a href="{{ Skins::pagePath($skin['id']) }}/edit" class="{{ Ui::button() }}">Edit listing</a>
                    <form method="post" action="{{ Skins::pagePath($skin['id']) }}/fetch">
                        @csrf
                        <button type="submit" class="{{ Ui::button() }}" data-busy-label="Fetching…">Fetch now</button>
                    </form>
                </x-slot:actions>
            @endif
        </x-ui.page-header>

        @if ($added)
            <p role="status" class="{{ Ui::CARD }} text-sm text-neutral-300">
                Skin added. It is in the gallery now.
                @if (! $canManage)
                    Adding a skin does not make you its owner. To add a picture, ask to own it at the bottom of this page.
                @endif
            </p>
        @endif

        <x-moderation.notice :state="session('skinModeration')" />

        @if ($showFetched)
            <p role="{{ $fetched['ok'] ? 'status' : 'alert' }}" class="break-words text-sm {{ $fetched['ok'] ? 'text-neutral-300' : 'text-red-400' }}">{{ $fetched['message'] }}</p>
        @endif

        @if ($failing)
            <div role="note" class="flex flex-col gap-2 rounded-md border border-amber-900 bg-card p-4 text-sm text-amber-200">
                <p>The last fetch failed. Fetches have been failing since <time datetime="{{ $skin['failing_since'] }}">{{ Dates::format($skin['failing_since'], true) }} UTC</time>, and the page shows what was read before then.</p>
                <p class="break-words">The last try said: {{ $skin['fetch_error'] }}</p>
            </div>
        @endif

        <div class="grid grid-cols-1 gap-8 lg:grid-cols-[minmax(0,1fr)_20rem] lg:items-start">
            {{-- First in the page, so the import button comes first on a phone, as on a widget's page. --}}
            <div class="flex min-w-0 flex-col gap-4 {{ Ui::CARD }} lg:col-start-2 lg:row-start-1">
                <x-ui.import-link :share-url="$shareUrl" variant="solid" />
                <p class="text-sm text-neutral-400">The skin&rsquo;s files stay in its GitHub repo. The hub does not keep a copy.</p>
                <a href="https://github.com/{{ $skin['repo'] }}" rel="noreferrer nofollow" class="break-all text-sm {{ Ui::LINK }}">github.com/{{ $skin['repo'] }}</a>
            </div>

            <div class="flex min-w-0 flex-col gap-8 lg:col-start-1 lg:row-start-1">
                @if ($skin['image_url'] !== null)
                    <img src="{{ $skin['image_url'] }}" alt="" decoding="async" class="aspect-[3/2] w-full rounded-md border border-neutral-800 bg-black object-cover">
                @endif

                <dl class="grid grid-cols-1 gap-6 sm:grid-cols-2">
                    <div class="flex min-w-0 flex-col gap-1"><dt class="{{ $dt }}">Author</dt><dd class="break-words {{ $dd }}">
                        @if ($skin['author'] !== null)
                            <a href="{{ GalleryQuery::filterHref($filters, ['author' => [$skin['author']]]) }}" class="{{ Ui::LINK }}">{{ $skin['author'] }}</a>
                        @else
                            Not given
                        @endif
                    </dd></div>
                    <div class="flex min-w-0 flex-col gap-1"><dt class="{{ $dt }}">Licence</dt><dd class="break-words {{ $dd }}">{{ $skin['licence'] ?? 'Not given' }}</dd></div>
                    <div class="flex flex-col gap-1"><dt class="{{ $dt }}">Listed</dt><dd class="{{ $dd }}"><x-ui.date-time :value="$skin['created_at']" /></dd></div>
                </dl>

                @if ($canAsk)
                    <div class="border-t border-neutral-900 pt-6">
                        <x-ui.ownership-ask kind="skin" :path="Skins::pagePath($skin['id'])" :asked="$asked" :open="$added" summary="Ask to own this skin">The owner can add a picture and have the listing fetched again.</x-ui.ownership-ask>
                    </div>
                @endif

                <div class="flex flex-col gap-4 border-t border-neutral-900 pt-6">
                    <x-ui.report-form noun="skin" :path="Skins::pagePath($skin['id'])" :signed-in="$signedIn" :state="session('skinReport')">Say if it misleads or abuses players.</x-ui.report-form>
                    @if ($moderator)
                        <x-moderation.confirm label="Remove the listing" :name="$skin['title']">
                            <p>It leaves the gallery, this page stops answering for everyone but moderators, and its repo cannot be added again. Every open report on it is upheld. Copies players have installed stay. You can restore it.</p>
                            <form method="post" action="/moderation/skins/remove">
                                @csrf
                                <input type="hidden" name="skin_id" value="{{ $skin['id'] }}">
                                <button type="submit" class="{{ Ui::button('destructive') }}">Yes, remove it</button>
                            </form>
                        </x-moderation.confirm>
                    @endif
                </div>
            </div>
        </div>
    </div>
</main>
<x-ui.busy-submit />
@endsection
