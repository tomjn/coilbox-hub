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
    $none = [
        'open' => 'Nobody is asking right now.',
        'approved' => 'No request has been approved.',
        'declined' => 'No request has been declined.',
    ][$state];
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-moderation.nav current="ownership" />
    <div class="relative z-10 mx-auto flex w-full max-w-3xl flex-col gap-6 px-6 py-12">
        <div class="flex flex-col gap-2">
            <h1 class="text-2xl font-semibold tracking-tight">Ownership requests</h1>
            <p class="text-sm text-neutral-400">People asking to own a game, a map, every map by an author, or a widget listing. A game&rsquo;s owner edits its page. A map&rsquo;s owner says where it can be downloaded, and their profile lists it. Approving an author covers every map credited to that author, now and later. A widget&rsquo;s owner edits its listing and adds an image. Approving replaces the owner there was.</p>
        </div>

        <nav aria-label="Filter requests" class="flex flex-col gap-3 border-b border-neutral-900 pb-6">
            <div class="flex flex-wrap items-baseline gap-2">
                <span class="{{ $rowLabel }}">Kind</span>
                <a href="{{ OwnershipRequests::href(null, $state) }}" @if ($kind === null) aria-current="true" @endif class="{{ $chip($kind === null) }}">All</a>
                @foreach ($kinds as $id => $label)
                    <a href="{{ OwnershipRequests::href($kind === $id ? null : $id, $state) }}" @if ($kind === $id) aria-current="true" @endif class="{{ $chip($kind === $id) }}">{{ $label }}</a>
                @endforeach
            </div>
            <div class="flex flex-wrap items-baseline gap-2">
                <span class="{{ $rowLabel }}">State</span>
                @foreach (OwnershipRequests::STATES as $id => $label)
                    <a href="{{ OwnershipRequests::href($kind, $id) }}" @if ($state === $id) aria-current="true" @endif class="{{ $chip($state === $id) }}">{{ $label }}</a>
                @endforeach
            </div>
        </nav>

        @if (session('ownershipError'))
            <p role="alert" class="text-sm text-red-400">{{ session('ownershipError') }}</p>
        @endif
        @foreach ($failed as $id)
            <p role="alert" class="text-sm text-red-400">{{ $kinds[$id] }} could not be read. Reload the page to try again.</p>
        @endforeach

        @if ($rows === [])
            @if ($failed === [])
                <p class="text-sm text-neutral-400">{{ $none }}</p>
            @endif
        @else
            <ul class="flex flex-col gap-4">
                @foreach ($rows as $request)
                    <li class="flex flex-col gap-3 rounded-md border border-neutral-900 p-4">
                        <div class="flex flex-col gap-1">
                            <a href="{{ $request['href'] }}" class="min-w-0 break-words font-medium text-neutral-100 underline-offset-4 hover:underline active:underline">{{ $request['what'] }}</a>
                            <p class="text-sm text-neutral-400">Asked by {{ $request['requested_by_name'] }}, <x-ui.date-time :value="$request['created_at']" /></p>
                            <p class="text-sm text-neutral-400">{{ $request['owner'] === null ? 'No owner yet.' : 'Owned by '.$request['owner'].'.' }}</p>
                            @if ($request['note'])
                                <p class="break-words text-sm text-neutral-300">{{ $request['note'] }}</p>
                            @endif
                        </div>
                        @if ($state === 'open')
                            <form method="post" action="/moderation/ownership/decide" class="flex gap-2">
                                @csrf
                                <input type="hidden" name="kind" value="{{ $request['kind'] }}">
                                <input type="hidden" name="request_id" value="{{ $request['id'] }}">
                                @if ($kind !== null)<input type="hidden" name="show_kind" value="{{ $kind }}">@endif
                                <button type="submit" name="approve" value="true" class="{{ Ui::button('ghost', 'md') }}">Approve<span class="sr-only"> {{ $request['what'] }}</span></button>
                                <button type="submit" name="approve" value="false" class="{{ Ui::button('quiet', 'md') }}">Decline<span class="sr-only"> {{ $request['what'] }}</span></button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
</main>
@endsection
