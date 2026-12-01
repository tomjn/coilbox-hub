@php
    $title = $server === null ? 'Players' : 'Players on '.$server->label;
@endphp
@extends('layouts.app', [
    'title' => $title,
    'description' => 'Find a player in the match replays shared with Coilbox Hub, by any name they have used.',
])
@use('App\Domain\Gallery\GalleryQuery')
@use('App\Domain\Replays\Figures')
@use('App\Domain\Replays\Players')
@use('App\Support\Ui')
@php
    $href = function (int $number) use ($name, $server) {
        $query = array_filter([['q', $name], ['server', $server?->slug], ['page', $number === 1 ? null : (string) $number]], fn (array $pair) => $pair[1] !== null);

        return $query === [] ? '/players' : '/players?'.GalleryQuery::queryString($query);
    };
    $empty = 'mt-3 inline-block py-1 text-sm '.Ui::LINK;
    $cell = 'px-3 py-1 sm:px-4';
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="skirmish" :strength="0.05" />
    <div class="relative z-10 flex flex-col gap-6 py-12 {{ Ui::PAGE_READING }}">
        <x-ui.page-header :title="$title">
            <p>Everyone seen in the <a class="{{ Ui::LINK }}" href="/replays">replays shared with the hub</a>. Search by any name a player has used, or part of one.</p>
            @if ($server !== null)
                <p class="mt-1 text-sm"><a class="{{ Ui::LINK }} inline-block py-1" href="/players">Search every lobby server</a></p>
            @endif
        </x-ui.page-header>

        <form class="group flex flex-wrap items-center gap-2" action="/players" role="search" aria-label="Find a player" data-busy-form>
            <input type="search" name="q" value="{{ $name }}" placeholder="Player name..." aria-label="Player name" aria-keyshortcuts="/" class="{{ Ui::FIELD }} min-h-11 min-w-0 flex-1 sm:min-h-9" data-search-shortcut>
            @if ($server !== null)
                <input type="hidden" name="server" value="{{ $server->slug }}">
            @endif
            <button type="submit" class="{{ Ui::button() }} min-h-11 sm:min-h-9">Search</button>
        </form>

        @if ($players === [])
            <div class="rounded-md border border-neutral-800 bg-card p-8 text-center">
                @if ($count > 0)
                    <p class="text-sm text-neutral-400">That page is past the last player.</p>
                    <a class="{{ $empty }}" href="{{ $href(1) }}">Back to the first page</a>
                @elseif ($name !== null)
                    <p class="break-words text-sm text-neutral-400">No player has used a name containing "{{ $name }}"{{ $server === null ? '' : ' on '.$server->label }}.</p>
                    <a class="{{ $empty }}" href="/players">See every player</a>
                @else
                    <p class="text-sm text-neutral-400">No player has appeared in a shared replay{{ $server === null ? '' : ' on '.$server->label }} yet.</p>
                @endif
            </div>
        @else
            <div class="flex flex-col gap-2">
                <x-replays.worked-out :at="$workedOut" />
                <div class="rounded-md border border-neutral-800 bg-card">
                    <table class="w-full table-fixed text-left text-sm">
                        <thead class="text-xs text-neutral-400">
                            <tr class="border-b border-neutral-800">
                                <th scope="col" class="w-2/5 py-2 font-medium {{ $cell }}">Player</th>
                                <th scope="col" class="py-2 font-medium {{ $cell }}">Lobby server</th>
                                <th scope="col" class="w-1/4 py-2 text-right font-medium {{ $cell }}">Games played</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($players as $player)
                                <tr data-player>
                                    <th scope="row" class="border-t border-neutral-900 font-medium break-words {{ $cell }}"><a class="inline-block max-w-full py-2 break-words {{ Ui::LINK }}" href="{{ Players::href($player->slug, (int) $player->account_id) }}">{{ $player->name }}</a></th>
                                    <td class="border-t border-neutral-900 break-words text-neutral-300 {{ $cell }}">{{ $player->label }}</td>
                                    <td class="border-t border-neutral-900 text-right tabular-nums text-neutral-300 {{ $cell }}">{{ Figures::replays((int) $player->replays) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            @if ($lastPage > 1)
                <x-replays.pages :page="$page" :last="$lastPage" :count="$count" :href="$href" noun="player" />
            @endif
        @endif
    </div>
</main>
@endsection

@push('scripts')
    @vite('resources/js/maps/listing.js')
@endpush
