@extends('layouts.app', ['title' => 'Edit '.$server->label, 'robots' => 'noindex'])
@use('App\Support\Ui')
@php
    $state = session('lobbyServersState');
    $page = '/servers/'.rawurlencode($server->slug);
    $path = $page.'/edit';
    $crumbs = [['label' => 'Lobby servers', 'href' => '/servers'], ['label' => $server->label, 'href' => $page], ['label' => 'Edit']];
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="relative z-10 {{ Ui::PAGE_FORM }} flex flex-col gap-6 py-12">
        <x-ui.page-header :title="'Edit '.$server->label" :crumbs="$crumbs">
            What the server's page shows. Addresses decide which replays belong to the server, so only a moderator can change those.
        </x-ui.page-header>

        <p class="text-sm"><a href="{{ $page }}" class="{{ Ui::LINK }} inline-block py-1">View the page</a></p>

        <x-moderation.notice :state="$state" />

        <x-servers.details-form :server="$server" :path="$path" />

        <x-servers.picture-forms :server="$server" :path="$page" :max-image-kb="$maxImageKb" />
    </div>
</main>
@vite('resources/js/games/edit.ts')
<x-ui.busy-submit />
@endsection
