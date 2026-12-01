@extends('layouts.app', ['title' => 'Edit '.$server->label.' - Moderation'])
@use('App\Domain\Replays\LobbyServerEdit')
@use('App\Domain\Replays\LobbyServerPages')
@use('App\Domain\Replays\LobbyServers')
@use('App\Support\Ui')
@php
    $state = session('lobbyServersState');
    $path = '/moderation/lobby-servers/'.$server->id;
    $section = 'flex flex-col gap-4 border-t border-neutral-900 pt-6';
    $label = 'flex flex-col gap-1.5 text-sm';
    $value = fn (string $field) => (string) old($field, $server->{$field} ?? '');
    $checked = fn (string $field) => session()->hasOldInput() ? old($field) !== null : (bool) $server->{$field};
    $crumbs = [['label' => 'Lobby servers', 'href' => '/moderation/lobby-servers'], ['label' => $server->label]];
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-moderation.nav current="lobbyServers" />
    <div class="relative z-10 {{ Ui::PAGE_FORM }} flex flex-col gap-6 py-12">
        <x-ui.page-header :title="'Edit '.$server->label" :crumbs="$crumbs">
            What the public page shows. Addresses and the address name are changed on the <a href="/moderation/lobby-servers" class="{{ Ui::LINK }}">list of servers</a>.
        </x-ui.page-header>

        @if ($server->slug === null)
            <p class="{{ Ui::CARD }} text-sm text-neutral-400">This server has no public page yet. Give it an address name on the list of servers.</p>
        @else
            <p class="text-sm"><a href="/servers/{{ $server->slug }}" class="{{ Ui::LINK }} inline-block py-1">View the public page</a></p>
        @endif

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
                @foreach (['protocol' => ['Protocol', LobbyServerPages::PROTOCOLS], 'tls' => ['TLS', LobbyServerPages::TLS]] as $field => [$name, $options])
                    <label class="{{ $label }}">
                        <span class="text-neutral-400">{{ $name }}</span>
                        <select name="{{ $field }}" class="{{ Ui::FIELD }}">
                            <option value="">Not given</option>
                            @foreach ($options as $key => $option)
                                <option value="{{ $key }}" @selected($value($field) === $key)>{{ $option }}</option>
                            @endforeach
                        </select>
                    </label>
                @endforeach
                <label class="flex items-start gap-3 text-sm">
                    <input type="checkbox" name="self_signed" value="1" @checked($checked('self_signed')) class="mt-0.5 size-6 shrink-0">
                    <span class="flex flex-col gap-1">
                        <span class="text-neutral-200">Self-signed certificate</span>
                        <span class="text-neutral-400">Tick when the server's TLS certificate is its own and no authority signed it, as uberserver's is. Coilbox can then be told to accept it.</span>
                    </span>
                </label>
                <label class="flex items-start gap-3 text-sm">
                    <input type="checkbox" name="listed" value="1" @checked($checked('listed')) class="mt-0.5 size-6 shrink-0">
                    <span class="flex flex-col gap-1">
                        <span class="text-neutral-200">Listed</span>
                        <span class="text-neutral-400">Shown on the servers list. Unlisted, the page still opens for anyone with the link.</span>
                    </span>
                </label>
                <div>
                    <button type="submit" class="{{ Ui::button('primary') }}" data-busy-label="Saving…">Save the server</button>
                </div>
            </form>
        </section>

        @foreach ([
            ['logo', 'icon', 'Icon', 'Shown small beside the name. Square works best. PNG or WebP, up to '.$maxImageKb.' KB. A larger picture or a JPEG is shrunk or converted before it is sent.', 'size-16 object-contain'],
            ['banner', 'banner', 'Banner', 'Shown across the top of the page, cropped to fit. PNG or WebP, up to '.$maxImageKb.' KB. A larger picture or a JPEG is shrunk or converted before it is sent.', 'h-32 w-full object-cover'],
        ] as [$kind, $column, $name, $help, $shape])
            @php($url = LobbyServerPages::pictureUrl($server, $column))
            <section class="{{ $section }}" aria-labelledby="server-{{ $column }}">
                <h2 id="server-{{ $column }}" class="{{ Ui::SECTION_LABEL }}">{{ $name }}</h2>
                <p class="text-sm text-neutral-400">{{ $help }}</p>
                @if ($url !== null)
                    <img src="{{ $url }}" alt="The current {{ strtolower($name) }}" class="rounded-md border border-neutral-800 bg-black {{ $shape }}">
                @endif
                {{-- The game picture script shrinks or converts the file and writes what it did into `note`. --}}
                <form method="post" action="{{ $path }}/image" enctype="multipart/form-data" class="flex flex-col gap-3" data-game-image>
                    @csrf
                    <input type="hidden" name="kind" value="{{ $kind }}">
                    <input type="hidden" name="note" value="">
                    <label for="server-{{ $column }}-file" class="text-sm text-neutral-400">{{ $name }} file</label>
                    <input id="server-{{ $column }}-file" type="file" name="image" accept="image/png,image/webp,image/jpeg" required class="{{ Ui::FILE }}">
                    <p role="alert" class="hidden text-sm text-red-400" data-refusal></p>
                    <div class="flex flex-wrap items-center gap-3">
                        @php($action = ($url === null ? 'Upload ' : 'Replace ').strtolower($name))
                        <button type="submit" class="{{ Ui::button() }}" data-label="{{ $action }}">{{ $action }}</button>
                    </div>
                </form>
                @if ($url !== null)
                    <form method="post" action="{{ $path }}/image/remove">
                        @csrf
                        <input type="hidden" name="kind" value="{{ $kind }}">
                        <button type="submit" class="{{ Ui::button('quiet') }}">Remove {{ strtolower($name) }}</button>
                    </form>
                @endif
            </section>
        @endforeach
    </div>
</main>
@vite('resources/js/games/edit.ts')
<x-ui.busy-submit />
@endsection
