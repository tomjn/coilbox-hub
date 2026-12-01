@extends('layouts.app')
@use('App\Domain\Widgets\Widgets')
@use('App\Support\Ui')
@php
    $error = session('widgetAddError');
    $existing = session('widgetAddExisting');
    $crumbs = [['label' => 'Gallery', 'href' => '/gallery'], ['label' => 'Widgets', 'href' => '/gallery?kind='.Widgets::KIND], ['label' => 'Add a widget']];
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="relative z-10 {{ Ui::PAGE_FORM }} flex flex-col gap-8 py-12">
        @if ($draft === null)
            <x-ui.page-header title="Add a widget" :crumbs="$crumbs">
                List a LuaUI widget you host yourself, in a gist, a GitHub repository or on your own site. Coilbox installs it from your address. The hub reads the file to check it and does not keep a copy.
            </x-ui.page-header>

            <form method="post" action="/widgets/new" class="flex flex-col gap-6">
                @csrf
                <h2 class="{{ Ui::SECTION_LABEL }}">Step 1 of 2</h2>
                <div class="flex flex-col gap-1.5 text-sm">
                    <label for="source-url" class="text-neutral-400">The widget file&rsquo;s address</label>
                    <p id="source-url-hint" class="text-neutral-400">A gist address, a GitHub file page or the raw file address. The file must name the same address in a line such as <code class="font-mono text-neutral-200">-- @updateURL https://...</code></p>
                    @if ($error)
                        <p id="source-url-error" role="alert" class="break-words text-red-400">
                            {{ $error }}
                            @if ($existing)<a class="{{ Ui::LINK }}" href="{{ $existing }}">Open that listing</a>.@endif
                        </p>
                    @endif
                    <input id="source-url" name="source_url" type="url" required maxlength="{{ $maxUrl }}" value="{{ $sourceUrl }}" placeholder="https://gist.github.com/you/..." autocomplete="off" spellcheck="false" aria-describedby="source-url-hint{{ $error ? ' source-url-error' : '' }}" @if ($error) aria-invalid="true" @endif class="{{ Ui::FIELD }} font-mono {{ $error ? 'border-red-500 hover:border-red-400' : '' }}">
                </div>
                <x-widgets.game-picker :games="$games" :picked="$picked" />
                <div>
                    <button type="submit" class="{{ Ui::button('primary') }}" data-busy-label="Checking the file…">Check the file</button>
                </div>
            </form>
        @else
            <x-ui.page-header title="Add a widget" :crumbs="$crumbs">
                The hub filled in what it found in the widget&rsquo;s GetInfo. Check each field, then add the widget.
            </x-ui.page-header>

            <div class="flex flex-col gap-6">
                <h2 class="{{ Ui::SECTION_LABEL }}">Step 2 of 2</h2>

                <dl class="flex flex-col gap-1 text-sm">
                    <dt class="text-neutral-400">File address</dt>
                    <dd class="flex flex-col gap-1 sm:flex-row sm:items-baseline sm:justify-between sm:gap-4">
                        <span class="break-all font-mono text-neutral-200">{{ $draft['source_url'] }}</span>
                        <a class="shrink-0 {{ Ui::LINK }}" href="/widgets/new?again=1">Use a different address</a>
                    </dd>
                    @if ($draft['games'] !== [])
                        <dt class="mt-3 text-neutral-400">Made for</dt>
                        <dd class="text-neutral-200">{{ implode(', ', array_column(array_filter($games, fn ($g) => in_array($g['shortname'], $draft['games'], true)), 'name')) }}</dd>
                    @endif
                </dl>

                @if ($error)
                    <p role="alert" class="break-words text-sm text-red-400">
                        {{ $error }}
                        @if ($existing)<a class="{{ Ui::LINK }}" href="{{ $existing }}">Open that listing</a>.@endif
                    </p>
                @endif

                <form method="post" action="/widgets" class="flex flex-col gap-4">
                    @csrf
                    <label class="flex flex-col gap-1.5 text-sm">
                        <span class="text-neutral-400">Title</span>
                        <input name="title" required maxlength="{{ $max['title'] }}" value="{{ $values['title'] }}" autocomplete="off" class="{{ Ui::FIELD }}">
                    </label>
                    <label class="flex flex-col gap-1.5 text-sm">
                        <span class="text-neutral-400">Description, optional</span>
                        <textarea name="description" rows="4" maxlength="{{ $max['description'] }}" class="{{ Ui::FIELD }}">{{ $values['description'] }}</textarea>
                    </label>
                    <label class="flex flex-col gap-1.5 text-sm">
                        <span class="text-neutral-400">Author</span>
                        <input name="author" required maxlength="{{ $max['author'] }}" value="{{ $values['author'] }}" autocomplete="off" class="{{ Ui::FIELD }}">
                    </label>
                    <label class="flex flex-col gap-1.5 text-sm">
                        <span class="text-neutral-400">Licence, optional</span>
                        <input name="licence" maxlength="{{ $max['licence'] }}" value="{{ $values['licence'] }}" autocomplete="off" placeholder="GPL-2.0-or-later" class="{{ Ui::FIELD }}">
                    </label>
                    <p class="text-sm text-neutral-400">Adding a widget does not make you its owner. To change the listing later, ask to own it from its page.</p>
                    <div>
                        <button type="submit" class="{{ Ui::button('primary') }}" data-busy-label="Adding…">Add the widget</button>
                    </div>
                </form>
            </div>
        @endif
    </div>
</main>
@include('publish.busy-script')
@endsection
