@extends('layouts.app')
@use('App\Support\Ui')
@php
    $error = session('widgetAddError');
    $existing = session('widgetAddExisting');
    $link = 'text-neutral-100 underline underline-offset-4 transition-colors hover:text-white active:text-white';
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="relative z-10 mx-auto flex w-full max-w-2xl flex-col gap-6 px-6 py-12">
        <div class="flex flex-col gap-2">
            <h1 class="text-3xl font-semibold tracking-tight">Add a widget</h1>
            <p class="text-neutral-400">List a single file LuaUI widget you host yourself, in a gist, a repository or on your own site. The file needs a line <code class="font-mono text-neutral-200">-- @updateURL https://...</code> naming its own address. The hub reads the file once and does not keep it. Coilbox installs it from your address.</p>
        </div>

        @if ($error)
            <p role="alert" class="text-sm text-red-400">
                {{ $error }}
                @if ($existing)<a class="{{ $link }}" href="{{ $existing }}">Open that listing</a>.@endif
            </p>
        @endif

        @if ($draft === null)
            <form method="post" action="/widgets/new" class="flex flex-col gap-4">
                @csrf
                <div class="flex flex-col gap-1.5 text-sm">
                    <label for="source-url" class="text-neutral-400">The widget file's address</label>
                    <input id="source-url" name="source_url" type="url" required maxlength="{{ $maxUrl }}" value="{{ $sourceUrl }}" placeholder="https://gist.github.com/you/..." autocomplete="off" spellcheck="false" aria-describedby="source-url-hint" class="{{ Ui::FIELD }} font-mono">
                    <span id="source-url-hint" class="text-neutral-400">A gist address, a GitHub file page or the raw file address. The file's <code class="font-mono text-neutral-200">@updateURL</code> line must name the same one.</span>
                </div>
                <x-widgets.game-picker :games="$games" :picked="$picked" />
                <div>
                    <button type="submit" class="{{ Ui::button('primary') }}">Check the file</button>
                </div>
            </form>
        @else
            <dl class="flex flex-col gap-1 text-sm">
                <dt class="text-neutral-400">File address</dt>
                <dd class="break-all font-mono text-neutral-200">{{ $draft['source_url'] }}</dd>
                @if ($draft['games'] !== [])
                    <dt class="mt-2 text-neutral-400">Made for</dt>
                    <dd class="text-neutral-200">{{ implode(', ', array_column(array_filter($games, fn ($g) => in_array($g['shortname'], $draft['games'], true)), 'name')) }}</dd>
                @endif
            </dl>
            <p class="text-sm text-neutral-400">The hub filled in what it could find in the widget's GetInfo. Check each field, then add the widget to the hub.</p>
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
                <div class="flex flex-wrap items-center gap-4">
                    <button type="submit" class="{{ Ui::button('primary') }}">Add the widget</button>
                    <a class="text-sm {{ $link }}" href="/widgets/new?again=1">Use a different address</a>
                </div>
            </form>
        @endif
    </div>
</main>
@endsection
