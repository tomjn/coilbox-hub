@extends('layouts.app')
@use('App\Domain\Gallery\GalleryQuery')
@use('App\Domain\Skins\Skins')
@use('App\Support\Ui')
@php
    $dt = 'text-sm text-neutral-400';
    $dd = 'text-sm text-neutral-100';
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="relative z-10 {{ Ui::PAGE_READING }} flex flex-col gap-8 py-12">
        <x-ui.page-header :title="$skin['title']" :crumbs="[['label' => 'Gallery', 'href' => '/gallery'], ['label' => 'Skins', 'href' => GalleryQuery::filterHref($filters, ['kind' => [Skins::KIND]])], ['label' => $skin['title']]]">
            @if ($skin['description'] !== null)
                <span class="whitespace-pre-wrap break-words">{{ $skin['description'] }}</span>
            @endif
        </x-ui.page-header>

        @if (session('skinAdded') === true)
            <p role="status" class="{{ Ui::CARD }} text-sm text-neutral-300">Skin added. It is in the gallery now. Adding a skin does not make you its owner.</p>
        @endif

        <div class="grid grid-cols-1 gap-8 lg:grid-cols-[minmax(0,1fr)_20rem] lg:items-start">
            {{-- First in the page, so the import button comes first on a phone, as on a widget's page. --}}
            <div class="flex min-w-0 flex-col gap-4 {{ Ui::CARD }} lg:col-start-2 lg:row-start-1">
                <x-ui.import-link :share-url="$shareUrl" variant="solid" />
                <p class="text-sm text-neutral-400">The skin&rsquo;s files stay in its GitHub repo. The hub does not keep a copy.</p>
                <a href="https://github.com/{{ $skin['repo'] }}" rel="noreferrer nofollow" class="break-all text-sm {{ Ui::LINK }}">github.com/{{ $skin['repo'] }}</a>
            </div>

            <dl class="grid min-w-0 grid-cols-1 gap-6 sm:grid-cols-2 lg:col-start-1 lg:row-start-1">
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
        </div>
    </div>
</main>
@endsection
