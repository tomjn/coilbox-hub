@extends('layouts.app', ['title' => 'Ownership requests - Moderation'])
@use('App\Domain\Moderation\OwnershipRequests')
@use('App\Support\Ui')
@php
    // The gallery's filter chips, so a filter looks the same everywhere on the hub.
    $chip = fn (bool $active) => $active
        ? 'rounded-full bg-neutral-100 px-3 py-1 text-sm font-medium text-neutral-900'
        : 'rounded-full border border-neutral-800 px-3 py-1 text-sm text-neutral-400 transition-colors hover:border-neutral-600 active:border-neutral-500 hover:text-neutral-200 active:text-neutral-200';
    $rowLabel = 'w-12 shrink-0 text-sm uppercase tracking-wide text-neutral-400';
    $kinds = OwnershipRequests::KINDS;
    // What approving gives the asker, on each card, so nobody has to remember it.
    $effects = [
        'game' => "The owner edits the game's page.",
        'map' => 'The owner says where the map can be downloaded, and their profile lists it.',
        'author' => 'Covers every map credited to this author, now and later.',
        'widget' => 'The owner edits the listing and adds an image.',
        'skin' => 'The owner adds a picture and can have the listing fetched again.',
        'server' => 'The owner edits the name, description, links, icon and banner, and whether it is listed. Addresses, protocol and TLS stay with moderators.',
        'player' => 'Coilbox says the asker signs in as this account, which the hub cannot check. The claimant can hide the page or their old names, and turn off the link to their hub profile. A moderator removes a claim from the player page.',
    ];
    $none = [
        'open' => 'Nobody is asking right now.',
        'approved' => 'No request has been approved.',
        'declined' => 'No request has been declined.',
    ][$state];
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-moderation.nav current="ownership" />
    <div class="relative z-10 {{ Ui::PAGE_READING }} flex flex-col gap-6 py-12">
        <x-ui.page-header title="Ownership requests">People asking to own a game, a map, every map by an author, a widget or skin listing or a lobby server's page, and claims on player pages from Coilbox.</x-ui.page-header>

        <nav aria-label="Filter requests" class="flex flex-col gap-3 border-b border-neutral-900 pb-6">
            <div class="flex flex-wrap items-baseline gap-2">
                <span class="{{ $rowLabel }}">Kind</span>
                <a href="{{ OwnershipRequests::href(null, $state) }}" @if ($kind === null) aria-current="true" @endif class="{{ $chip($kind === null) }}">All @if ($unread === [])<span class="tabular-nums opacity-70">{{ array_sum($counts) }}</span>@endif</a>
                @foreach ($kinds as $id => $label)
                    <a href="{{ OwnershipRequests::href($kind === $id ? null : $id, $state) }}" @if ($kind === $id) aria-current="true" @endif class="{{ $chip($kind === $id) }}">{{ $label }} @if (! in_array($id, $unread, true))<span class="tabular-nums opacity-70">{{ $counts[$id] ?? 0 }}</span>@endif</a>
                @endforeach
            </div>
            <div class="flex flex-wrap items-baseline gap-2">
                <span class="{{ $rowLabel }}">State</span>
                @foreach (OwnershipRequests::STATES as $id => $label)
                    <a href="{{ OwnershipRequests::href($kind, $id) }}" @if ($state === $id) aria-current="true" @endif class="{{ $chip($state === $id) }}">{{ $label }}</a>
                @endforeach
            </div>
        </nav>

        <x-moderation.notice :state="session('ownershipError') ? ['ok' => false, 'message' => session('ownershipError')] : (session('ownershipDone') ? ['ok' => true, 'message' => session('ownershipDone')] : null)" />
        @foreach ($failed as $id)
            <p role="alert" class="text-sm text-red-400">{{ $kinds[$id] }} could not be read. Reload the page to try again.</p>
        @endforeach

        @if ($rows === [])
            @if ($failed === [])
                <p class="{{ Ui::CARD }} text-sm text-neutral-400">{{ $none }}</p>
            @endif
        @else
            <ul class="flex flex-col gap-4">
                @foreach ($rows as $request)
                    @php $replaces = $request['replaces']; @endphp
                    <li class="{{ Ui::CARD }} flex flex-col gap-3">
                        <div class="flex flex-col gap-1">
                            <a href="{{ $request['href'] }}" class="min-w-0 break-words text-lg font-medium text-neutral-100 underline-offset-4 hover:underline active:underline">{{ $request['what'] }}</a>
                            <p class="text-sm text-neutral-400">Asked by {{ $request['requested_by_name'] }}, <x-ui.date-time :value="$request['created_at']" /></p>
                            @if ($state !== 'open' && $request['decided_at'])
                                <p class="text-sm text-neutral-400">{{ ucfirst($state) }} by {{ $request['decided_by_name'] ?? 'an account that has since closed' }}, <x-ui.date-time :value="$request['decided_at']" /></p>
                            @endif
                        </div>
                        @if ($request['note'])
                            <blockquote class="break-words border-l-2 border-neutral-700 pl-3 text-sm whitespace-pre-wrap text-neutral-300">{{ $request['note'] }}</blockquote>
                        @endif
                        <p class="text-sm text-neutral-400">{{ $effects[$request['kind']] }}</p>
                        @if ($state === 'open' && $replaces)
                            <p class="text-sm text-amber-300">Owned by {{ $request['owner'] }}. Approving takes it from them.</p>
                        @else
                            <p class="text-sm text-neutral-400">{{ $request['owner'] === null ? 'No owner yet.' : 'Owned by '.$request['owner'].'.' }}</p>
                        @endif
                        @if ($state === 'open')
                            <form method="post" action="/moderation/ownership/decide" class="flex flex-wrap items-start gap-2">
                                @csrf
                                <input type="hidden" name="kind" value="{{ $request['kind'] }}">
                                <input type="hidden" name="request_id" value="{{ $request['id'] }}">
                                <input type="hidden" name="what" value="{{ $request['what'] }}">
                                <input type="hidden" name="asker" value="{{ $request['requested_by_name'] }}">
                                @if ($kind !== null)<input type="hidden" name="show_kind" value="{{ $kind }}">@endif
                                @if ($replaces)
                                    {{-- A second click, because nothing on the hub gives it back to the owner it is taken from. --}}
                                    <x-moderation.confirm :label="'Approve and replace '.$request['owner']" :name="$request['what']">
                                        <p>{{ $request['owner'] }} stops owning it, and {{ $request['requested_by_name'] }} owns it instead. The hub has no button to undo this.</p>
                                        <div>
                                            <button type="submit" name="approve" value="true" class="{{ Ui::button('destructive') }}">Yes, give it to {{ $request['requested_by_name'] }}</button>
                                        </div>
                                    </x-moderation.confirm>
                                @else
                                    <button type="submit" name="approve" value="true" class="{{ Ui::button('ghost') }}">Approve<span class="sr-only"> {{ $request['what'] }}</span></button>
                                @endif
                                <button type="submit" name="approve" value="false" class="{{ Ui::button('quiet') }}">Decline<span class="sr-only"> {{ $request['what'] }}</span></button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</main>
@endsection
