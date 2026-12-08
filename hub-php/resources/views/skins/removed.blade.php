@extends('layouts.app')
@use('App\Domain\Gallery\GalleryQuery')
@use('App\Domain\Skins\Skins')
@use('App\Support\Ui')

{{-- What a moderator sees of a removed listing (#978). Nobody else gets this far. --}}
@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="relative z-10 {{ Ui::PAGE_READING }} flex flex-col gap-8 py-12">
        <x-ui.page-header :title="$skin['title']" :crumbs="[['label' => 'Gallery', 'href' => '/gallery'], ['label' => 'Skins', 'href' => GalleryQuery::filterHref($filters, ['kind' => [Skins::KIND]])], ['label' => $skin['title']]]">
            @if ($skin['description'] !== null)
                <span class="whitespace-pre-wrap break-words">{{ $skin['description'] }}</span>
            @endif
        </x-ui.page-header>

        <x-moderation.notice :state="session('skinModeration')" />

        <div role="note" class="flex flex-col gap-3 rounded-md border border-amber-900 bg-card p-4 text-sm text-amber-200">
            <p>This listing was removed. It is not in the gallery, and only moderators can open this page. Its repo cannot be added again.</p>
            <form method="post" action="/moderation/skins/restore">
                @csrf
                <input type="hidden" name="skin_id" value="{{ $skin['id'] }}">
                <button type="submit" class="{{ Ui::button() }}">Restore the listing</button>
            </form>
        </div>

        <dl class="grid grid-cols-1 gap-6 sm:grid-cols-2">
            <div class="flex min-w-0 flex-col gap-1"><dt class="text-sm text-neutral-400">Repo</dt><dd class="break-all text-sm"><a href="https://github.com/{{ $skin['repo'] }}" rel="noreferrer nofollow" class="{{ Ui::LINK }}">github.com/{{ $skin['repo'] }}</a></dd></div>
            <div class="flex min-w-0 flex-col gap-1"><dt class="text-sm text-neutral-400">Author</dt><dd class="break-words text-sm text-neutral-100">{{ $skin['author'] ?? 'Not given' }}</dd></div>
            <div class="flex min-w-0 flex-col gap-1"><dt class="text-sm text-neutral-400">Licence</dt><dd class="break-words text-sm text-neutral-100">{{ $skin['licence'] ?? 'Not given' }}</dd></div>
            <div class="flex flex-col gap-1"><dt class="text-sm text-neutral-400">Listed</dt><dd class="text-sm text-neutral-100"><x-ui.date-time :value="$skin['created_at']" /></dd></div>
        </dl>
    </div>
</main>
@endsection
