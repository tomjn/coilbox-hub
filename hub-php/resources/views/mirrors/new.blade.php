@extends('layouts.app', ['title' => 'Add a mirror', 'robots' => 'noindex'])
@use('App\Support\Ui')
@php
    $state = session('mirrorRequestState');
    $sent = $state && $state['ok'];
    $wrong = $state && ! $state['ok'] ? ($state['field'] ?? null) : null;
    $fields = [
        'id' => ['label' => 'Mirror ID', 'hint' => 'Lowercase letters, digits and hyphens. Must match mirror_id in your private/config.php.'],
        'name' => ['label' => 'Name players see', 'hint' => 'Players see this name. Unlike the others, you can change it here.'],
        'url' => ['label' => 'Base URL', 'hint' => 'Starts with https://. Must match base_url in your private/config.php.'],
        'key' => ['label' => 'Public key', 'hint' => 'The 43 character key your setup page shows.'],
    ];
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="relative z-10 {{ Ui::PAGE_FORM }} flex flex-col gap-8 py-12">
        <x-ui.page-header title="Add a mirror">
            Mirrors hold the maps, games, engine builds and replays that Coilbox downloads. Send this request to have yours added to the hub.
        </x-ui.page-header>

        @if ($state)
            <div role="{{ $sent ? 'status' : 'alert' }}" class="rounded-md border p-4 text-sm {{ $sent ? 'border-green-900 text-green-300' : 'border-red-900 text-red-300' }} bg-card">
                @if ($sent)
                    <h2 class="mb-1 text-base font-semibold text-green-200">Request sent</h2>
                @else
                    <h2 class="mb-1 text-base font-semibold text-red-200">Your request was not sent</h2>
                @endif
                @if ($wrong)
                    <p><a href="#mirror-{{ $wrong }}" class="underline underline-offset-4">{{ $state['message'] }}</a></p>
                @else
                    <p>{{ $state['message'] }}</p>
                @endif
                @if ($sent)
                    <p class="mt-2"><a href="/account/mirror-requests" class="{{ Ui::LINK }}">See your requests and whether they were approved</a></p>
                @endif
            </div>
        @endif

        @unless ($sent)
            <form method="post" action="/mirrors/new" class="flex flex-col gap-5" @if ($wrong) data-focus-field="{{ $wrong }}" @endif>
                @csrf
                @if (array_filter($values) !== [])
                    <p class="text-sm text-neutral-400">Your mirror's setup page filled these in. Check them before you send.</p>
                @endif
                @foreach ($fields as $name => $field)
                    <div class="flex flex-col gap-1.5">
                        <label for="mirror-{{ $name }}" class="text-sm font-medium text-neutral-200">{{ $field['label'] }}</label>
                        <p id="mirror-{{ $name }}-hint" class="text-sm text-neutral-400">{{ $field['hint'] }}</p>
                        @if ($wrong === $name)
                            <p id="mirror-{{ $name }}-error" class="text-sm text-red-400">{{ $state['message'] }}</p>
                        @endif
                        @php
                            $attrs = 'id="mirror-'.$name.'" name="'.$name.'" required autocomplete="off" aria-describedby="mirror-'.$name.'-hint'.($wrong === $name ? ' mirror-'.$name.'-error' : '').'"'.($wrong === $name ? ' aria-invalid="true"' : '');
                            $fieldClass = Ui::FIELD.($wrong === $name ? ' border-red-500' : '');
                        @endphp
                        @if ($name === 'key')
                            {{-- A textarea so the whole key shows on a phone and can be checked. --}}
                            <textarea {!! $attrs !!} rows="2" minlength="43" maxlength="43" spellcheck="false" class="{{ $fieldClass }} resize-none break-all font-mono">{{ $values['key'] }}</textarea>
                        @elseif ($name === 'url')
                            <input {!! $attrs !!} type="url" value="{{ $values['url'] }}" placeholder="https://mirror.example.org" spellcheck="false" class="{{ $fieldClass }} font-mono">
                        @elseif ($name === 'id')
                            <input {!! $attrs !!} maxlength="64" value="{{ $values['id'] }}" spellcheck="false" class="{{ $fieldClass }} font-mono">
                        @else
                            <input {!! $attrs !!} maxlength="128" value="{{ $values['name'] }}" class="{{ $fieldClass }}">
                        @endif
                    </div>
                @endforeach
                <div>
                    <button type="submit" data-busy-label="Checking your mirror…" class="{{ Ui::button('primary') }}">Send the request</button>
                </div>
            </form>
        @endunless

        <section class="{{ Ui::CARD }} flex flex-col gap-3" aria-labelledby="mirror-next">
            <h2 id="mirror-next" class="text-base font-semibold">{{ $sent ? 'What happens now' : 'What happens when you send it' }}</h2>
            <ol class="flex list-decimal flex-col gap-2 pl-5 text-sm text-neutral-300 marker:text-neutral-500">
                <li>The hub calls identity.php at your base URL. Your mirror must answer with the same ID, base URL and public key as this form.</li>
                <li>A hub moderator reviews the request. The hub does not email you. <a href="/account/mirror-requests" class="{{ Ui::LINK }}">Your requests</a> shows whether it is waiting, approved or rejected, and why.</li>
                <li>Until they approve it, <code class="font-mono text-neutral-200">php sync.php</code> prints <code class="font-mono text-neutral-200">not approved by the hub yet</code>. When that stops, your mirror is on the hub.</li>
                <li>Players get downloads from your mirror once its first sync report passes the hub's check.</li>
            </ol>
        </section>
    </div>
</main>
<x-ui.busy-submit />
<script>
    document.querySelector('[data-focus-field]')?.querySelector('[aria-invalid="true"]')?.focus();
</script>
@endsection
