@extends('layouts.app', ['title' => 'Lobby servers - Moderation'])
@use('App\Domain\Replays\LobbyServers')
@use('App\Support\Ui')
@php
    $state = session('lobbyServersState');
    $problems = session('lobbyServersProblems', []);
    $problem = fn (string $field) => $problems[$field] ?? null;
    $wrong = 'text-red-300';
    $unnamed = count(array_filter($servers, fn ($s) => $s['slug'] === null));
    $card = 'flex flex-col gap-3 rounded-md border border-neutral-800 bg-card p-4 text-sm';
    $replays = fn (int $n) => $n === 1 ? '1 replay' : $n.' replays';
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="archives" :strength="0.08" />
    <x-moderation.nav current="lobbyServers" />
    <div class="relative z-10 {{ Ui::PAGE_READING }} flex flex-col gap-6 py-12">
        <x-ui.page-header title="Lobby servers">The hub tells players apart by lobby server and account number, not by name, because the same number on two servers is two different people. A replay does not say which server it was played on, so Coilbox and autohosts send the host and port they were connected to. A replay belongs to the server that has that address. One server can have several addresses, each with its own protocol and TLS, as Beyond All Reason has a plain Uberserver address and a Tachyon one with TLS.</x-ui.page-header>

        @if ($state)
            <x-moderation.notice :state="$state" />
        @endif

        <section class="flex flex-col gap-4" aria-labelledby="lobby-conflicts">
            <h2 id="lobby-conflicts" class="{{ Ui::SECTION_LABEL }}">Senders who disagree</h2>
            <p class="text-sm text-neutral-400">These replays were sent with addresses of different servers, so the hub does not know which server they were played on. An autohost's address stands over Coilbox's. Adding an address to the server it belongs to settles a replay whose senders only named one server's hosts.</p>
            @if ($conflicts === [])
                <p class="{{ Ui::CARD }} text-sm text-neutral-400">No replay has senders who disagree.</p>
            @else
                @if ($conflictCount > count($conflicts))
                    <p class="text-sm text-neutral-400">Showing the newest {{ count($conflicts) }} of {{ $conflictCount }}. Settle these to see the rest.</p>
                @endif
                <ul class="flex flex-col gap-3">
                    @foreach ($conflicts as $c)
                        <li class="{{ $card }}">
                            @if ($c['state'] === 'listed')
                                <a href="/replays/{{ $c['game_id'] }}" class="{{ Ui::LINK }} break-all font-mono">{{ $c['game_id'] }}</a>
                            @else
                                <span class="break-all font-mono text-neutral-200">{{ $c['game_id'] }}</span>
                            @endif
                            <ul class="flex flex-col gap-1 text-neutral-300">
                                @foreach ($c['senders'] as $s)
                                    <li>{{ $s['name'] }}{{ $s['autohost'] ? ' (autohost)' : '' }}: <span class="font-mono">{{ $s['host'] }}:{{ $s['port'] }}</span></li>
                                @endforeach
                            </ul>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="flex flex-col gap-4 border-t border-neutral-900 pt-6" aria-labelledby="lobby-servers">
            <h2 id="lobby-servers" class="{{ Ui::SECTION_LABEL }}">Servers</h2>
            @if ($servers === [])
                <p class="{{ Ui::CARD }} text-sm text-neutral-400">No lobby server is listed yet.</p>
            @else
                @if ($unnamed > 0)
                    <form method="post" action="/moderation/lobby-servers/slugs" class="flex flex-wrap items-center justify-between gap-3 text-sm text-neutral-400">
                        @csrf
                        <p class="min-w-0 flex-1 basis-64">{{ $unnamed === 1 ? '1 server has' : $unnamed.' servers have' }} no address name, so {{ $unnamed === 1 ? 'it is' : 'they are' }} missing from the servers list and the API. This gives each one a name worked out from its own, as the form below does.</p>
                        <button type="submit" class="{{ Ui::button() }}">Give them address names</button>
                    </form>
                @endif
                <ul class="flex flex-col gap-3">
                    @foreach ($servers as $s)
                        <li class="{{ $card }}">
                            <div class="flex flex-wrap items-baseline justify-between gap-3">
                                <span class="min-w-0 break-words font-medium text-neutral-100">{{ $s['label'] }}</span>
                                <span class="flex flex-wrap gap-x-4">
                                    <a href="/moderation/lobby-servers/{{ $s['id'] }}" class="{{ Ui::LINK }} py-1">Edit the page<span class="sr-only"> for {{ $s['label'] }}</span></a>
                                    @if ($s['slug'] !== null)
                                        <a href="/servers/{{ $s['slug'] }}" class="{{ Ui::LINK }} py-1">View the page<span class="sr-only"> for {{ $s['label'] }}</span></a>
                                    @endif
                                </span>
                            </div>
                            @if ($s['slug'] === null)
                                <p class="rounded-md border border-amber-800/70 bg-amber-950/40 px-3 py-2 text-amber-200">No address name. {{ $s['label'] }} is missing from the <a href="/servers" class="{{ Ui::LINK }}">servers list</a> and the API until it has one.</p>
                            @endif
                            @unless ($s['listed'])
                                <p class="text-neutral-400">Unlisted. It is left off the <a href="/servers" class="{{ Ui::LINK }}">servers list</a> and Coilbox{{ $s['slug'] === null ? ', and it has no page until it has an address name.' : ', and its page still opens.' }}</p>
                            @endunless
                            <form method="post" action="/moderation/lobby-servers/slug" class="flex flex-wrap items-end gap-3">
                                @csrf
                                <input type="hidden" name="id" value="{{ $s['id'] }}">
                                <label class="flex min-w-0 flex-1 basis-48 flex-col gap-1 text-neutral-300">Address name for {{ $s['label'] }}
                                    <input name="slug" maxlength="40" value="{{ $s['slug'] }}" placeholder="bar" aria-describedby="slug-help-{{ $s['id'] }}" class="{{ Ui::FIELD }} font-mono">
                                </label>
                                <button type="submit" class="{{ Ui::button() }}">Set the address name</button>
                            </form>
                            <p id="slug-help-{{ $s['id'] }}" class="text-neutral-400">1 to 40 lower case letters, digits and single hyphens. {{ $s['slug'] === null ? 'Player pages on this server need an address name. So does the server\'s own page, which is missing until then.' : 'Player pages on this server use it in their addresses, as does the server\'s own page. Changing it changes those addresses.' }}</p>
                            <ul class="flex flex-col gap-3">
                                @foreach ($s['addresses'] as $a)
                                    <li class="flex flex-col gap-2 border-t border-neutral-900 pt-3 first:border-t-0 first:pt-0">
                                        <div class="flex flex-wrap items-center justify-between gap-3">
                                            <span><span class="break-all font-mono text-neutral-200">{{ $a['host'] }}:{{ $a['port'] }}</span> <span class="text-neutral-400">{{ $replays($a['replays']) }}{{ $a['guessed'] > 0 ? ', '.$a['guessed'].' of them guessed from the game because no sender named a server' : '' }}</span></span>
                                            <x-moderation.confirm label="Remove" :name="$a['host'].':'.$a['port']" size="sm">
                                                <p>{{ $a['replays'] === 0 ? 'No replay was sent with this address.' : 'The '.$replays($a['replays']).' sent with it '.($a['replays'] === 1 ? 'keeps the address, but belongs' : 'keep the address, but belong').' to no server until one has it again.' }}</p>
                                                <form method="post" action="/moderation/lobby-servers/addresses/remove">
                                                    @csrf
                                                    <input type="hidden" name="id" value="{{ $a['id'] }}">
                                                    <button type="submit" class="{{ Ui::button('destructive') }}">Remove {{ $a['host'] }}:{{ $a['port'] }}</button>
                                                </form>
                                            </x-moderation.confirm>
                                        </div>
                                        <form method="post" action="/moderation/lobby-servers/addresses/connection" class="flex flex-wrap items-end gap-3">
                                            @csrf
                                            <input type="hidden" name="id" value="{{ $a['id'] }}">
                                            <div class="min-w-0 flex-1 basis-full sm:basis-0">
                                                <x-moderation.lobby-connection :for="$a['host'].':'.$a['port']" :protocol="$a['protocol']" :tls="$a['tls']" :self-signed="$a['self_signed']" />
                                            </div>
                                            <button type="submit" class="{{ Ui::button() }}">Save<span class="sr-only"> how to connect to {{ $a['host'] }}:{{ $a['port'] }}</span></button>
                                        </form>
                                    </li>
                                @endforeach
                            </ul>
                            <form method="post" action="/moderation/lobby-servers/addresses" class="flex flex-wrap gap-3">
                                @csrf
                                <input type="hidden" name="id" value="{{ $s['id'] }}">
                                <label class="min-w-0 flex-1 basis-48"><span class="sr-only">Host for {{ $s['label'] }}</span>
                                    <input name="host" maxlength="253" placeholder="Host" class="{{ Ui::FIELD }}">
                                </label>
                                <label class="w-24"><span class="sr-only">Port for {{ $s['label'] }}</span>
                                    <input name="port" inputmode="numeric" placeholder="Port" class="{{ Ui::FIELD }}">
                                </label>
                                <div class="basis-full text-sm"><x-moderation.lobby-connection :for="'the new address of '.$s['label']" /></div>
                                <button type="submit" class="{{ Ui::button() }}">Add an address</button>
                            </form>
                            <x-moderation.confirm label="Remove server" :name="$s['label']" size="sm">
                                <p>Its replays keep the addresses they were sent with, but belong to no server until one has those addresses again.</p>
                                <form method="post" action="/moderation/lobby-servers/delete">
                                    @csrf
                                    <input type="hidden" name="id" value="{{ $s['id'] }}">
                                    <button type="submit" class="{{ Ui::button('destructive') }}">Remove {{ $s['label'] }}</button>
                                </form>
                            </x-moderation.confirm>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="flex flex-col gap-4 border-t border-neutral-900 pt-6" aria-labelledby="lobby-unknown">
            <h2 id="lobby-unknown" class="{{ Ui::SECTION_LABEL }}">Addresses no server has</h2>
            @if ($unknown === [])
                <p class="{{ Ui::CARD }} text-sm text-neutral-400">Every address replays were sent with belongs to a server.</p>
            @else
                <ul class="flex flex-col gap-3">
                    @foreach ($unknown as $i => $u)
                        <li class="{{ $card }}">
                            <span><span class="break-all font-mono text-neutral-200">{{ $u['host'] }}:{{ $u['port'] }}</span> <span class="text-neutral-400">{{ $replays($u['replays']) }}</span></span>
                            @if ($servers !== [])
                                <form method="post" action="/moderation/lobby-servers/addresses" class="flex flex-wrap gap-3">
                                    @csrf
                                    <input type="hidden" name="host" value="{{ $u['host'] }}">
                                    <input type="hidden" name="port" value="{{ $u['port'] }}">
                                    <label class="sr-only" for="unknown-server-{{ $i }}">Server for {{ $u['host'] }}:{{ $u['port'] }}</label>
                                    <select id="unknown-server-{{ $i }}" name="id" class="{{ Ui::FIELD }} w-auto min-w-0 flex-1 basis-48">
                                        @foreach ($servers as $s)
                                            <option value="{{ $s['id'] }}">{{ $s['label'] }}</option>
                                        @endforeach
                                    </select>
                                    <div class="basis-full text-sm"><x-moderation.lobby-connection :for="$u['host'].':'.$u['port']" /></div>
                                    <button type="submit" class="{{ Ui::button() }}">Add to that server</button>
                                </form>
                            @endif
                            <form method="post" action="/moderation/lobby-servers" class="flex flex-wrap gap-3">
                                @csrf
                                <input type="hidden" name="host" value="{{ $u['host'] }}">
                                <input type="hidden" name="port" value="{{ $u['port'] }}">
                                <label class="sr-only" for="unknown-label-{{ $i }}">New server name for {{ $u['host'] }}:{{ $u['port'] }}</label>
                                <input id="unknown-label-{{ $i }}" name="label" maxlength="{{ LobbyServers::LABEL_MAX }}" placeholder="New server name" class="{{ Ui::FIELD }} w-auto min-w-0 flex-1 basis-48">
                                <div class="basis-full text-sm"><x-moderation.lobby-connection :for="'the new server at '.$u['host'].':'.$u['port']" /></div>
                                <button type="submit" class="{{ Ui::button() }}">Make a server</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <section class="flex flex-col gap-4 border-t border-neutral-900 pt-6" aria-labelledby="lobby-add">
            <h2 id="lobby-add" class="{{ Ui::SECTION_LABEL }}">Add a server</h2>
            <p class="text-sm text-neutral-400">The server's page, and its place on <a href="/servers" class="{{ Ui::LINK }}">the servers list</a> and in the API, come from its address name. Leave it blank to use the name.</p>
            <form method="post" action="/moderation/lobby-servers" class="flex flex-col gap-3">
                @csrf
                <label class="flex flex-col gap-1 text-sm text-neutral-300">Name
                    <input name="label" maxlength="{{ LobbyServers::LABEL_MAX }}" value="{{ old('label') }}" placeholder="Beyond All Reason" @if ($problem('label')) aria-invalid="true" aria-describedby="add-error-label" @endif class="{{ Ui::FIELD }}">
                    @if ($problem('label')) <span id="add-error-label" class="{{ $wrong }}">{{ $problem('label') }}</span> @endif
                </label>
                <div class="flex flex-wrap gap-3">
                    <label class="flex min-w-0 flex-1 flex-col gap-1 text-sm text-neutral-300">Host
                        <input name="host" maxlength="253" value="{{ old('host') }}" placeholder="server4.beyondallreason.info" @if ($problem('host')) aria-invalid="true" aria-describedby="add-error-host" @endif class="{{ Ui::FIELD }}">
                        @if ($problem('host')) <span id="add-error-host" class="{{ $wrong }}">{{ $problem('host') }}</span> @endif
                    </label>
                    <label class="flex w-28 flex-col gap-1 text-sm text-neutral-300">Port
                        <input name="port" inputmode="numeric" value="{{ old('port', '8200') }}" @if ($problem('port')) aria-invalid="true" aria-describedby="add-error-port" @endif class="{{ Ui::FIELD }}">
                        @if ($problem('port')) <span id="add-error-port" class="{{ $wrong }}">{{ $problem('port') }}</span> @endif
                    </label>
                </div>
                <div class="text-sm">
                    <x-moderation.lobby-connection for="the new server" :protocol="old('protocol')" :tls="old('tls')" :self-signed="(bool) old('self_signed')" />
                    @if ($problem('protocol')) <span class="{{ $wrong }}">{{ $problem('protocol') }}</span> @endif
                    @if ($problem('tls')) <span class="{{ $wrong }}">{{ $problem('tls') }}</span> @endif
                </div>
                <label class="flex flex-col gap-1 text-sm text-neutral-300">Address name, optional
                    <input name="slug" maxlength="40" value="{{ old('slug') }}" placeholder="bar" aria-describedby="add-slug-help{{ $problem('slug') ? ' add-error-slug' : '' }}" @if ($problem('slug')) aria-invalid="true" @endif class="{{ Ui::FIELD }} font-mono">
                    @if ($problem('slug')) <span id="add-error-slug" class="{{ $wrong }}">{{ $problem('slug') }}</span> @endif
                    <span id="add-slug-help" class="text-neutral-400">1 to 40 lower case letters, digits and single hyphens. Blank takes it from the name, with a number after it when another server has it.</span>
                </label>
                <button type="submit" class="{{ Ui::button('primary') }} self-start">Add the server</button>
            </form>
        </section>
    </div>
</main>
@endsection
