@extends('layouts.app')
@use('App\Domain\Skins\Skins')
@use('App\Support\Ui')
@php
    $error = session('skinAddError');
    $existing = session('skinAddExisting');
    $crumbs = [['label' => 'Gallery', 'href' => '/gallery'], ['label' => 'Skins', 'href' => '/gallery?kind='.Skins::KIND], ['label' => 'Add a skin']];
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="relative z-10 {{ Ui::PAGE_FORM }} flex flex-col gap-8 py-12">
        @if ($draft === null)
            <x-ui.page-header title="Add a skin" :crumbs="$crumbs">
                List a Coilbox skin published as a GitHub repo. The hub reads the <code class="font-mono text-neutral-200">skin.json</code> in its latest release and does not keep the skin&rsquo;s files.
            </x-ui.page-header>

            <form method="post" action="/skins/new" class="flex flex-col gap-6">
                @csrf
                <h2 class="{{ Ui::SECTION_LABEL }}">Step 1 of 2</h2>
                <div class="flex flex-col gap-1.5 text-sm">
                    <label for="repo" class="text-neutral-400">The skin&rsquo;s GitHub repo</label>
                    <p id="repo-hint" class="text-neutral-400">As <code class="font-mono text-neutral-200">owner/name</code> or its address. The latest release must have a file called <code class="font-mono text-neutral-200">skin.json</code>.</p>
                    @if ($error)
                        <p id="repo-error" role="alert" class="break-words text-red-400">
                            {{ $error }}
                            @if ($existing)<a class="{{ Ui::LINK }}" href="{{ $existing }}">Open that listing</a>.@endif
                        </p>
                    @endif
                    <input id="repo" name="repo" required maxlength="{{ $maxRepo }}" value="{{ $repo }}" placeholder="owner/name" autocomplete="off" autocapitalize="off" spellcheck="false" aria-describedby="repo-hint{{ $error ? ' repo-error' : '' }}" @if ($error) aria-invalid="true" @endif class="{{ Ui::FIELD }} font-mono {{ $error ? 'border-red-500 hover:border-red-400' : '' }}">
                </div>
                <div>
                    <button type="submit" class="{{ Ui::button('primary') }}" data-busy-label="Checking the repo…">Check the repo</button>
                </div>
            </form>
        @else
            @php $details = $draft['fetch']['details']; @endphp
            <x-ui.page-header title="Add a skin" :crumbs="$crumbs">
                This is what the hub read from <code class="font-mono text-neutral-200">skin.json</code>. To change any of it, edit the file, publish a new release and check the repo again.
            </x-ui.page-header>

            <div class="flex flex-col gap-6">
                <h2 class="{{ Ui::SECTION_LABEL }}">Step 2 of 2</h2>

                <dl class="flex flex-col gap-1 text-sm">
                    <dt class="text-neutral-400">GitHub repo</dt>
                    <dd class="flex flex-col gap-1 sm:flex-row sm:items-baseline sm:justify-between sm:gap-4">
                        <span class="break-all font-mono text-neutral-200">{{ $draft['repo'] }}</span>
                        <a class="shrink-0 {{ Ui::LINK }}" href="/skins/new?again=1">Use a different repo</a>
                    </dd>
                    <dt class="mt-3 text-neutral-400">Name</dt>
                    <dd class="break-words text-neutral-200">{{ $details['title'] }}</dd>
                    <dt class="mt-3 text-neutral-400">Description</dt>
                    <dd class="whitespace-pre-wrap break-words text-neutral-200">{{ $details['description'] ?? 'Not given' }}</dd>
                    <dt class="mt-3 text-neutral-400">Author</dt>
                    <dd class="break-words text-neutral-200">{{ $details['author'] ?? 'Not given' }}</dd>
                    <dt class="mt-3 text-neutral-400">Licence</dt>
                    <dd class="break-words text-neutral-200">{{ $details['licence'] ?? 'Not given' }}</dd>
                </dl>

                <form method="post" action="/skins" class="flex flex-col gap-4">
                    @csrf
                    <p class="text-sm text-neutral-400">Adding a skin does not make you its owner.</p>
                    <div>
                        <button type="submit" class="{{ Ui::button('primary') }}" data-busy-label="Adding…">Add the skin</button>
                    </div>
                </form>
            </div>
        @endif
    </div>
</main>
<x-ui.busy-submit />
@endsection
