@extends('layouts.app', ['title' => 'Your uploads', 'robots' => 'noindex'])
@use('App\Domain\Mirrors\Removal')
@use('App\Support\Ui')
@php
    $state = session('uploadsState');
    $states = [
        'uploading' => ['Uploading', 'border-amber-900 text-amber-200'],
        'listed' => ['Listed', 'border-green-900 text-green-300'],
        'removed' => ['Removed', 'border-neutral-700 text-neutral-400'],
    ];
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="games" :strength="0.09" />
    <div class="relative z-10 {{ Ui::PAGE_FORM }} flex flex-col gap-8 py-12">
        <x-ui.page-header title="Your uploads" :crumbs="[['label' => 'Your account', 'href' => '/account'], ['label' => 'Your uploads']]">
            Maps and games you uploaded from Coilbox, and every upload of a game you own. Mirrors hold the files and the hub links to them.
        </x-ui.page-header>

        @if ($state)
            <p role="{{ $state['ok'] ? 'status' : 'alert' }}" class="rounded-md border px-3 py-2 text-sm {{ $state['ok'] ? 'border-green-900 bg-green-950/40 text-green-300' : 'border-red-900 bg-red-950/40 text-red-300' }}">{{ $state['message'] }}</p>
        @endif

        @if ($error)
            <p role="alert" class="rounded-md border border-red-950 bg-card p-6 text-sm text-red-300">Your uploads could not be read. Reload the page to try again.</p>
        @elseif ($archives === [])
            <div class="{{ Ui::CARD }} flex flex-col items-center gap-4 p-8 text-center">
                <x-ui.unit-art class="w-40" />
                <p class="text-sm text-neutral-400">Nothing yet. To share a map or game, open its page in Coilbox and upload it from there.</p>
                <a href="{{ config('hub.coilbox_url') }}" rel="noreferrer" class="{{ Ui::LINK }} text-sm">Get Coilbox</a>
            </div>
        @else
            <ul class="flex flex-col gap-4">
                @foreach ($archives as $a)
                    @php [$stateLabel, $stateClass] = $states[$a['state']] ?? [$a['state'], 'border-neutral-700 text-neutral-400']; @endphp
                    <li class="{{ Ui::CARD }} flex flex-col gap-3">
                        <div class="flex items-start justify-between gap-3">
                            <span class="min-w-0 break-all text-base font-medium">{{ $a['filename'] }}</span>
                            <span class="shrink-0 rounded-full border px-2 py-0.5 text-xs {{ $stateClass }}">{{ $stateLabel }}</span>
                        </div>
                        <p class="text-sm text-neutral-400">{{ ($a['kind'] === 'game' ? 'Game: ' : 'Map: ').$a['internal_name'].($a['version'] !== '' ? ', version '.$a['version'] : '').'.' }}</p>
                        @unless ($a['mine'])
                            <p class="text-sm text-neutral-400">Somebody else uploaded this to a game you own.</p>
                        @endunless
                        @if ($a['state'] === 'removed')
                            {{-- inline-flex drops the newline the date component leaves before the full stop. --}}
                            <p class="text-sm text-neutral-400">{{ Removal::LABELS[$a['removal_reason']] ?? 'Removed' }}, <span class="inline-flex"><x-ui.date-time :value="$a['removed_at']" />.</span></p>
                        @elseif ($a['state'] === 'listed')
                            <details class="group">
                                <summary class="{{ Ui::button('quiet', 'sm', 'block w-fit cursor-pointer list-none [&::-webkit-details-marker]:hidden') }}"><span class="group-open:hidden">Withdraw<span class="sr-only"> {{ $a['filename'] }}</span></span><span class="hidden group-open:inline">Cancel<span class="sr-only"> withdrawing {{ $a['filename'] }}</span></span></summary>
                                <form method="post" action="/account/uploads/withdraw" class="mt-3 flex flex-col gap-3 rounded-md border border-neutral-800 p-4">
                                    @csrf
                                    <input type="hidden" name="archive_id" value="{{ $a['id'] }}">
                                    <p class="text-sm text-neutral-300">The hub stops linking it at once, and every mirror deletes it on its next sync. You cannot undo this. This file, and its file name, can never be uploaded again.</p>
                                    <button type="submit" class="{{ Ui::button('destructive', 'base', 'self-start break-all text-left') }}">Withdraw {{ $a['filename'] }}</button>
                                </form>
                            </details>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</main>
@endsection
