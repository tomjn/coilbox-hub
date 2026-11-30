@extends('layouts.app')
@use('App\Domain\Widgets\Widgets')
@use('App\Support\Ui')
@php
    $path = Widgets::pagePath($widget['id']);
    $edit = session('widgetEdit');
    $image = session('widgetImage');
    $section = 'flex flex-col gap-4 border-t border-neutral-900 pt-6';
    $answer = fn ($a) => is_array($a) ? '<p role="'.($a['ok'] ? 'status' : 'alert').'" class="text-sm '.($a['ok'] ? 'text-neutral-300' : 'text-red-400').'">'.e($a['message']).'</p>' : '';
    $crumbs = [
        ['label' => 'Gallery', 'href' => '/gallery'],
        ['label' => 'Widgets', 'href' => '/gallery?kind='.Widgets::KIND],
        ['label' => $widget['title'], 'href' => $path],
        ['label' => 'Edit'],
    ];
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="relative z-10 {{ Ui::PAGE_FORM }} flex flex-col gap-6 py-12">
        <x-ui.page-header title="Edit listing" :crumbs="$crumbs">
            The address and licence come from the widget file. To move the widget, change the <code class="font-mono text-neutral-200">@updateURL</code> line in the file itself.
        </x-ui.page-header>

        <dl class="flex flex-col gap-1 text-sm">
            <dt class="text-neutral-400">File address</dt>
            <dd class="break-all font-mono text-neutral-200">{{ $widget['source_url'] }}</dd>
            <dt class="mt-3 text-neutral-400">Licence</dt>
            <dd class="text-neutral-200">{{ $widget['licence'] ?? 'Not given' }}</dd>
        </dl>

        <section class="{{ $section }}" aria-labelledby="widget-details">
            <h2 id="widget-details" class="{{ Ui::SECTION_LABEL }}">Details</h2>
            {!! $answer($edit) !!}
            <form method="post" action="{{ $path }}/edit" class="flex flex-col gap-4">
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
                <x-widgets.game-picker :games="$games" :picked="$picked" later="You can add it here once the game is on the hub." />
                <div>
                    <button type="submit" class="{{ Ui::button('primary') }}" data-busy-label="Saving…">Save the listing</button>
                </div>
            </form>
        </section>

        <section class="{{ $section }}" aria-labelledby="widget-image">
            <h2 id="widget-image" class="{{ Ui::SECTION_LABEL }}">Image</h2>
            <p class="text-sm text-neutral-400">Shown on the listing and its gallery card, cropped to 3 by 2. PNG or WebP, up to {{ $maxImageKb }} KB. A larger picture or a JPEG is shrunk or converted before it is sent.</p>
            @if ($widget['image_url'] !== null)
                <img src="{{ $widget['image_url'] }}" alt="The current image" class="aspect-[3/2] w-full max-w-sm rounded-md border border-neutral-800 bg-black object-cover">
            @endif
            {!! $answer($image) !!}
            {{-- The game picture script shrinks or converts the file and writes what it did into `note`. --}}
            <form method="post" action="{{ $path }}/image" enctype="multipart/form-data" class="flex flex-col gap-3" data-game-image>
                @csrf
                <input type="hidden" name="kind" value="card">
                <input type="hidden" name="note" value="">
                <label for="widget-image-file" class="text-sm text-neutral-400">Image file</label>
                <input id="widget-image-file" type="file" name="image" accept="image/png,image/webp,image/jpeg" required class="max-w-full text-sm text-neutral-300 file:mr-3 file:cursor-pointer file:rounded-md file:border file:border-solid file:border-neutral-700 file:bg-transparent file:px-4 file:py-2 file:text-sm file:text-neutral-300 file:transition-colors hover:file:border-neutral-500 hover:file:text-white">
                <p role="alert" class="hidden text-sm text-red-400" data-refusal></p>
                <div class="flex flex-wrap items-center gap-3">
                    <button type="submit" class="{{ Ui::button() }}" data-label="{{ $widget['image_url'] === null ? 'Upload image' : 'Replace image' }}">{{ $widget['image_url'] === null ? 'Upload image' : 'Replace image' }}</button>
                </div>
            </form>
            @if ($widget['image_url'] !== null)
                <form method="post" action="{{ $path }}/image/remove">
                    @csrf
                    <button type="submit" class="{{ Ui::button('quiet') }}">Remove image</button>
                </form>
            @endif
        </section>
    </div>
</main>
@vite('resources/js/games/edit.ts')
@include('publish.busy-script')
@endsection
