@extends('layouts.app', ['title' => 'Edit '.$server->label, 'robots' => 'noindex'])
@use('App\Domain\Replays\LobbyServerEdit')
@use('App\Domain\Replays\LobbyServers')
@use('App\Support\Ui')
@php
    $state = session('lobbyServersState');
    $page = '/servers/'.rawurlencode($server->slug);
    $path = $page.'/edit';
    $section = 'flex flex-col gap-4 border-t border-neutral-900 pt-6';
    $label = 'flex flex-col gap-1.5 text-sm';
    $value = fn (string $field) => (string) old($field, $server->{$field} ?? '');
    $listed = session()->hasOldInput() ? old('listed') !== null : (bool) $server->listed;
    $crumbs = [['label' => 'Lobby servers', 'href' => '/servers'], ['label' => $server->label, 'href' => $page], ['label' => 'Edit']];
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="relative z-10 {{ Ui::PAGE_FORM }} flex flex-col gap-6 py-12">
        <x-ui.page-header :title="'Edit '.$server->label" :crumbs="$crumbs">
            What the server's page shows. Addresses, protocol and TLS decide which replays belong to the server, so only a moderator can change those.
        </x-ui.page-header>

        <p class="text-sm"><a href="{{ $page }}" class="{{ Ui::LINK }} inline-block py-1">View the page</a></p>

        @if ($state)
            <x-moderation.notice :state="$state" />
        @endif

        <section class="{{ $section }}" aria-labelledby="server-details">
            <h2 id="server-details" class="{{ Ui::SECTION_LABEL }}">Details</h2>
            <form method="post" action="{{ $path }}" class="flex flex-col gap-4">
                @csrf
                <label class="{{ $label }}">
                    <span class="text-neutral-400">Name</span>
                    <input name="label" required maxlength="{{ LobbyServers::LABEL_MAX }}" value="{{ $value('label') }}" autocomplete="off" class="{{ Ui::FIELD }}">
                </label>
                <label class="{{ $label }}">
                    <span class="text-neutral-400">Description, optional</span>
                    <textarea name="description" rows="6" maxlength="{{ LobbyServerEdit::DESCRIPTION_MAX }}" class="{{ Ui::FIELD }}">{{ $value('description') }}</textarea>
                </label>
                <label class="{{ $label }}">
                    <span class="text-neutral-400">Website, optional</span>
                    <input type="url" name="website" maxlength="{{ LobbyServerEdit::URL_MAX }}" value="{{ $value('website') }}" placeholder="https://" class="{{ Ui::FIELD }}">
                </label>
                <label class="{{ $label }}">
                    <span class="text-neutral-400">Discord invite, optional</span>
                    <input type="url" name="discord" maxlength="{{ LobbyServerEdit::URL_MAX }}" value="{{ $value('discord') }}" placeholder="https://discord.gg/" class="{{ Ui::FIELD }}">
                </label>
                <label class="flex items-start gap-3 text-sm">
                    <input type="checkbox" name="listed" value="1" @checked($listed) class="mt-0.5 size-6 shrink-0">
                    <span class="flex flex-col gap-1">
                        <span class="text-neutral-200">Listed</span>
                        <span class="text-neutral-400">Shown on the servers list and to Coilbox. Unlisted, the page still opens for anyone with the link.</span>
                    </span>
                </label>
                <div>
                    <button type="submit" class="{{ Ui::button('primary') }}" data-busy-label="Saving…">Save the server</button>
                </div>
            </form>
        </section>

        <x-servers.picture-forms :server="$server" :path="$page" :max-image-kb="$maxImageKb" :section="$section" />
    </div>
</main>
@vite('resources/js/games/edit.ts')
<x-ui.busy-submit />
@endsection
