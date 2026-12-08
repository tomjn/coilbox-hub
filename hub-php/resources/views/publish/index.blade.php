@extends('layouts.app')

@php
    use App\Support\Ui;
    use App\Domain\Gallery\Labels;
    $state = session('publish', []);
    $values = $state['values'] ?? [];
    $problems = $state['problems'] ?? [];
    $published = $state['published'] ?? null;
    // aria-describedby for a field: its hint, then its error if it has one.
    $describedBy = fn (string $field, ?string $hint = null) => trim(($hint ?? '').(isset($problems[$field]) ? ' '.$field.'-error' : '')) ?: null;
    $field = fn (string $name) => Ui::FIELD.(isset($problems[$name]) ? ' border-red-500 hover:border-red-400' : '');
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    {{-- This drawing fills the canvas, so it sits well back from the
         gallery's strength. At 0.07 it competed with the title field. --}}
    <x-ui.art-backdrop drawing="setup-packs" :strength="0.045" />
    <div class="{{ Ui::PAGE_FORM }} relative z-10 flex flex-col gap-8 py-12 sm:py-16">
        @if ($published !== null)
            {{-- The share URL is what people paste into Discord, and what
                 Coilbox fetches when somebody clicks Import. Focus starts
                 here, so a screen reader says it worked. --}}
            <section class="flex flex-col gap-6" aria-labelledby="published-title">
                <div class="flex flex-col gap-2">
                    <p class="{{ Ui::SECTION_LABEL }}">{{ $published['kind'] }} published</p>
                    {{-- Not a control, so no focus ring once focus lands. --}}
                    <h1 id="published-title" class="{{ Ui::H1 }} outline-none" tabindex="-1" data-focus-on-load>{{ $published['title'] }}</h1>
                    <p class="text-neutral-400">It is in the gallery now. Anyone can import it, without an account.</p>
                </div>
                <div class="flex flex-col gap-2" data-share>
                    <label for="share-link" class="text-sm font-medium">Share this link</label>
                    <p id="share-link-hint" class="text-sm text-neutral-400">It opens in Coilbox, ready to import.</p>
                    <div class="flex flex-col gap-2 sm:flex-row">
                        <input id="share-link" type="text" readonly value="{{ $published['shareUrl'] }}" aria-describedby="share-link-hint share-link-refused" class="{{ Ui::FIELD }} font-mono" data-share-link>
                        <button type="button" class="{{ Ui::button('ghost', 'base', 'shrink-0') }}" data-share-copy><span aria-live="polite">Copy link</span></button>
                    </div>
                    <p id="share-link-refused" class="text-sm text-neutral-400" data-share-refused hidden>Your browser did not allow the copy. Select the link and copy it yourself.</p>
                </div>
                <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
                    <a href="/item/{{ $published['id'] }}" class="{{ Ui::button('primary', 'lg', 'text-center') }}">See it in the gallery</a>
                    <a href="/item/{{ $published['id'] }}/edit" class="{{ Ui::button('ghost', 'lg', 'text-center') }}">Edit it</a>
                    <a href="/publish" class="{{ Ui::button('quiet', 'lg', 'text-center') }}">Publish something else</a>
                </div>
            </section>
        @else
            <x-ui.page-header title="Publish">
                <p>Share a {{ Labels::kindsSingular() }} you made in Coilbox. Anyone can find it in the gallery and import it, without an account.</p>
                <p class="mt-2 text-sm">Games and maps come from Coilbox itself. <a class="{{ Ui::LINK }}" href="/add">How to add a game or map</a>. Host a widget or a skin yourself? <a class="{{ Ui::LINK }}" href="/widgets/new">Add a widget</a> or <a class="{{ Ui::LINK }}" href="/skins/new">add a skin</a>.</p>
            </x-ui.page-header>

            @include('publish.error-summary', ['problems' => $problems])

            @if (! $signedIn)
                <div class="{{ Ui::CARD }} flex flex-col items-start gap-4">
                    <h2 class="text-lg font-semibold">Sign in to publish</h2>
                    <p class="text-sm text-neutral-400">Your name goes on what you publish, and you can change or withdraw it later. Browsing and importing need no account.</p>
                    <x-ui.sign-in-buttons next="/publish" />
                </div>
            @else
                <form action="/publish" method="post" class="group flex flex-col gap-6" data-publish-form novalidate>
                    @csrf
                    <div class="flex flex-col gap-2">
                        <label for="code" class="font-medium">What you are sharing</label>
                        <p id="code-hint" class="text-sm text-neutral-400">In Coilbox, choose Share and paste the link it copies. A bare code or the text of an exported file works too.</p>
                        @isset($problems['code'])
                            <p id="code-error" class="text-sm font-medium text-red-400"><span class="sr-only">Error:</span> {{ $problems['code'] }}</p>
                        @endisset
                        <textarea id="code" name="code" rows="4" required spellcheck="false" autocapitalize="off" autocorrect="off" placeholder="coilbox://import?code=…" aria-describedby="{{ $describedBy('code', 'code-hint') }}" @isset($problems['code']) aria-invalid="true" @endisset class="{{ $field('code') }} font-mono" data-publish-code>{{ $values['code'] ?? '' }}</textarea>
                        {{-- Scenarios can only be exported as a file. Reading it
                             into the box keeps one validation path on the server. --}}
                        {{-- Filled in by the script after a paste or file choice. Without
                             JavaScript it stays empty and Publish says it all. --}}
                        {{-- The live region is always there and takes no space of its
                             own. Its content is hidden until there is something to say,
                             so an empty one adds no gap to the column. --}}
                        <div class="contents" aria-live="polite" data-publish-preview>
                            <div class="flex flex-col gap-2 text-sm" data-publish-preview-box hidden>
                                <p data-publish-preview-text></p>
                                <button type="button" class="{{ Ui::button('ghost', 'base', 'justify-start self-start text-left') }}" data-publish-preview-title hidden></button>
                            </div>
                        </div>
                        <div class="flex flex-col gap-1.5 pt-3">
                            <label for="code-file" class="text-sm text-neutral-300">Or choose a file Coilbox exported</label>
                            <input id="code-file" type="file" accept="application/json,.json" class="{{ App\Support\Ui::FILE }}" data-publish-file>
                            <p class="text-sm text-neutral-400" aria-live="polite" data-publish-file-status></p>
                        </div>
                    </div>

                    <div class="flex flex-col gap-2">
                        <label for="title" class="font-medium">Title</label>
                        @isset($problems['title'])
                            <p id="title-error" class="text-sm font-medium text-red-400"><span class="sr-only">Error:</span> {{ $problems['title'] }}</p>
                        @endisset
                        <input id="title" name="title" required maxlength="120" value="{{ $values['title'] ?? '' }}" aria-describedby="{{ $describedBy('title') }}" @isset($problems['title']) aria-invalid="true" @endisset class="{{ $field('title') }}">
                    </div>

                    <div class="flex flex-col gap-2">
                        <label for="description" class="font-medium">Description (optional)</label>
                        <p id="description-hint" class="text-sm text-neutral-400">What it is for, and why somebody would want it.</p>
                        <textarea id="description" name="description" rows="4" maxlength="2000" aria-describedby="description-hint" class="{{ Ui::FIELD }}">{{ $values['description'] ?? '' }}</textarea>
                    </div>

                    <div class="flex flex-col gap-2">
                        <label for="tags" class="font-medium">Tags (optional)</label>
                        <p id="tags-hint" class="text-sm text-neutral-400">Up to eight, separated by commas, such as eco, 8v8, beginner. Use them for what a filter cannot work out on its own.</p>
                        <input id="tags" name="tags" value="{{ $values['tags'] ?? '' }}" autocapitalize="off" aria-describedby="tags-hint" class="{{ Ui::FIELD }}">
                    </div>

                    <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:gap-4">
                        <button type="submit" class="{{ Ui::button('primary', 'lg') }}" data-busy-label="Publishing…">Publish</button>
                        <p class="text-sm text-neutral-400">Publishing as <span class="text-neutral-300">{{ $name ?? 'you' }}</span></p>
                    </div>
                </form>
            @endif
        @endif
    </div>
</main>
<x-ui.busy-submit />
@endsection

@push('scripts')
    <script>
        for (const form of document.querySelectorAll('[data-publish-form]')) {
            const code = form.querySelector('[data-publish-code]');
            const title = form.querySelector('#title');
            const text = form.querySelector('[data-publish-preview-text]');
            const useTitle = form.querySelector('[data-publish-preview-title]');
            const box = form.querySelector('[data-publish-preview-box]');
            let latest = 0;
            // A paste followed by leaving the box is one check, not two.
            let checked = null;

            // Asks the hub what it makes of the code, so a wrong paste shows
            // before Publish. A failed check says nothing and Publish still decides.
            const check = async () => {
                // A reply for an older box is dropped, whatever order they arrive in.
                const value = code.value.trim();
                if (value === checked) return;
                checked = value;
                const mine = ++latest;
                text.textContent = '';
                text.className = '';
                useTitle.hidden = true;
                box.hidden = true;
                if (value === '') return;
                try {
                    const response = await fetch('/publish/preview', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            Accept: 'application/json',
                            'X-CSRF-TOKEN': form.querySelector('input[name="_token"]').value,
                        },
                        body: JSON.stringify({ code: value }),
                    });
                    const result = await response.json();
                    // Drop a reply for an older request, or for a box edited since.
                    if (mine !== latest || code.value.trim() !== value) return;
                    if (result.ok) {
                        text.textContent = 'Reads as: ' + result.summary + '.';
                        text.className = 'text-neutral-300';
                        if (title.value.trim() === '') {
                            useTitle.textContent = 'Use "' + result.suggestedTitle + '" as the title';
                            // A title typed after the reply arrives is never overwritten.
                            title.addEventListener('input', () => { useTitle.hidden = true; }, { once: true });
                            useTitle.onclick = () => {
                                if (title.value.trim() === '') title.value = result.suggestedTitle;
                                useTitle.hidden = true;
                                title.focus();
                            };
                            useTitle.hidden = false;
                        }
                    } else if (response.status === 429 && typeof result.reason === 'string') {
                        checked = null;
                        text.textContent = result.reason;
                        text.className = 'text-neutral-300';
                    } else if (response.ok && typeof result.reason === 'string') {
                        text.textContent = 'This cannot be published. ' + result.reason;
                        text.className = 'font-medium text-red-400';
                    }
                    // The text is set first, so the live region announces it as it appears.
                    box.hidden = text.textContent === '';
                } catch {
                    // Offline or an unreadable reply. Leave the box as it is, and let the next paste or blur try again.
                    if (mine === latest) checked = null;
                }
            };

            // The pasted text is in the box on the next tick, not during the event.
            code.addEventListener('paste', () => setTimeout(check, 0));
            code.addEventListener('change', check);
            if (code.value.trim() !== '') check();

            const input = form.querySelector('[data-publish-file]');
            input.addEventListener('change', async () => {
                const file = input.files?.[0];
                if (!file) return;
                const status = form.querySelector('[data-publish-file-status]');
                try {
                    code.value = await file.text();
                    status.textContent = 'Added ' + file.name + ' to the box above.';
                    check();
                } catch {
                    status.textContent = 'Could not read ' + file.name + '. Choose it again, or paste its text into the box above.';
                }
            });
        }

        for (const share of document.querySelectorAll('[data-share]')) {
            const link = share.querySelector('[data-share-link]');
            // One click selects the whole link, for anyone copying it by hand.
            link.addEventListener('focus', () => link.select());
            const button = share.querySelector('[data-share-copy]');
            button.addEventListener('click', async () => {
                try {
                    await navigator.clipboard.writeText(link.value);
                    button.firstElementChild.textContent = 'Copied';
                    share.querySelector('[data-share-refused]').hidden = true;
                } catch {
                    share.querySelector('[data-share-refused]').hidden = false;
                    link.focus();
                }
            });
        }

        document.querySelector('[data-error-summary], [data-focus-on-load]')?.focus();
    </script>
@endpush
