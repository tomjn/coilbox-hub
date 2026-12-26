@extends('layouts.app', ['title' => 'Edit '.$server->label.' - Moderation'])
@use('App\Domain\Replays\LobbyServerEdit')
@use('App\Support\Ui')
@php
    $state = session('lobbyServersState');
    $path = '/moderation/lobby-servers/'.$server->id;
    $section = 'flex flex-col gap-4 border-t border-neutral-900 pt-6';
    $label = 'flex flex-col gap-1.5 text-sm';
    $crumbs = [['label' => 'Lobby servers', 'href' => '/moderation/lobby-servers'], ['label' => $server->label]];
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-moderation.nav current="lobbyServers" />
    <div class="relative z-10 {{ Ui::PAGE_FORM }} flex flex-col gap-6 py-12">
        <x-ui.page-header :title="'Edit '.$server->label" :crumbs="$crumbs">
            What the public page shows. Addresses, how to connect to each one and the address name are changed on the <a href="/moderation/lobby-servers" class="{{ Ui::LINK }}">list of servers</a>.
        </x-ui.page-header>

        @if ($server->slug === null)
            <p class="{{ Ui::CARD }} text-sm text-neutral-400">This server has no public page yet. Give it an address name on the list of servers.</p>
        @else
            <p class="text-sm"><a href="/servers/{{ $server->slug }}" class="{{ Ui::LINK }} inline-block py-1">View the public page</a></p>
        @endif

        <x-moderation.notice :state="$state" />

        <x-servers.details-form :server="$server" :path="$path" />

        <section class="{{ $section }}" aria-labelledby="server-map-service">
            <h2 id="server-map-service" class="{{ Ui::SECTION_LABEL }}">Map service</h2>
            <form method="post" action="{{ $path }}/map-service" class="flex flex-col gap-4">
                @csrf
                <label class="{{ $label }}">
                    <span class="text-neutral-400">Map service address, optional</span>
                    <input type="url" name="map_service_url" maxlength="{{ LobbyServerEdit::URL_MAX }}" value="{{ (string) old('map_service_url', $server->map_service_url ?? '') }}" placeholder="https://" aria-describedby="map-service-help" class="{{ Ui::FIELD }}">
                    <span id="map-service-help" class="text-neutral-400">An API that answers <span class="font-mono">find?category=map&amp;springname=&lt;name&gt;</span> in the springfiles format. It belongs to the server, not to one address. Only an http or https address is accepted. Leave it blank for none. Only moderators can set it.</span>
                </label>
                <div>
                    <button type="submit" class="{{ Ui::button() }}" data-busy-label="Saving…">Save the map service</button>
                </div>
            </form>
        </section>

        <x-servers.picture-forms :server="$server" :path="$path" :max-image-kb="$maxImageKb" />
    </div>
</main>
@vite('resources/js/games/edit.ts')
<x-ui.busy-submit />
@endsection
