@extends('layouts.app', [
    'title' => $server['name'],
    'description' => $server['description'] ? \Illuminate\Support\Str::limit($server['description'], 200) : 'How to join the '.$server['name'].' lobby server, and what is played on it.',
    // An unlisted page is for people who have the link.
    'robots' => $server['listed'] ? null : 'noindex',
])
@use('App\Domain\Replays\LobbyServerPages')
@use('App\Support\Ui')
@php
    $term = 'text-neutral-400';
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="relative z-10 {{ Ui::PAGE_READING }} flex flex-col gap-8 py-12">
        <header class="flex flex-col gap-4">
            <x-ui.breadcrumb :crumbs="[['label' => 'Lobby servers', 'href' => '/servers'], ['label' => $server['name']]]" />
            @if ($server['banner'] !== null)
                <img src="{{ $server['banner'] }}" alt="" class="h-40 w-full rounded-lg border border-neutral-800 object-cover sm:h-56">
            @endif
            <div class="flex min-w-0 items-center gap-4">
                <x-servers.icon :url="$server['icon']" :name="$server['name']" class="size-16" />
                <h1 class="{{ Ui::H1 }} min-w-0">{{ $server['name'] }}</h1>
            </div>
            @if ($canEdit)
                <p><a href="/servers/{{ rawurlencode($server['slug']) }}/edit" class="{{ Ui::button() }} inline-block">Edit server page</a></p>
            @endif
            @if ($server['description'] !== null)
                <p class="max-w-prose whitespace-pre-line break-words text-neutral-300">{{ $server['description'] }}</p>
            @endif
            @if ($server['website'] !== null || $server['discord'] !== null)
                <ul class="flex flex-wrap gap-3">
                    @foreach (['website' => 'Website', 'discord' => 'Discord'] as $field => $label)
                        @if ($server[$field] !== null)
                            <li><a href="{{ $server[$field] }}" rel="nofollow noopener noreferrer" target="_blank" class="{{ Ui::button() }} inline-block">{{ $label }}</a></li>
                        @endif
                    @endforeach
                </ul>
            @endif
        </header>

        <section class="flex flex-col gap-4 border-t border-neutral-900 pt-6" aria-labelledby="server-join">
            <h2 id="server-join" class="{{ Ui::SECTION_LABEL }}">Add it to a lobby client</h2>
            <div class="{{ Ui::CARD }} flex flex-col gap-4 text-sm">
                @if ($server['addresses'] === [])
                    <p class="{{ $term }}">No address is listed for this server.</p>
                @else
                    <ul class="flex flex-col gap-4">
                        @foreach ($server['addresses'] as $a)
                            <li class="flex flex-col gap-1">
                                <span class="break-all font-mono text-neutral-100">{{ $a['host'] }}:{{ $a['port'] }}</span>
                                <dl class="flex flex-wrap gap-x-6 gap-y-1">
                                    <div class="flex gap-2"><dt class="{{ $term }}">Protocol</dt><dd class="text-neutral-100">{{ $a['protocol'] ?? 'Not given' }}</dd></div>
                                    <div class="flex gap-2"><dt class="{{ $term }}">TLS</dt><dd class="text-neutral-100">{{ $a['tls'] ?? 'Not given' }}{{ $a['self_signed'] && $a['tls'] !== null && $a['tls'] !== LobbyServerPages::TLS['none'] ? ', self-signed certificate' : '' }}</dd></div>
                                </dl>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </section>

        <section class="flex flex-col gap-6 border-t border-neutral-900 pt-6" aria-labelledby="server-figures">
            <div class="flex flex-col gap-1">
                <h2 id="server-figures" class="{{ Ui::SECTION_LABEL }}">From shared replays</h2>
                <x-replays.worked-out :at="$workedOut" />
            </div>
            <div class="grid gap-6 sm:grid-cols-2">
                <x-replays.figures title="Replays" :games="$server['replays']">
                    <p class="text-2xl font-semibold tabular-nums text-neutral-100">{{ \App\Domain\Replays\Figures::replays($server['replays']) }}</p>
                    <p class="text-sm"><a href="/replays?server={{ $server['slug'] }}" class="{{ Ui::LINK }} inline-block py-1">Replays on this server</a></p>
                </x-replays.figures>
                <x-replays.figures title="Players" :games="$server['player_replays']">
                    <p class="text-2xl font-semibold tabular-nums text-neutral-100">{{ number_format($server['players']) }} {{ $server['players'] === 1 ? 'player' : 'players' }}</p>
                    <p class="text-sm"><a href="/players?server={{ $server['slug'] }}" class="{{ Ui::LINK }} inline-block py-1">Players on this server</a></p>
                </x-replays.figures>
                <x-replays.figures title="Games" :games="array_sum(array_column($server['games'], 'replays'))">
                    <x-servers.counts :rows="$server['games']" href="/games/" key-name="shortname" class="text-sm" />
                </x-replays.figures>
                <x-replays.figures title="Most played maps" :games="$server['map_replays']">
                    <x-servers.counts :rows="$server['maps']" href="/map/" key-name="slug" class="text-sm" />
                </x-replays.figures>
            </div>
        </section>

        @if ($canAsk)
            <div class="border-t border-neutral-900 pt-6">
                <x-ui.ownership-ask kind="server" :path="'/servers/'.rawurlencode($server['slug'])" :asked="$asked" summary="Request ownership of this server" label="Say who you are and how you run the server, optional">The owner can change the name, description, links, icon and banner, and whether the server is listed.</x-ui.ownership-ask>
            </div>
        @endif
    </div>
</main>
<x-ui.busy-submit />
@endsection
