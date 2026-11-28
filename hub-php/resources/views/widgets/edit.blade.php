@extends('layouts.app')
@use('App\Domain\Widgets\Widgets')
@use('App\Support\Ui')
@php
    $path = Widgets::pagePath($widget['id']);
    $edit = session('widgetEdit');
    $image = session('widgetImage');
    $link = 'text-neutral-100 underline underline-offset-4 transition-colors hover:text-white active:text-white';
    $section = 'flex flex-col gap-4 border-t border-neutral-900 pt-6';
    $heading = 'text-sm uppercase tracking-wide text-neutral-400';
    $answer = fn ($a) => is_array($a) ? '<p role="'.($a['ok'] ? 'status' : 'alert').'" class="text-sm '.($a['ok'] ? 'text-neutral-300' : 'text-red-400').'">'.e($a['message']).'</p>' : '';
@endphp

@section('content')
<main id="main-content" tabindex="-1" class="relative flex-1">
    <div class="relative z-10 mx-auto flex w-full max-w-2xl flex-col gap-6 px-6 py-12">
        <div class="flex flex-col gap-2">
            <a href="{{ $path }}" class="self-start text-sm {{ $link }}">Back to the listing</a>
            <h1 class="break-words text-3xl font-semibold tracking-tight">Edit {{ $widget['title'] }}</h1>
            <p class="text-neutral-400">Coilbox installs this widget from <span class="break-all font-mono text-neutral-200">{{ $widget['source_url'] }}</span>. To move it, change the <code class="font-mono text-neutral-200">@updateURL</code> line in the file itself.</p>
        </div>

        <section class="{{ $section }}" aria-labelledby="widget-details">
            <h2 id="widget-details" class="{{ $heading }}">Details</h2>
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
                <fieldset class="flex flex-col gap-2 text-sm">
                    <legend class="mb-1.5 text-neutral-400">Games it is for</legend>
                    @foreach ($games as $game)
                        <label class="flex items-center gap-2">
                            <input type="checkbox" name="games[]" value="{{ $game['shortname'] }}" @checked(in_array($game['shortname'], $picked, true)) class="size-4">
                            {{ $game['name'] }}
                        </label>
                    @endforeach
                </fieldset>
                <div>
                    <button type="submit" class="{{ Ui::button('primary') }}">Save the listing</button>
                </div>
            </form>
        </section>

        <section class="{{ $section }}" aria-labelledby="widget-image">
            <h2 id="widget-image" class="{{ $heading }}">Image</h2>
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
                <div class="flex flex-wrap items-end gap-3">
                    <input type="file" name="image" accept="image/png,image/webp,image/jpeg" required aria-label="Image file" class="text-sm text-neutral-300">
                    <button type="submit" class="{{ Ui::button() }}" data-label="{{ $widget['image_url'] === null ? 'Upload image' : 'Replace image' }}">{{ $widget['image_url'] === null ? 'Upload image' : 'Replace image' }}</button>
                </div>
                <p role="alert" class="hidden text-sm text-red-400" data-refusal></p>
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
@endsection
