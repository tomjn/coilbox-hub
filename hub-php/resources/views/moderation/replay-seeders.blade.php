@extends('layouts.app', ['title' => 'Replay seeders - Moderation'])
@use('App\Support\Ui')
@php
    $state = session('replaySeedersState');
    $card = 'flex flex-col gap-2 rounded-md border border-neutral-800 bg-card p-4 text-sm';
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <x-ui.art-backdrop drawing="archives" :strength="0.08" />
    <x-moderation.nav current="replaySeeders" />
    <div class="relative z-10 {{ Ui::PAGE_READING }} flex flex-col gap-6 py-12">
        <x-ui.page-header title="Replay seeders">People with this grant can send replays from Coilbox of matches they did not play or watch, such as public matches for common maps. Every other check on the replay still applies. Moderators can send them without it.</x-ui.page-header>

        <x-moderation.notice :state="$state" />
        @if (isset($state['key']))
            <p class="break-all rounded-md border border-neutral-800 bg-black p-3 font-mono text-sm text-neutral-100">{{ $state['key'] }}</p>
        @endif

        <section class="flex flex-col gap-4" aria-labelledby="seeders-grants">
            <h2 id="seeders-grants" class="{{ Ui::SECTION_LABEL }}">Granted</h2>
            @if ($grants === [])
                <p class="{{ Ui::CARD }} text-sm text-neutral-400">Nobody has the grant yet.</p>
            @else
                <ul class="flex flex-col gap-3">
                    @foreach ($grants as $g)
                        @php $name = ($names[$g['user_id']] ?? '') ?: $g['user_id']; @endphp
                        <li class="{{ $card }}">
                            <div class="flex flex-wrap items-baseline justify-between gap-3">
                                <span class="font-medium text-neutral-100">{{ $name }}</span>
                                <span class="text-neutral-400"><x-ui.date-time :value="$g['granted_at']" /></span>
                            </div>
                            <p class="break-all font-mono text-neutral-400">{{ $g['user_id'] }}</p>
                            <p class="text-neutral-400">Granted by {{ ($names[$g['granted_by']] ?? '') ?: $g['granted_by'] }}</p>
                            <form method="post" action="/moderation/replay-seeders/revoke">
                                @csrf
                                <input type="hidden" name="user_id" value="{{ $g['user_id'] }}">
                                <button type="submit" class="{{ Ui::button('destructive') }}">Revoke {{ $name }}</button>
                            </form>
                            <div class="flex flex-col gap-2 border-t border-neutral-900 pt-3">
                                <h3 class="text-neutral-300">Autohost keys</h3>
                                <p class="text-neutral-400">An autohost, such as a SPADS server, uses a key to send every finished match it hosts as {{ $name }}. Revoking the grant revokes its keys.</p>
                                @foreach ($keys[$g['user_id']] ?? [] as $k)
                                    <div class="flex flex-wrap items-center justify-between gap-3">
                                        <span class="break-all text-neutral-200">{{ $k['label'] }}</span>
                                        <span class="text-neutral-400">
                                            Made <x-ui.date-time :value="$k['created_at']" /> by {{ ($names[$k['created_by']] ?? '') ?: $k['created_by'] }}.
                                            @if ($k['last_used_at'])
                                                Last used <x-ui.date-time :value="$k['last_used_at']" />.
                                            @else
                                                Not used yet.
                                            @endif
                                        </span>
                                        <form method="post" action="/moderation/replay-seeders/keys/revoke">
                                            @csrf
                                            <input type="hidden" name="id" value="{{ $k['id'] }}">
                                            <button type="submit" class="{{ Ui::button('destructive') }}">Revoke {{ $k['label'] }}</button>
                                        </form>
                                    </div>
                                @endforeach
                                <form method="post" action="/moderation/replay-seeders/keys" class="flex flex-wrap gap-3">
                                    @csrf
                                    <input type="hidden" name="user_id" value="{{ $g['user_id'] }}">
                                    <label class="sr-only" for="key-label-{{ $g['user_id'] }}">Autohost name</label>
                                    <input id="key-label-{{ $g['user_id'] }}" name="label" maxlength="100" placeholder="Autohost name" class="{{ Ui::FIELD }} w-auto min-w-0 flex-1">
                                    <button type="submit" class="{{ Ui::button() }}">Make a key</button>
                                </form>
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </section>

        <x-moderation.account-finder id="seeders-find" path="/moderation/replay-seeders" :term="$term" :found="$found" :granted="$granted" />
    </div>
</main>
@endsection
