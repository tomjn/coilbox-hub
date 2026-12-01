@extends('layouts.app', [
    'title' => 'Player not found',
    'description' => 'The hub has no page for that player.',
])

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="skirmish" :strength="0.05" />
    <div class="relative z-10 flex flex-col gap-8 py-12 {{ App\Support\Ui::PAGE_WIDE }}">
        <x-ui.page-header title="Player not found">
            <p>{{ $unnamed ? 'The hub has replays of that player, but no page for them yet.' : 'The hub has no replays of that player.' }}</p>
            <p class="mt-1 text-sm">{{ $unnamed ? 'Player pages start once a moderator gives their lobby server an address name.' : 'A player appears once somebody shares a replay they played in, on a lobby server the hub knows.' }}</p>
            <p class="mt-1 text-sm"><a class="{{ App\Support\Ui::LINK }}" href="/replays">See the shared replays</a></p>
        </x-ui.page-header>
        @if (($claimView ?? []) !== [])
            {{-- A claim made before any replay of the account, so its owner and moderators can manage it here. --}}
            <x-players.claim :path="$claimView['path']" :claim="$claimView['claim']" :claimant="$claimView['claimant']" :owner="$claimView['owner']" :moderator="$claimView['moderator']" />
        @endif
    </div>
</main>
@endsection

@if (($claimView['claim'] ?? null) !== null)
    <x-ui.busy-submit />
@endif
