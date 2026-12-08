@extends('layouts.app')
@use('App\Domain\Skins\Skins')
@use('App\Support\Ui')
@php
    $path = Skins::pagePath($skin['id']);
    $answer = session('skinImage');
    $label = $skin['image_url'] === null ? 'Upload picture' : 'Replace picture';
    $crumbs = [
        ['label' => 'Gallery', 'href' => '/gallery'],
        ['label' => 'Skins', 'href' => '/gallery?kind='.Skins::KIND],
        ['label' => $skin['title'], 'href' => $path],
        ['label' => 'Edit'],
    ];
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="relative z-10 {{ Ui::PAGE_FORM }} flex flex-col gap-6 py-12">
        <x-ui.page-header title="Edit listing" :crumbs="$crumbs">
            You can change the picture here. The title, description, author credit and licence come from <code class="font-mono text-neutral-200">skin.json</code>, so change them in the repo.
        </x-ui.page-header>

        <section class="flex flex-col gap-4 border-t border-neutral-900 pt-6" aria-labelledby="skin-image">
            <h2 id="skin-image" class="{{ Ui::SECTION_LABEL }}">Picture</h2>
            <p class="text-sm text-neutral-400">Shown on the listing and its gallery card, cropped to 3 by 2. PNG or WebP, up to {{ $maxImageKb }} KB. A larger picture or a JPEG is shrunk or converted before it is sent.</p>
            @if ($skin['image_url'] !== null)
                <img src="{{ $skin['image_url'] }}" alt="The current picture" class="aspect-[3/2] w-full max-w-sm rounded-md border border-neutral-800 bg-black object-cover">
            @endif
            @if (is_array($answer))
                <p role="{{ $answer['ok'] ? 'status' : 'alert' }}" class="text-sm {{ $answer['ok'] ? 'text-neutral-300' : 'text-red-400' }}">{{ $answer['message'] }}</p>
            @endif
            {{-- The game picture script shrinks or converts the file and writes what it did into `note`. --}}
            <form method="post" action="{{ $path }}/image" enctype="multipart/form-data" class="flex flex-col gap-3" data-game-image>
                @csrf
                <input type="hidden" name="kind" value="card">
                <input type="hidden" name="note" value="">
                <label for="skin-image-file" class="text-sm text-neutral-400">Picture file</label>
                <input id="skin-image-file" type="file" name="image" accept="image/png,image/webp,image/jpeg" required class="{{ Ui::FILE }}">
                <p role="alert" class="hidden text-sm text-red-400" data-refusal></p>
                <div class="flex flex-wrap items-center gap-3">
                    <button type="submit" class="{{ Ui::button('primary') }}" data-label="{{ $label }}">{{ $label }}</button>
                </div>
            </form>
            @if ($skin['image_url'] !== null)
                <form method="post" action="{{ $path }}/image/remove">
                    @csrf
                    <button type="submit" class="{{ Ui::button('quiet') }}">Remove picture</button>
                </form>
            @endif
        </section>
    </div>
</main>
@vite('resources/js/games/edit.ts')
<x-ui.busy-submit />
@endsection
